<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Crm;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooFulfillment;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooOrders;
use App\Domain\Erp\OrderMargin;
use App\Domain\Erp\Production;
use App\Domain\Erp\PushNotifications;
use App\Domain\Erp\Sales;
use App\Domain\Erp\SalesDocumentList;
use App\Http\Controllers\Concerns\ExportsList;
use App\Http\Requests\StoreSalesDocumentRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SalesController extends Controller
{
    use ExportsList;

    public function __construct(private Sales $sales) {}

    public function index(Request $request, SalesDocumentList $list, string $type): View|BinaryFileResponse
    {
        $quote = $type === 'quotations';
        $canManage = Gate::allows('sales.manage');
        abort_unless($canManage || (! $quote && Gate::allows('sales.view_assigned')), 403);
        $search = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'customer' => ['nullable', 'integer'], 'pic' => ['nullable', 'integer'],
            'stage' => ['nullable', Rule::in([...array_keys(Sales::ORDER_STAGES), 'cancelled'])],
            'billing' => ['nullable', Rule::in(array_keys(Sales::BILLING_STATUSES))],
            'payment' => ['nullable', Rule::in(array_keys(Sales::PAYMENT_STATUSES))],
        ]);
        if (! $canManage) {
            unset($search['customer'], $search['pic']);
        }
        if ($this->wantsExport($request)) {
            $rows = $list->query($quote, $search, $canManage ? null : $request->user()->id)->lazy(500)->map(function ($row) use ($list): array {
                $row = $list->display($row);
                $stage = $row->imported ? 'Data lama' : (Sales::ORDER_STAGES[$row->stage ?? ''] ?? match ($row->status) {
                    'draft' => 'Draf', 'cancelled' => 'Ditolak', 'sent' => 'Terkirim', 'expired' => 'Kedaluwarsa', 'accepted' => 'Diterima', default => $row->status,
                });
                $shown = str_replace(['Rp', '.', ','], ['', '', '.'], $row->display_total);
                $total = is_numeric($shown) ? (int) round((float) $shown) : null;

                return [$row->number, $row->customer, $this->exportDate($row->document_date), $stage, $total];
            });

            return $this->exportList($request, $quote ? 'penawaran' : 'order', ['Nomor', 'Customer', 'Tanggal', 'Tahap', 'Nilai (Rp)'], $rows);
        }

        return view('erp.sales-index', [
            'quote' => $quote, 'canManage' => $canManage,
            'openQuotes' => $canManage && ! $quote ? DB::table('quotations')->whereIn('status', ['draft', 'sent', 'accepted'])->count() : 0,
            'documents' => $list->query($quote, $search, $canManage ? null : $request->user()->id)->paginate(25)->withQueryString()->through($list->display(...)),
            'customers' => $canManage ? DB::table('customers')->orderBy('name')->pluck('name', 'id') : collect(),
            'staff' => $canManage && ! $quote ? DB::table('users')->whereNotNull('role')->orderBy('name')->pluck('name', 'id') : collect(),
        ]);
    }

    public function showImported(OdooHistory $imports, OdooFulfillment $legacy, int $id, string $type): View|RedirectResponse
    {
        Gate::authorize('sales.manage');
        $quote = $type === 'quotations';
        $document = $imports->salesRecords($quote)->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->where('imported.id', $id)->first(['imported.*', 'source.encrypted_payload']);
        abort_unless($document, 404);
        if ($document->sales_order_id) {
            return redirect()->route('sales-orders.show', $document->sales_order_id);
        }
        $source = $imports->decode($document->encrypted_payload);
        $canEdit = Gate::allows('sales.revise');
        $details = $quote ? [] : $legacy->details($document->reference);
        $catalog = $canEdit && ! $quote ? $this->orderCatalog() : [];

        return view('erp.sales-imported', [
            'quote' => $quote,
            'document' => $document,
            'seller' => $source['Penjual'] ?? null,
            'activity' => $source['Aktivitas'] ?? null,
            'rawTotal' => $source['Total'] ?? null,
            'total' => filled($source['Total'] ?? null) ? 'Rp'.$imports->displayNumber($source['Total']) : '—',
            'canEdit' => $canEdit,
            'customers' => $canEdit ? DB::table('customers')->where('active', true)->orWhere('id', $document->customer_id)->orderBy('name')->pluck('name', 'id') : collect(),
            'statuses' => OdooHistory::SALE_STATUSES,
            'details' => $details,
            'snapshot' => hash('sha256', $document->encrypted_payload),
            'importedLines' => $catalog === [] ? [] : $this->importedLines($details, $catalog['products']),
        ] + $catalog);
    }

    public function saveImportedItems(Request $request, OdooOrders $orders, int $id): RedirectResponse
    {
        Gate::authorize('sales.revise');
        $data = $request->validate([
            'snapshot' => ['required', 'string', 'size:64'],
            'expected_total' => ['required', 'integer', 'min:0', 'max:'.Documents::MAX_DOCUMENT_VALUE],
            'reason' => ['required', 'string', 'max:2000'],
        ] + StoreSalesDocumentRequest::itemRules());
        $order = $orders->saveItems($id, $data, $request->user()->id);

        return redirect()->route('sales-orders.edit', $order)->with('status', 'Item tersimpan pada order yang sama.');
    }

    private function importedLines(array $details, Collection $products): array
    {
        $byName = $products->groupBy(fn ($product): string => $this->importedProductName($product->name));

        return array_map(function (array $row) use ($byName): array {
            $matches = $byName->get($this->importedProductName($row['produk'] ?? ''), collect());
            $units = (float) ($row['qty'] ?? 0);
            $price = (float) ($row['harga_satuan'] ?? 0);
            $discount = $units * $price - (float) ($row['subtotal'] ?? 0);
            $validPrice = isset($row['harga_satuan'], $row['subtotal']) && floor($price) === $price && floor($discount) === $discount && $discount >= 0;

            return [
                'product_id' => $matches->count() === 1 ? $matches->first()->id : null,
                'units' => $units > 0 && floor($units) === $units ? (int) $units : null,
                'unit_price' => $validPrice ? (int) $price : null,
                'discount' => $validPrice ? (int) $discount : 0,
                'description' => mb_substr($row['deskripsi'] ?? $row['produk'] ?? '', 0, 1000),
            ];
        }, $details);
    }

    private function importedProductName(string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }

    public function updateImported(Request $request, OdooHistory $imports, int $id, string $type): RedirectResponse
    {
        Gate::authorize('sales.revise');
        $quote = $type === 'quotations';
        abort_unless($imports->salesRecords($quote)->where('imported.id', $id)->exists(), 404);
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:120'],
            'recorded_at' => ['required', 'date'],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')],
            'seller' => ['nullable', 'string', 'max:255'],
            'activity' => ['nullable', 'string', 'max:2000'],
            'total' => ['required', 'numeric', 'between:0,1000000000000000'],
            'status' => ['required', Rule::in(OdooHistory::SALE_STATUSES)],
        ]);
        DB::transaction(fn () => $imports->updateSale($id, $data, $request->user()->id), 5);
        $route = $data['status'] === 'Penawaran' ? 'quotations.index' : 'sales-orders.index';

        return redirect()->route($route)->with('status', 'Data order diperbarui.');
    }

    public function edit(int $id, string $type): View
    {
        return $this->create($type, $id);
    }

    public function create(string $type, ?int $id = null): View
    {
        Gate::authorize('sales.manage');

        $document = $id ? DB::table($type)->find($id) : null;
        abort_if($id && ! $document, 404);
        if ($document) {
            abort_unless(Sales::canReviseStatus($type, $document->status, Gate::allows('sales.revise')), 403);
        }
        $operational = $document && $type === 'sales_orders' && ! $this->sales->canReviseOrderItems($document);
        $items = $id ? DB::table($type === 'quotations' ? 'quotation_items' : 'sales_order_items')
            ->where($type === 'quotations' ? 'quotation_id' : 'sales_order_id', $id)->orderBy('id')->get() : collect();
        $lines = $id && ! $operational ? $items->reject(fn ($line): bool => (bool) ($line->included_lid ?? false))
            ->map(fn ($line): array => (array) $line)->values()->all() : [[]];

        return view('erp.sales-form', [
            'document' => $document, 'existingLines' => $lines,
            'operational' => $operational,
            'orderItems' => $operational ? $items : collect(),
            'appendForm' => $operational ? $this->orderAppendForm($document, $items) : [],
            'type' => $type, 'quote' => $type === 'quotations',
            'customers' => $operational ? collect() : DB::table('customers')->where('active', true)
                ->when($document?->customer_id, fn ($query, $customer) => $query->orWhere('id', $customer))->orderBy('name')->pluck('name', 'id'),
            'leads' => $type === 'quotations' ? DB::table('leads')->whereNull('customer_id')->where('status', '!=', 'lost')->orderBy('name')->pluck('name', 'id') : collect(),
            'products' => $operational ? collect() : DB::table('products')->where('active', true)
                ->orWhereIn('id', array_column($lines, 'product_id'))->orderBy('name')->get(['id', 'sku', 'name', 'sale_price']),
            'conversions' => $operational ? collect() : DB::table('product_unit_conversions')->orderBy('unit')->get(['product_id', 'unit']),
            'staff' => DB::table('users')->where('active', true)->whereNotNull('role')->orderBy('name')->pluck('name', 'id'),
        ]);
    }

    public function store(StoreSalesDocumentRequest $request, string $type): RedirectResponse
    {
        $data = $request->validated();
        $actor = $request->user()->id;
        if ($data['continue_to_production'] ?? false) {
            $id = DB::transaction(function () use ($type, $data, $actor): int {
                $id = $this->sales->create($type, $data, $actor);
                if (filled($data['prospek'] ?? null)) {
                    app(Crm::class)->linkOffer((int) $data['prospek'], $id, $actor);
                }
                $this->sales->confirmOrder($id, $actor);

                return $id;
            }, 5);

            app(PushNotifications::class)->orderCreated($id, $actor);

            return redirect()->to(route('sales-orders.show', $id).'#order-production')->with('status', 'Order disimpan dan dikonfirmasi.');
        }

        $id = $this->sales->create($type, $data, $actor);
        if ($type === 'sales_orders') {
            if (filled($data['prospek'] ?? null)) {
                app(Crm::class)->linkOffer((int) $data['prospek'], $id, $actor);
            }
            app(PushNotifications::class)->orderCreated($id, $actor);
        }

        return redirect()->route($type === 'quotations' ? 'quotations.show' : 'sales-orders.show', $id)->with('status', 'Draft disimpan.');
    }

    public function update(StoreSalesDocumentRequest $request, int $id, string $type): RedirectResponse
    {
        $data = $request->validated();
        $canRevise = Gate::allows('sales.revise');
        $actor = $request->user()->id;
        if ($data['continue_to_production'] ?? false) {
            $confirmed = DB::transaction(function () use ($type, $id, $data, $canRevise, $actor): bool {
                $this->sales->revise($type, $id, $data, $canRevise, $actor);
                if (DB::table('sales_orders')->where('id', $id)->value('status') === 'draft') {
                    $this->sales->confirmOrder($id, $actor);

                    return true;
                }

                return false;
            }, 5);

            return redirect()->to(route('sales-orders.show', $id).'#order-production')
                ->with('status', $confirmed ? 'Perubahan disimpan dan order dikonfirmasi.' : 'Perubahan order disimpan.');
        }

        $this->sales->revise($type, $id, $data, $canRevise, $actor);

        if (($data['edit_scope'] ?? null) === 'operational') {
            return redirect()->route('sales-orders.show', $id)->with('status', 'Data operasional order disimpan.');
        }

        return redirect()->route($type === 'quotations' ? 'quotations.index' : 'sales-orders.index')->with('status', 'Perubahan dokumen disimpan.');
    }

    public function addOrderItems(Request $request, int $id): RedirectResponse
    {
        Gate::authorize(DB::table('sales_orders')->where('id', $id)->value('status') === 'draft' ? 'sales.manage' : 'sales.revise');
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'return_to' => ['sometimes', Rule::in(['edit'])],
        ] + StoreSalesDocumentRequest::itemRules());
        $this->sales->addOrderItems($id, $data, $request->user()->id);
        $route = ($data['return_to'] ?? null) === 'edit' ? 'sales-orders.edit' : 'sales-orders.show';

        return redirect()->to(route($route, $id).'#order-items')->with('status', 'Item baru berhasil ditambahkan ke order.');
    }

    /**
     * The design production prints from: per work order, the newest version that was approved or added by an admin or owner.
     *
     * @param  Collection<int, int>  $workIds
     */
    private function orderDesigns(Collection $workIds): Collection
    {
        return DB::table('design_versions as design')
            ->join('work_orders as work', 'work.id', '=', 'design.work_order_id')
            ->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->join('users as author', 'author.id', '=', 'design.actor_id')
            ->whereIn('design.work_order_id', $workIds)
            ->where(fn ($trusted) => $trusted->where('design.status', 'approved')->orWhereIn('author.role', ['owner', 'admin']))
            ->orderBy('item.id')->orderBy('work.id')->orderByDesc('design.version')
            ->get(['design.id', 'design.work_order_id', 'design.version', 'design.status', 'design.file_path', 'work.number as work_number', 'item.name as product'])
            ->unique('work_order_id')->values();
    }

    public function show(SalesDocumentList $list, Production $production, OdooFulfillment $legacy, int $id, string $type): View
    {
        if (Gate::denies('sales.manage')) {
            abort_unless($type === 'sales_orders' && Gate::allows('sales.view_assigned'), 403);
            $userId = auth()->id();
            abort_unless($list->assignedOrders($userId)->where('item.sales_order_id', $id)->exists(), 403);
            $document = DB::table('sales_orders as document')->join('customers as customer', 'customer.id', '=', 'document.customer_id')
                ->where('document.id', $id)->first(['document.number', 'document.status', 'document.order_date', 'document.target_on', 'document.notes', 'customer.name as customer']);
            abort_unless($document, 404);
            $items = DB::table('sales_order_items as item')->where('item.sales_order_id', $id)
                ->orderBy('item.id')->get(['item.id', 'sku', 'name', 'description', 'quantity']);
            $works = DB::table('work_orders')->whereIn('sales_order_item_id', $items->pluck('id'))->where('status', '!=', 'cancelled')
                ->orderBy('id')->get(['id', 'number', 'sales_order_item_id', 'target_quantity', 'target_on', 'status', 'stage'])
                ->groupBy('sales_order_item_id');
            $designs = $this->orderDesigns($works->flatten()->pluck('id'));

            return view('erp.sales-production', compact('document', 'items', 'works', 'designs'));
        }

        $document = DB::table($type)->where('id', $id)->first();
        abort_unless($document, 404);
        $quote = $type === 'quotations';
        $items = DB::table($quote ? 'quotation_items' : 'sales_order_items')
            ->where($quote ? 'quotation_id' : 'sales_order_id', $id)->orderBy('id')->get();
        $workTargets = collect();
        if (! $quote && Gate::allows('production.manage')) {
            $workTargets = $production->workTargets($id, $items);
        }
        $legacyFulfillment = $quote ? null : $legacy->report($id);

        return view('erp.sales-detail', [
            'quote' => $quote, 'document' => $document, 'items' => $items,
            'canEditDocument' => Sales::canReviseStatus($type, $document->status, Gate::allows('sales.revise')),
            'appendForm' => $quote ? [] : $this->orderAppendForm($document, $items),
            'invoices' => ! $quote && Gate::allows('invoice.draft') ? DB::table('invoices')->where('sales_order_id', $id)->latest('id')->get(['id', 'number', 'status', 'total']) : collect(),
            'jobs' => ! $quote ? DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')->where('item.sales_order_id', $id)->latest('work.id')->select('work.*')->addSelect(['work.id', 'work.number', 'work.status', 'work.good', 'work.rejected', 'work.target_quantity', 'item.sku', 'item.name as item_name'])->get() : collect(),
            'workTargets' => $workTargets,
            'legacyFulfillment' => $legacyFulfillment,
            'fulfillment' => $quote ? null : OdooFulfillment::orderProgress($items, $legacyFulfillment),
            'canChooseDesign' => $workTargets->isNotEmpty() && Production::supportsDesignChoice(),
            'shipments' => ! $quote ? DB::table('deliveries')->where('sales_order_id', $id)->latest('id')->get(['id', 'number', 'status', 'courier']) : collect(),
            'staff' => ! $quote && Gate::allows('production.manage') ? DB::table('users')->where('active', true)->whereIn('role', ['owner', 'admin', 'production'])->orderBy('name')->pluck('name', 'id') : collect(),
            'reservations' => ! $quote ? DB::table('stock_reservations')->whereIn('sales_order_item_id', $items->pluck('id'))->get(['sales_order_item_id', 'needed', 'held', 'issued'])->keyBy('sales_order_item_id') : collect(),
            'orderPayments' => ! $quote ? DB::table('payment_allocations as allocation')->join('invoices as invoice', 'invoice.id', '=', 'allocation.invoice_id')
                ->join('payments as payment', 'payment.id', '=', 'allocation.payment_id')->where('invoice.sales_order_id', $id)->latest('payment.id')
                ->get(['payment.id', 'payment.number', 'payment.status', 'payment.actual_paid_on', 'payment.proof_path', 'allocation.amount', 'invoice.number as invoice_number']) : collect(),
            'payableInvoices' => ! $quote ? DB::table('invoices')->where(['sales_order_id' => $id, 'status' => 'posted'])->whereRaw('total > paid_amount + credited_amount')
                ->orderBy('id')->get(['id', 'number', DB::raw('total - paid_amount - credited_amount as outstanding')]) : collect(),
            'cashAccounts' => ! $quote && Gate::allows('finance.post') ? DB::table('accounts')->where(['active' => true, 'is_cash' => true])->orderBy('name')->pluck('name', 'id') : collect(),
            'paymentKey' => (string) Str::uuid(),
            'canEditItems' => $canEditItems = ! $quote && $this->canEditItems($document, $items),
            'lineCatalog' => $canEditItems ? $this->orderCatalog() : null,
            'lockedLines' => $canEditItems && ! $this->sales->canReviseOrderItems($document) ? DB::table('sales_order_items as item')->where('item.sales_order_id', $id)
                ->where(fn ($query) => $query->whereExists(fn ($work) => $work->from('work_orders')->whereColumn('work_orders.sales_order_item_id', 'item.id'))
                    ->orWhereExists(fn ($sent) => $sent->from('delivery_items')->whereColumn('delivery_items.sales_order_item_id', 'item.id'))
                    ->orWhereExists(fn ($issued) => $issued->from('stock_reservations')->whereColumn('stock_reservations.sales_order_item_id', 'item.id')->where('stock_reservations.issued', '>', 0)))
                ->pluck('item.id')->flip() : collect(),
            'detailCustomers' => ! $quote && $this->sales->canReviseOrderItems($document) ? DB::table('customers')->where('active', true)->orWhere('id', $document->customer_id)->orderBy('name')->pluck('name', 'id') : null,
            'deleteBlocker' => $quote ? null : Sales::deleteBlocker($id),
            'summary' => $quote ? null : Sales::addOrderSummary(DB::table('sales_orders as document')->where('document.id', $id))->first(),
            'billing' => ! $quote ? DB::table('invoices')->where('sales_order_id', $id)->where('status', 'posted')
                ->selectRaw('COALESCE(SUM(total - credited_amount), 0) as billed, COALESCE(SUM(paid_amount), 0) as paid')->first() : null,
            'draftInvoices' => ! $quote ? DB::table('invoices')->where('sales_order_id', $id)->where('status', 'draft')->count() : 0,
            'deliveryKey' => (string) Str::uuid(),
            'customer' => DB::table('customers')->find($document->customer_id),
            'lead' => $quote ? DB::table('leads')->find($document->lead_id) : null,
            'timeline' => DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
                ->where('entity_type', $type)->where('entity_id', $id)->latest('audit_logs.id')
                ->get(['action', 'entity_type', 'before', 'after', 'audit_logs.created_at', 'users.name as actor']),
            'history' => $quote ? collect() : $this->orderHistory($id),
            'expired' => $quote && in_array($document->status, ['draft', 'sent'], true) && $document->valid_until < Documents::today(),
            'converted' => $quote ? DB::table('sales_orders')->where('quotation_id', $id)->first(['id', 'number']) : null,
        ]);
    }

    /**
     * Whether the order page may change or remove existing lines.
     */
    private function canEditItems(stdClass $document, Collection $items): bool
    {
        return Gate::allows('sales.manage') && $document->status !== 'cancelled' && ! $items->contains('sku', OdooOrders::PLACEHOLDER_SKU)
            && Sales::canReviseStatus('sales_orders', $document->status, Gate::allows('sales.revise'));
    }

    private function orderAppendForm(stdClass $document, Collection $items): array
    {
        $hasTemporaryTotal = $items->contains('sku', OdooOrders::PLACEHOLDER_SKU);
        $allowed = (Gate::allows('sales.revise') || ($document->status === 'draft' && Gate::allows('sales.manage'))) && Sales::canAddOrderItems($document->status);
        $canAppendItems = $allowed && ! $hasTemporaryTotal;

        return [
            'canAppendItems' => $canAppendItems,
            'hasTemporaryTotal' => $allowed && $hasTemporaryTotal,
            'canReplaceTemporaryTotal' => $allowed && $hasTemporaryTotal && $this->sales->canReviseOrderItems($document),
        ] + ($canAppendItems ? $this->orderCatalog() : ['products' => collect(), 'conversions' => collect()]);
    }

    private function orderCatalog(): array
    {
        $products = DB::table('products')->where('active', true)
            ->where('sku', '!=', OdooOrders::PLACEHOLDER_SKU)->orderBy('name')->get(['id', 'sku', 'name', 'sale_price']);

        return [
            'products' => $products,
            'conversions' => $products->isEmpty() ? collect() : DB::table('product_unit_conversions')
                ->whereIn('product_id', $products->pluck('id'))->orderBy('unit')->get(['product_id', 'unit']),
        ];
    }

    public function quoteAction(Request $request, int $id, string $action): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate(['evidence' => [$action === 'accept' ? 'required' : 'nullable', 'string', 'max:2000']]);
        $this->sales->changeQuote($id, $action, $data['evidence'] ?? null, $request->user()->id);

        return back()->with('status', 'Status penawaran diperbarui.');
    }

    public function convert(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate(['address' => ['nullable', 'string', 'max:2000']]);
        $orderId = $this->sales->convertQuote($id, $data['address'] ?? null, $request->user()->id);

        return redirect()->route('sales-orders.show', $orderId);
    }

    public function revise(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate(['valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Documents::today()]]);

        return redirect()->route('quotations.show', $this->sales->reviseQuote($id, $data['valid_until'], $request->user()->id));
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');

        try {
            $number = $this->sales->deleteOrder($id, $request->user()->id);
        } catch (QueryException) {
            return back()->withErrors(['order' => 'Order ini sudah punya dokumen terkait sehingga tidak bisa dihapus. Batalkan order sebagai gantinya.']);
        }

        return redirect()->route('sales-orders.index')->with('status', 'Order '.$number.' dihapus.');
    }

    /**
     * Repeat or delete the orders ticked in the order list.
     */
    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize('sales.manage');
        if ($request->input('action') === 'activate') {
            $legacy = $request->validate([
                'legacy' => ['required', 'array', 'min:1', 'max:100'],
                'legacy.*' => ['integer', 'distinct'],
            ], ['legacy.required' => 'Centang minimal satu order lama.'])['legacy'];
            try {
                $moved = app(OdooOrders::class)->activate($legacy, $request->user()->id);
            } catch (RuntimeException $error) {
                return back()->withErrors(['order' => $error->getMessage()]);
            }

            return back()->with('status', $moved === [] ? 'Order lama yang dipilih sudah aktif.'
                : count($moved).' order lama diaktifkan. Buka ordernya untuk membuat invoice.');
        }
        $data = $request->validate([
            'action' => ['required', Rule::in(['repeat', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'distinct', Rule::exists('sales_orders', 'id')],
        ], ['ids.required' => 'Centang minimal satu order (order lama hanya bisa diaktifkan).']);
        $actor = $request->user()->id;

        if ($data['action'] === 'repeat') {
            $created = array_map(fn (int $id): int => $this->sales->duplicateOrder($id, $actor), $data['ids']);
            foreach ($created as $newId) {
                app(PushNotifications::class)->orderCreated($newId, $actor, true);
            }
            if (count($created) === 1) {
                return redirect()->route('sales-orders.show', $created[0])->with('status', 'Draft repeat order dibuat. Periksa lalu konfirmasi.');
            }

            return redirect()->route('sales-orders.index', ['stage' => 'dibuat'])->with('status', count($created).' draft repeat order dibuat.');
        }

        $deleted = [];
        $skipped = [];
        foreach ($data['ids'] as $id) {
            $number = DB::table('sales_orders')->where('id', $id)->value('number');
            if ($blocker = Sales::deleteBlocker($id)) {
                $skipped[] = $number.' ('.$blocker.')';

                continue;
            }
            $deleted[] = $this->sales->deleteOrder($id, $actor);
        }
        $redirect = redirect()->route('sales-orders.index');
        if ($skipped !== []) {
            $redirect->withErrors(['order' => 'Tidak dihapus: '.implode(', ', $skipped).'. Batalkan order tersebut sebagai gantinya.']);
        }

        return $redirect->with('status', $deleted === [] ? null : count($deleted).' order dihapus: '.implode(', ', $deleted).'.');
    }

    public function changeStage(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate(['stage' => ['required', Rule::in(array_keys(Sales::ORDER_STAGES))]]);
        $this->sales->changeStage($id, $data['stage'], $request->user()->id);

        return redirect()->route('sales-orders.show', $id)->with('status', 'Tahap order diubah ke '.Sales::ORDER_STAGES[$data['stage']].'.');
    }

    /**
     * Open a work order, invoice, or payment of an order inside the order, so the page keeps the order as its parent.
     */
    public function showDocument(int $order, string $type, int $id): View
    {
        $belongs = match ($type) {
            'work-order' => DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
                ->where(['work.id' => $id, 'item.sales_order_id' => $order])->exists(),
            'invoice' => DB::table('invoices')->where(['id' => $id, 'sales_order_id' => $order])->exists(),
            'payment' => DB::table('payment_allocations as allocation')->join('invoices as invoice', 'invoice.id', '=', 'allocation.invoice_id')
                ->where(['allocation.payment_id' => $id, 'invoice.sales_order_id' => $order])->exists(),
        };
        abort_unless($belongs, 404);
        [$controller, $method] = match ($type) {
            'work-order' => [FulfillmentController::class, 'work'],
            'invoice' => [BillingController::class, 'invoice'],
            'payment' => [BillingController::class, 'payment'],
        };

        return app()->call([app($controller), $method], ['id' => $id])
            ->with('orderContext', DB::table('sales_orders')->find($order, ['id', 'number']));
    }

    public function updateLine(Request $request, int $id, int $line): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'unit' => ['required', 'string', 'max:30'],
            'units' => ['required', 'integer', 'between:1,1000000'],
            'unit_price' => ['required', 'integer', 'between:0,1000000000'],
            'edit_line' => ['sometimes', 'integer'],
        ]);
        $this->sales->changeOrderLine($id, $line, (int) $data['version'], $data, Gate::allows('sales.revise'), $request->user()->id);

        return redirect()->to(route('sales-orders.show', $id).'#order-items')->with('status', 'Item order disimpan.');
    }

    public function destroyLine(Request $request, int $id, int $line): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->sales->changeOrderLine($id, $line, (int) $data['version'], null, Gate::allows('sales.revise'), $request->user()->id);

        return redirect()->to(route('sales-orders.show', $id).'#order-items')->with('status', 'Item dihapus dari order.');
    }

    public function updateDetails(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        if (Documents::supportsOrderFlags()) {
            $request->merge(['urgent' => $request->boolean('urgent') ? 1 : 0]);
        }
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'customer_id' => ['sometimes', 'integer', Rule::exists('customers', 'id')],
            'order_date' => ['sometimes', 'date_format:Y-m-d'],
            'requested_on' => ['nullable', 'date_format:Y-m-d'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'urgent' => ['sometimes', 'boolean'],
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'edit_details' => ['sometimes', 'boolean'],
        ]);
        $this->sales->updateOrderDetails($id, $data, Gate::allows('sales.revise'), $request->user()->id);

        return redirect()->route('sales-orders.show', $id)->with('status', 'Data order disimpan.');
    }

    public function destroyQuote(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $number = $this->sales->deleteDraftQuote($id, $request->user()->id);

        return redirect()->route('quotations.index')->with('status', 'Penawaran '.$number.' dihapus.');
    }

    public function duplicate(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');

        return redirect()->route('sales-orders.show', $this->sales->duplicateOrder($id, $request->user()->id));
    }

    /**
     * Note a direct cost (sablon, ongkir, …) against an order so its margin counts it. It is a costing note for the
     * margin only and does not record money paid out.
     */
    public function addCost(Request $request, int $id, Audit $audit): RedirectResponse
    {
        Gate::authorize('finance.view_cost');
        abort_unless(OrderMargin::supported() && DB::table('sales_orders')->where('id', $id)->exists(), 404);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $costId = DB::table('order_costs')->insertGetId($data + ['sales_order_id' => $id, 'actor_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $audit->record($request->user()->id, 'order.cost_add', 'sales_orders', $id, after: $data + ['cost_id' => $costId]);

        return redirect()->to(route('sales-orders.show', $id).'#order-margin')->with('status', 'Biaya langsung dicatat.');
    }

    public function removeCost(Request $request, int $id, int $cost, Audit $audit): RedirectResponse
    {
        Gate::authorize('finance.view_cost');
        $row = DB::table('order_costs')->where(['id' => $cost, 'sales_order_id' => $id])->first();
        abort_unless($row, 404);
        DB::table('order_costs')->where('id', $cost)->delete();
        $audit->record($request->user()->id, 'order.cost_remove', 'sales_orders', $id, before: ['description' => $row->description, 'amount' => $row->amount]);

        return redirect()->to(route('sales-orders.show', $id).'#order-margin')->with('status', 'Biaya langsung dihapus.');
    }

    public function offer(Request $request, int $id, string $action): RedirectResponse
    {
        Gate::authorize('sales.manage');
        abort_unless(Documents::supportsOffers(), 404);
        $this->sales->offerAction($id, $action, $request->user()->id);

        return redirect()->route('sales-orders.show', $id)->with('status', match ($action) {
            'sent' => 'Penawaran ditandai terkirim ke customer.',
            'rejected' => 'Penawaran ditandai ditolak customer.',
            default => 'Penawaran dibuka lagi.',
        });
    }

    public function confirm(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('sales.manage');
        $this->sales->confirmOrder($id, $request->user()->id);

        return back()->with('status', 'Order dikonfirmasi.');
    }

    /** Everything that happened to an order and the invoices, payments, deliveries, and work orders made from it. */
    private function orderHistory(int $id): Collection
    {
        $invoices = DB::table('invoices')->where('sales_order_id', $id)->pluck('id');

        return app(Audit::class)->history([
            'sales_orders' => [$id],
            'invoices' => $invoices,
            'payments' => DB::table('payment_allocations')->whereIn('invoice_id', $invoices)->pluck('payment_id'),
            'deliveries' => DB::table('deliveries')->where('sales_order_id', $id)->pluck('id'),
            'work_orders' => DB::table('work_orders')->join('sales_order_items as item', 'item.id', '=', 'work_orders.sales_order_item_id')
                ->where('item.sales_order_id', $id)->pluck('work_orders.id'),
        ]);
    }
}
