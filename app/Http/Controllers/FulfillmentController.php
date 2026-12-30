<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Billing;
use App\Domain\Erp\Delivery;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooFulfillment;
use App\Domain\Erp\Production;
use App\Domain\Erp\Sales;
use App\Domain\Erp\WorkStage;
use App\Http\Controllers\Concerns\ReturnsToOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class FulfillmentController extends Controller
{
    use ReturnsToOrder;

    public function __construct(private Production $production, private Delivery $delivery, private Sales $sales) {}

    public function production(Request $request): View
    {
        abort_unless(Gate::any(['production.manage', 'production.assigned', 'production.view']), 403);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'order' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = $filters['q'] ?? null;
        $query = $this->workSummaries();
        if (Gate::denies('production.manage')) {
            // A rejected or cancelled order is no longer work: it leaves the production queue.
            $query->where('work.status', '!=', 'cancelled')->where('orders.status', '!=', 'cancelled');
        }
        $document = null;
        $workForm = [];
        if (isset($filters['order'])) {
            Gate::authorize('sales.manage');
            $document = DB::table('sales_orders')->find($filters['order'], ['id', 'number', 'status']);
            abort_unless($document, 404);
            $query->where('orders.id', $document->id);

            if (Gate::allows('production.manage') && ! in_array($document->status, ['draft', 'cancelled', 'selesai'], true)) {
                $items = DB::table('sales_order_items')->where('sales_order_id', $document->id)->orderBy('id')->get();
                $workTargets = $this->production->workTargets($document->id, $items);
                if ($workTargets->isNotEmpty()) {
                    $workForm = [
                        'items' => $items,
                        'workTargets' => $workTargets,
                        'canChooseDesign' => Production::supportsDesignChoice(),
                        'staff' => DB::table('users')->where('active', true)->whereIn('role', ['owner', 'admin', 'production'])->orderBy('name')->pluck('name', 'id'),
                    ];
                }
            }
        }
        if (filled($search)) {
            $term = '%'.$search.'%';
            $query->where(fn (Builder $match) => $match->where('work.number', 'like', $term)->orWhere('item.name', 'like', $term)
                ->orWhere('item.sku', 'like', $term)->orWhere('orders.number', 'like', $term)->orWhere('customer.name', 'like', $term));
        }

        return view('erp.production', [
            'workOrders' => $query->latest('work.id')->paginate(25)->withQueryString(),
            'document' => $document,
            'workForm' => $workForm,
        ]);
    }

    public function createWork(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('production.manage');
        $data = $request->validate([
            'sales_order_item_id' => ['required', 'exists:sales_order_items,id'], 'target_quantity' => ['required', 'integer', 'between:1,10000000000'],
            'assigned_to' => ['required', Rule::exists('users', 'id')->where('active', true)->whereIn('role', ['owner', 'admin', 'production'])],
            'target_on' => ['nullable', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:2000'],
            'requires_design' => ['nullable', 'boolean'],
            'design' => ['nullable', 'prohibited_if:requires_design,0', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:15360'],
        ]);
        unset($data['design']);
        $path = $request->file('design')?->store('designs', 'local');
        abort_if($path === false, 500, 'File desain tidak dapat disimpan.');
        try {
            $work = $this->production->create($id, $data, $request->user()->id, $path, replaceUntouched: true);
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        if ($request->input('return_to') === 'order') {
            return redirect()->to(route('sales-orders.show', $id).'#order-production')->with('status', 'Work order dibuat.');
        }

        return redirect()->route('work-orders.show', $work);
    }

    public function work(int $id): View
    {
        if (Gate::denies('production.manage')) {
            $this->authorizeWork($id);
            $work = $this->workSummaries()->addSelect('item.description', 'item.quantity as ordered', 'orders.notes as order_notes')
                ->where('work.id', $id)->first();
            abort_unless($work, 404);

            return view('erp.work-summary', [
                'work' => $work, 'orderStage' => $this->orderStage($work->order_id),
                'designs' => DB::table('design_versions')->where('work_order_id', $id)->latest('version')->get(['id', 'version', 'status']),
                'canUploadDesign' => Gate::allows('sales.manage') && ! in_array($work->status, ['ready', 'done', 'cancelled'], true),
            ]);
        }

        $work = $this->authorizeWork($id);

        $item = DB::table('sales_order_items')->find($work->sales_order_item_id);

        return view('erp.work-detail', [
            'work' => $work,
            'orderStage' => $this->orderStage($item->sales_order_id),
            'assignees' => Gate::allows('production.manage') ? DB::table('users')->where('active', true)
                ->whereIn('role', ['owner', 'admin', 'production'])->orderBy('name')->pluck('name', 'id') : collect(),
            'materials' => DB::table('work_materials as material')->join('products as product', 'product.id', '=', 'material.product_id')
                ->where('material.work_order_id', $id)->orderBy('product.sku')->get(['material.*', 'product.sku', 'product.name']),
            'selectMaterials' => Gate::allows('production.manage') ? DB::table('products')->where('active', true)->whereIn('type', ['raw', 'consumable'])
                ->orderBy('sku')->get(['id', 'sku', 'name']) : collect(),
            'expenses' => Gate::check(['production.manage', 'finance.view_cost', 'finance.post']) ? DB::table('expenses')
                ->whereIn('status', ['payable', 'paid'])->latest('id')->limit(50)->get(['id', 'number', 'description', 'amount']) : collect(),
            'operationKeys' => ['return' => (string) Str::uuid(), 'expense' => (string) Str::uuid()],
            'item' => $item,
            'designs' => DB::table('design_versions')->where('work_order_id', $id)->latest('version')->get(['id', 'version', 'status', 'reviewed_at', 'review_evidence']),
            'key' => (string) Str::uuid(),
        ]);
    }

    public function updateWork(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('production.manage');
        $data = $request->validate([
            'target_quantity' => ['required', 'integer', 'between:1,10000000000'],
            'assigned_to' => ['required', Rule::exists('users', 'id')->where('active', true)->whereIn('role', ['owner', 'admin', 'production'])],
            'target_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'requires_design' => ['sometimes', 'boolean'],
        ]);
        $this->production->updatePending($id, $data, $request->user()->id);

        if ($response = $this->returnToOrder($request, 'Work order diperbarui.', true)) {
            return $response;
        }

        return redirect()->route('work-orders.index')->with('status', 'Work order diperbarui.');
    }

    public function destroyWork(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('production.manage');
        $paths = $this->production->deletePending($id, $request->user()->id);
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        if ($response = $this->returnToOrder($request, 'Work order dihapus.', false, '#order-production')) {
            return $response;
        }

        return redirect()->route('work-orders.index')->with('status', 'Work order dihapus.');
    }

    public function uploadDesign(Request $request, int $id): RedirectResponse
    {
        $this->authorizeWork($id, design: true);
        $request->validate(['design' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:15360']]);
        $path = $request->file('design')->store('designs', 'local');
        abort_if($path === false, 500, 'File desain tidak dapat disimpan.');
        try {
            $this->production->upload($id, $path, $request->user()->id);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return back()->with('status', 'Versi desain diunggah.');
    }

    public function design(int $id, int $design): StreamedResponse
    {
        $this->authorizeWork($id);
        $version = DB::table('design_versions')->where(['id' => $design, 'work_order_id' => $id])->first(['file_path', 'version']);
        abort_unless($version && Storage::disk('local')->exists($version->file_path), 404);
        $type = self::DESIGN_TYPES[strtolower(pathinfo($version->file_path, PATHINFO_EXTENSION))] ?? null;
        $name = 'desain-v'.$version->version.'.'.pathinfo($version->file_path, PATHINFO_EXTENSION);

        // PDF and pictures open in the browser so production can read the design on a phone without downloading it.
        return $type === null
            ? Storage::disk('local')->download($version->file_path, $name, ['X-Content-Type-Options' => 'nosniff'])
            : Storage::disk('local')->response($version->file_path, $name, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    public function review(Request $request, int $id, int $design): RedirectResponse
    {
        Gate::authorize('production.manage');
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'revision', 'rejected'])],
            'evidence' => ['required', 'string', 'max:2000'],
        ]);
        $this->production->review($id, $design, $data['status'], $data['evidence'], $request->user()->id);

        return back()->with('status', 'Keputusan desain dicatat.');
    }

    public function start(Request $request, int $id): RedirectResponse
    {
        $this->authorizeWork($id, manage: true);
        $this->production->start($id, $request->user()->id);

        return back()->with('status', 'Pengerjaan dimulai.');
    }

    public function issue(Request $request, int $id): RedirectResponse
    {
        $this->authorizeWork($id, manage: true);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'], 'issue_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'quantity' => ['required', 'integer', 'between:1,10000000000'],
            'product_id' => ['nullable', 'exists:products,id'],
        ]);
        $this->production->issue($id, $data, $request->user()->id);

        return back()->with('status', 'Bahan masuk WIP.');
    }

    public function planMaterial(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('production.manage');
        $data = $request->validate(['product_id' => ['required', 'exists:products,id'], 'planned' => ['required', 'integer', 'between:1,10000000000']]);
        $this->production->planMaterial($id, $data, $request->user()->id);

        return back()->with('status', 'Kebutuhan bahan tambahan disimpan.');
    }

    public function returnMaterial(Request $request, int $id): RedirectResponse
    {
        $this->authorizeWork($id, manage: true);
        $data = $request->validate([
            'work_material_id' => ['required', 'exists:work_materials,id'], 'quantity' => ['required', 'integer', 'between:1,10000000000'],
            'request_key' => ['required', 'uuid'], 'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
        ]);
        $this->production->returnMaterial($id, $data, $request->user()->id);

        return back()->with('status', 'Sisa bahan dikembalikan ke persediaan.');
    }

    public function allocateExpense(Request $request, int $id): RedirectResponse
    {
        abort_unless(Gate::check(['production.manage', 'finance.view_cost', 'finance.post']), 403);
        $data = $request->validate([
            'expense_id' => ['required', 'exists:expenses,id'], 'amount' => ['required', 'integer', 'between:1,1000000000000'],
            'category' => ['required', Rule::in(['direct_labor', 'overhead'])], 'reason' => ['required', 'string', 'max:2000'],
            'request_key' => ['required', 'uuid'], 'allocated_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
        ]);
        $this->production->allocateExpense($id, $data, $request->user()->id);

        return back()->with('status', 'Biaya produksi dialokasikan ke WIP.');
    }

    public function finishWork(Request $request, int $id): RedirectResponse
    {
        $work = $this->authorizeWork($id, manage: true);
        $data = $request->validate([
            'completed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'good' => ['required', 'integer', 'between:0,10000000000'],
            'rejected' => ['required', 'integer', 'between:0,10000000000'],
            'qc_notes' => [Rule::requiredIf($request->integer('rejected') > 0), 'nullable', 'string', 'max:2000'],
            'continue_to_delivery' => ['sometimes', 'boolean'],
        ], ['qc_notes.required' => 'Tulis alasan reject.'], ['good' => 'hasil baik', 'rejected' => 'reject']);
        if ($data['good'] + $data['rejected'] === 0) {
            return back()->withInput()->withErrors(['good' => 'Isi hasil baik atau reject.']);
        }
        $this->production->finish($id, $data, $request->user()->id);
        $message = 'Produksi selesai: '.number_format($data['good'], 0, ',', '.').' pcs siap dikirim.';
        if (($data['continue_to_delivery'] ?? false) && $data['good'] > 0 && Gate::any(['delivery.manage', 'delivery.view'])) {
            $order = DB::table('sales_order_items')->where('id', $work->sales_order_item_id)->value('sales_order_id');

            return redirect()->route('deliveries.index', ['order' => $order])->with('status', $message);
        }

        return back()->with('status', $message);
    }

    public function complete(Request $request, int $id): RedirectResponse
    {
        $work = $this->authorizeWork($id, manage: true);
        $data = $request->validate([
            'completed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'good' => ['required', 'integer', 'between:0,10000000000'],
            'rejected' => ['required', 'integer', 'between:0,10000000000'],
            'abnormal_rejected' => ['required', 'integer', 'between:0,10000000000', 'lte:rejected'],
            'qc_notes' => [Rule::requiredIf($request->integer('rejected') > 0), 'nullable', 'string', 'max:2000'],
            'qc_approved' => ['accepted'],
            'continue_to_delivery' => ['sometimes', 'boolean'],
        ]);
        $continueToDelivery = $data['continue_to_delivery'] ?? false;
        if ($continueToDelivery) {
            abort_unless(Gate::any(['delivery.manage', 'delivery.view']), 403);
        }
        unset($data['qc_approved'], $data['continue_to_delivery']);
        $this->production->complete($id, $data, $request->user()->id);

        if ($continueToDelivery) {
            $good = DB::table('work_orders')->where('id', $id)->value('good');
            if ($good > 0) {
                $order = DB::table('sales_order_items')->where('id', $work->sales_order_item_id)->value('sales_order_id');

                return redirect()->route('deliveries.index', ['order' => $order])->with('status', 'Hasil QC diposting.');
            }

            return back()->with('status', 'Hasil QC diposting. Tidak ada hasil baik untuk dikirim dari work order ini.');
        }

        return back()->with('status', 'Hasil QC diposting.');
    }

    public function deliveries(Request $request, OdooFulfillment $legacy): View
    {
        abort_unless(Gate::any(['delivery.manage', 'delivery.view']), 403);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'order' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = $filters['q'] ?? null;
        $document = null;
        $draftForm = [];
        if (isset($filters['order'])) {
            Gate::authorize('sales.manage');
            $document = DB::table('sales_orders')->find($filters['order'], ['id', 'number', 'status']);
            abort_unless($document, 404);
            if (Gate::allows('delivery.manage') && ! in_array($document->status, ['draft', 'cancelled', 'selesai'], true)) {
                $draftForm = [
                    'items' => DB::table('sales_order_items')->where('sales_order_id', $document->id)
                        ->whereRaw('quantity > net_delivered + in_transit')->orderBy('id')->get(),
                    'legacyFulfillment' => $legacy->report($document->id),
                    'deliveryKey' => (string) Str::uuid(),
                ];
            }
        }

        $deliveries = DB::table('deliveries as delivery')
            ->join('customers as customer', 'customer.id', '=', 'delivery.customer_id')
            ->when($document, fn (Builder $query) => $query->where('delivery.sales_order_id', $document->id))
            ->when(filled($search), function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn (Builder $match) => $match->where('delivery.number', 'like', $term)->orWhere('customer.name', 'like', $term)
                    ->orWhere('delivery.courier', 'like', $term)
                    ->orWhereExists(fn (Builder $items) => $items->from('delivery_items as line')
                        ->join('sales_order_items as item', 'item.id', '=', 'line.sales_order_item_id')
                        ->whereColumn('line.delivery_id', 'delivery.id')->where('item.name', 'like', $term)));
            })
            ->latest('delivery.id')->paginate(25, ['delivery.id', 'delivery.number', 'delivery.status', 'delivery.dispatch_on', 'customer.name as customer'])
            ->withQueryString();

        return view('erp.deliveries', compact('deliveries', 'document', 'draftForm'));
    }

    public function createDelivery(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'], 'dispatch_on' => ['required', 'date_format:Y-m-d'],
            'courier' => ['required', 'string', 'max:255'], 'delivery_cost' => ['required', 'integer', 'between:0,1000000000000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:sales_order_item_id,quantity'],
            'items.*.sales_order_item_id' => ['required', 'distinct', 'exists:sales_order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $data['items'] = array_filter($data['items'], fn (array $line): bool => $line['quantity'] > 0);
        abort_if($data['items'] === [], 422, 'Masukkan jumlah yang akan dikirim.');

        $delivery = $this->delivery->create($id, $data, $request->user()->id);
        if ($request->input('return_to') === 'order') {
            return redirect()->to(route('sales-orders.show', $id).'#order-delivery')->with('status', 'Draft surat jalan disimpan.');
        }

        return redirect()->route('deliveries.show', $delivery);
    }

    /**
     * The delivery note opened from its sales order page, keeping the order as the surrounding page.
     */
    public function showOrderDelivery(OdooFulfillment $legacy, int $order, int $id): View
    {
        abort_unless(DB::table('deliveries')->where(['id' => $id, 'sales_order_id' => $order])->exists(), 404);

        return $this->showDelivery($legacy, $id)->with('orderContext', DB::table('sales_orders')->find($order, ['id', 'number']));
    }

    public function showDelivery(OdooFulfillment $legacy, int $id): View
    {
        abort_unless(Gate::any(['delivery.manage', 'delivery.view']), 403);
        $canManage = Gate::allows('delivery.manage');
        $columns = ['id', 'number', 'sales_order_id', 'customer_id', 'status', 'courier', 'dispatch_on', 'delivered_on'];
        if ($canManage) {
            $columns = [...$columns, 'address', 'receiver', 'proof_path', 'delivery_cost'];
        }
        $delivery = DB::table('deliveries')->find($id, $columns);
        abort_unless($delivery, 404);

        $items = DB::table('delivery_items as line')->join('sales_order_items as item', 'item.id', '=', 'line.sales_order_item_id')
            ->where('delivery_id', $id)->get(['line.id', 'line.sales_order_item_id', 'line.quantity', 'line.returned', 'item.product_id', 'item.name', 'item.sku', 'item.description']);
        $reviewDraft = $canManage && $delivery->status === 'draft';

        return view('erp.delivery-detail', [
            'delivery' => $delivery, 'canManage' => $canManage, 'items' => $items,
            'stockPreview' => $reviewDraft ? $this->delivery->previewStock($items) : [],
            // Work still waiting for its QC result, so the delivery note can point straight to it.
            'openWork' => $reviewDraft && Gate::any(['production.manage', 'production.assigned']) ? DB::table('work_orders')
                ->whereIn('sales_order_item_id', $items->pluck('sales_order_item_id'))->whereIn('status', ['waiting_design', 'queued', 'in_progress'])
                ->orderBy('id')->pluck('id', 'sales_order_item_id') : collect(),
            'legacyCheck' => $reviewDraft ? $legacy->report($delivery->sales_order_id, $items->map(fn ($item): array => [
                'sales_order_item_id' => $item->sales_order_item_id, 'quantity' => $item->quantity,
            ])->all()) : null,
            'canSendLidFromWarehouse' => $reviewDraft
                && $items->contains(fn ($item): bool => $this->delivery->canSendLidFromWarehouse($item->sales_order_item_id, $item->sku)),
            'orderItems' => $canManage && $delivery->status === 'draft'
                ? DB::table('sales_order_items')->where('sales_order_id', $delivery->sales_order_id)
                    ->orderBy('id')->get(['id', 'sku', 'name', 'quantity', 'net_delivered', 'in_transit']) : collect(),
            'customer' => DB::table('customers')->where('id', $delivery->customer_id)->value('name'),
            'keys' => $canManage ? DB::table('delivery_items')->where('delivery_id', $id)->pluck('id')->mapWithKeys(fn (int $item): array => [$item => (string) Str::uuid()]) : collect(),
        ]);
    }

    public function dispatch(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $request->validate(['lid_from_warehouse' => ['sometimes', 'boolean']]);
        $this->delivery->dispatch($id, $request->user()->id, $request->boolean('lid_from_warehouse'));

        return back()->with('status', 'Barang dipindahkan ke transit.');
    }

    public function updateDelivery(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $data = $request->validate([
            'dispatch_on' => ['required', 'date_format:Y-m-d'],
            'courier' => ['required', 'string', 'max:255'],
            'delivery_cost' => ['required', 'integer', 'between:0,1000000000000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:sales_order_item_id,quantity'],
            'items.*.sales_order_item_id' => ['required', 'integer', 'distinct', 'exists:sales_order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $this->delivery->updateDraft($id, $data, $request->user()->id);

        if ($request->input('return_to') === 'order') {
            return back()->with('status', 'Draft surat jalan diperbarui.');
        }

        return redirect()->route('deliveries.index')->with('status', 'Draft surat jalan diperbarui.');
    }

    public function destroyDelivery(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $this->delivery->deleteDraft($id, $request->user()->id);

        if ($request->input('return_to') === 'order' && $order = $request->integer('order_id')) {
            return redirect()->to(route('sales-orders.show', $order).'#order-delivery')->with('status', 'Draft surat jalan dihapus.');
        }

        return redirect()->route('deliveries.index')->with('status', 'Draft surat jalan dihapus.');
    }

    public function receive(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $data = $request->validate([
            'delivered_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'receiver' => ['required', 'string', 'max:255'],
            'proof' => ['nullable', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192'],
        ]);
        $path = $request->file('proof')?->store('deliveries', 'local');
        abort_if($path === false, 500, 'Bukti penerimaan tidak dapat disimpan.');
        unset($data['proof']);
        try {
            $this->delivery->receive($id, $data + ['proof_path' => $path], $request->user()->id);
        } catch (Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
        if ($path && DB::table('deliveries')->where('id', $id)->value('proof_path') !== $path) {
            Storage::disk('local')->delete($path);
        }

        // The invoice follows the delivery by itself, so nobody has to remember to bill the customer.
        $status = 'Penerimaan customer dicatat.';
        $orderId = (int) DB::table('deliveries')->where('id', $id)->value('sales_order_id');
        try {
            if ($invoice = app(Billing::class)->invoiceDelivered($orderId, $data['delivered_on'], $request->user()->id)) {
                $status .= ' Invoice '.DB::table('invoices')->where('id', $invoice)->value('number').' otomatis diterbitkan.';
            }
        } catch (Throwable $error) {
            $status .= ' Invoice belum bisa dibuat otomatis: '.BillingController::reason($error);
        }

        return back()->with('status', $status);
    }

    public function deliveryProof(int $id): StreamedResponse
    {
        Gate::authorize('delivery.manage');
        $path = DB::table('deliveries')->where('id', $id)->value('proof_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function failDelivery(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()], 'reason' => ['required', 'string', 'max:2000'],
        ]);
        $this->delivery->fail($id, $data['date'], $data['reason'], $request->user()->id);

        return back()->with('status', 'Pengiriman gagal dicatat dan barang dari transit dikembalikan.');
    }

    public function returnDelivery(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('delivery.manage');
        $data = $request->validate([
            'delivery_item_id' => ['required', 'exists:delivery_items,id'], 'quantity' => ['required', 'integer', 'between:1,10000000000'],
            'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()], 'reason' => ['required', 'string', 'max:2000'],
            'usable' => ['required', 'boolean'], 'request_key' => ['required', 'uuid'],
        ]);
        $this->delivery->returnItem($id, $data, $request->user()->id);

        return back()->with('status', 'Retur barang dicatat.');
    }

    public function approveCredit(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.approve_credit');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->sales->approveCredit($id, $data['reason'], $request->user()->id);

        return back()->with('status', 'Otorisasi kredit dicatat.');
    }

    public function cancelOrder(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        abort_unless(DB::table('sales_orders')->where('id', $id)->exists(), 404);
        if (Sales::rejectNeedsControl($id)) {
            Gate::authorize('sales.control');
        }
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'finished_goods' => ['nullable', Rule::in(['stock', 'reject'])],
        ], ['reason.required' => 'Tulis alasan order ditolak.']);
        $this->sales->cancelOrder($id, $data['reason'], $request->user()->id, $data['finished_goods'] ?? 'stock');

        return back()->with('status', 'Order ditolak dan tetap tersimpan di daftar Order.');
    }

    private function workSummaries(): Builder
    {
        return DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')
            ->join('customers as customer', 'customer.id', '=', 'orders.customer_id')
            ->select('work.*')->addSelect('work.id', 'work.number', 'work.status', 'work.target_quantity', 'work.target_on', 'work.good', 'work.rejected',
                'item.sku', 'item.name', 'orders.id as order_id', 'orders.number as order_number', 'customer.name as customer_name');
    }

    /** Design files that open in the browser, by stored extension. */
    public const DESIGN_TYPES = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];

    /** Work order stages the production team sets with one tap. */
    public const WORK_STAGES = WorkStage::STAGES;

    public function workStage(Request $request, int $id): RedirectResponse
    {
        $work = Gate::any(['sales.manage', 'production.manage']) ? DB::table('work_orders')->find($id) : $this->authorizeWork($id);
        abort_unless($work, 404);
        $data = $request->validate(['stage' => ['required', Rule::in(array_keys(self::WORK_STAGES))]]);
        $orderId = (int) DB::table('sales_order_items')->where('id', $work->sales_order_item_id)->value('sales_order_id');
        if (WorkStage::supported()) {
            $next = app(WorkStage::class)->toggle($id, $data['stage'], $request->user()->id);
            $status = match ($next) {
                'antrean' => 'Tanda Dikerjakan dibatalkan.',
                'produksi' => $data['stage'] === 'pengantaran' ? 'Tanda Selesai dibatalkan.' : 'Work order ditandai Dikerjakan.',
                default => 'Work order ditandai Selesai.',
            };
        } else {
            $this->sales->changeStage($orderId, $data['stage'], $request->user()->id);
            $status = 'Tahap diubah ke '.self::WORK_STAGES[$data['stage']].'.';
        }

        return $request->input('return_to') === 'order'
            ? redirect()->route('sales-orders.linked', [$orderId, 'work-order', $id])->with('status', $status)
            : redirect()->route('work-orders.show', $id)->with('status', $status);
    }

    /** @return array{order_id: int, stage: string, system: string} */
    private function orderStage(int $orderId): array
    {
        $summary = Sales::addOrderSummary(DB::table('sales_orders as document')->where('document.id', $orderId))->first();

        return ['order_id' => $orderId, 'stage' => $summary->stage ?? 'dibuat', 'system' => $summary->system_stage ?? 'dibuat'];
    }

    /**
     * Production reads every work order and only taps its stage; owner and admin run the work order; sales follows
     * it and uploads the design.
     */
    private function authorizeWork(int $id, bool $manage = false, bool $design = false): stdClass
    {
        $allowed = match (true) {
            $manage => ['production.manage'],
            $design => ['production.manage', 'sales.manage'],
            default => ['production.manage', 'production.assigned', 'production.view', 'sales.manage'],
        };
        abort_unless(Gate::any($allowed), 403);
        $work = DB::table('work_orders')->find($id);
        abort_unless($work, 404);

        return $work;
    }
}
