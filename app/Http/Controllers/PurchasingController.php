<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Accounting;
use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooManualImports;
use App\Domain\Erp\OdooStockOpening;
use App\Domain\Erp\Purchasing;
use App\Domain\Erp\Stock;
use App\Http\Controllers\Concerns\ExportsList;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class PurchasingController extends Controller
{
    use ExportsList;

    public function __construct(private Purchasing $purchasing) {}

    public function index(Request $request): View|BinaryFileResponse
    {
        Gate::authorize('purchasing.manage');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', Rule::in(array_keys(Purchasing::STAGES))],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        app(OdooManualImports::class)->fillLegacyBuyers();
        $search = trim((string) ($filters['q'] ?? ''));
        $orders = DB::table('purchase_orders as po')->join('vendors', 'vendors.id', '=', 'po.vendor_id')
            ->leftJoin('users as buyer', 'buyer.id', '=', 'po.buyer_id')
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn ($match) => $match->where('po.number', 'like', $term)->orWhere('vendors.name', 'like', $term)
                    ->orWhere('buyer.name', 'like', $term)->orWhere('po.buyer_name', 'like', $term)
                    ->orWhereExists(fn ($items) => $items->from('purchase_order_items as item')->whereColumn('item.purchase_order_id', 'po.id')
                        ->where(fn ($item) => $item->where('item.name', 'like', $term)->orWhere('item.sku', 'like', $term))));
            })
            ->when($filters['stage'] ?? null, fn ($query, string $stage) => $query->whereIn('po.status', Purchasing::STAGE_STATUSES[$stage]))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('po.order_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('po.order_date', '<=', $to))
            ->orderByDesc('po.order_date')->orderByDesc('po.id');
        if ($this->wantsExport($request)) {
            $stageOf = fn (string $status): string => collect(Purchasing::STAGE_STATUSES)->search(fn (array $statuses): bool => in_array($status, $statuses, true)) ?: $status;

            return $this->exportList($request, 'biaya-operasional', ['Nomor', 'Tanggal', 'Vendor', 'Pembeli', 'Tahap', 'Total (Rp)'], $orders
                ->select('po.number', 'po.order_date', 'po.status', 'po.total', 'vendors.name as vendor', DB::raw('coalesce(buyer.name, po.buyer_name) as buyer'))
                ->lazy(500)->map(fn ($row): array => [$row->number, $this->exportDate($row->order_date), $row->vendor, $row->buyer,
                    $row->status === 'cancelled' ? 'Batal' : (Purchasing::STAGES[$stageOf($row->status)] ?? $row->status), (int) $row->total]));
        }
        $orders = $orders
            ->paginate(25, ['po.id', 'po.number', 'po.order_date', 'po.expected_on', 'po.status', 'po.total', 'po.is_history', 'vendors.name as vendor',
                DB::raw('coalesce(buyer.name, po.buyer_name) as buyer')])
            ->withQueryString();

        return view('erp.purchase-index', ['orders' => $orders, 'search' => $search]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('purchasing.manage');
        $source = $request->integer('repeat') ? DB::table('purchase_orders')->find($request->integer('repeat')) : null;
        $lines = $source ? $this->lines($source->id) : [];

        return view('erp.purchase-form', [
            'order' => null,
            'legacy' => null,
            'source' => $source,
            'lines' => $lines === [] ? [[]] : $lines,
            'vendors' => DB::table('vendors')->where('active', true)->orderBy('name')->pluck('name', 'id'),
            'warehouses' => DB::table('warehouses')->orderBy('name')->pluck('name', 'id'),
            'buyers' => DB::table('users')->where('active', true)->orderBy('name')->pluck('name', 'id'),
            'products' => $this->withStock(DB::table('products')->where('active', true)->whereIn('type', ['raw', 'consumable'])->orderBy('name')),
            'conversions' => DB::table('product_unit_conversions')->orderBy('unit')->get(['product_id', 'unit']),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function lines(int $orderId): array
    {
        return DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->orderBy('id')
            ->get(['product_id', 'description', 'unit', 'units', 'unit_price', 'discount'])->map(fn ($line): array => (array) $line)->all();
    }

    public function createFromImport(int $id, OdooHistory $history): View
    {
        Gate::authorize('purchasing.manage');
        $record = $history->records('purchase.legacy')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->where('imported.id', $id)->first(['imported.id', 'imported.reference', 'imported.name',
                'imported.recorded_at', 'source.encrypted_payload']);
        abort_unless($record, 404);
        abort_if(DB::table('audit_logs')->where(['action' => 'import.purchase_activated',
            'entity_type' => 'imported_records', 'entity_id' => $id])->exists(), 409, 'PO lama ini sudah diaktifkan.');
        $fields = $history->decode($record->encrypted_payload);
        $record->total = (int) $fields['Total'];
        $record->vendor_id = DB::table('odoo_history_records')->where(['dataset' => 'vendor.contacts',
            'reference' => $fields['Kode Pemasok']])->value('vendor_id');
        $record->order_date = substr($record->recorded_at, 0, 10);
        $lines = [];
        $detailBatch = DB::table('import_batches')->where('dataset', 'migration.purchase_order_detail')
            ->where('status', 'published')->latest('id')->value('id');
        if ($detailBatch !== null) {
            foreach (DB::table('import_rows')->where('import_batch_id', $detailBatch)->get(['encrypted_payload']) as $source) {
                $detail = $history->decode($source->encrypted_payload);
                if (($detail['no_order'] ?? null) !== $record->reference) {
                    continue;
                }
                $lines[] = [
                    'product_id' => DB::table('products')->where('name', $detail['produk'])->value('id'),
                    'description' => $detail['produk'], 'unit' => 'pcs', 'units' => $detail['qty'],
                    'unit_price' => $detail['harga_satuan'], 'discount' => 0,
                ];
            }
        }
        $record->has_source_lines = $lines !== [];

        return view('erp.purchase-form', [
            'order' => null, 'legacy' => $record, 'lines' => $lines ?: [[]],
            'vendors' => DB::table('vendors')->where('active', true)->orderBy('name')->pluck('name', 'id'),
            'warehouses' => DB::table('warehouses')->orderBy('name')->pluck('name', 'id'),
            'products' => $this->withStock(DB::table('products')->where('active', true)->whereIn('type', ['raw', 'consumable'])->orderBy('sku')),
            'conversions' => DB::table('product_unit_conversions')->orderBy('unit')->get(['product_id', 'unit']),
        ]);
    }

    public function storeFromImport(Request $request, int $id, OdooManualImports $manual): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $request->validate(['reviewed_history' => ['accepted']]);
        $data = $this->validatedOrder($request);
        $orderId = $manual->activatePurchase($id, $data, $request->user()->id);

        return redirect()->route('purchase-orders.show', $orderId)->with('status', 'PO lama diaktifkan setelah item dan total cocok.');
    }

    /**
     * Editing happens on the detail page itself; the old edit address leads there.
     */
    public function edit(int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        abort_unless(DB::table('purchase_orders')->where('id', $id)->exists(), 404);

        return redirect()->route('purchase-orders.show', $id);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $this->validatedOrder($request);
        $data['buyer_id'] ??= $request->user()->id;
        $id = $this->purchasing->createSpending($data, $request->user()->id);

        return redirect()->route('purchase-orders.show', $id)
            ->with('status', 'Biaya '.DB::table('purchase_orders')->where('id', $id)->value('number').' dicatat dengan tahap Dipesan.');
    }

    public function ship(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate(['shipped_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()]]);
        $this->purchasing->markShipped($id, $data['shipped_on'] ?? Documents::today(), $request->user()->id);

        return back()->with('status', 'Biaya operasional ditandai Dikirim.');
    }

    public function complete(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate(['received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()]]);
        try {
            $bill = $this->purchasing->complete($id, $data['received_on'], $request->user()->id);
        } catch (Throwable $error) {
            return back()->withErrors(['complete' => 'Biaya operasional belum bisa diselesaikan: '.BillingController::reason($error)]);
        }
        $number = $bill === null ? null : DB::table('supplier_bills')->where('id', $bill)->value('number');

        $waiting = app(Stock::class)->incomingLocation() !== null;

        return back()->with('status', ($waiting ? 'Barang dicatat datang. Stok bertambah setelah dikonfirmasi di Produk & stok.' : 'Barang diterima dan stok bertambah.')
            .($number ? ' Tagihan '.$number.' dibuat di halaman Tagihan.' : ''));
    }

    public function repeat(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $source = DB::table('purchase_orders')->find($id);
        abort_unless($source, 404);
        if (! DB::table('purchase_order_items')->where('purchase_order_id', $id)->exists()) {
            return redirect()->route('purchase-orders.create', ['repeat' => $id])
                ->with('status', 'Biaya '.$source->number.' tidak punya rincian barang. Vendor dan pembeli sudah diisi; tambahkan barangnya lalu simpan.');
        }
        $created = $this->purchasing->repeatSpending($id, $request->user()->id);

        return redirect()->route('purchase-orders.show', $created)
            ->with('status', 'Repeat order '.DB::table('purchase_orders')->where('id', $created)->value('number').' dibuat dengan tahap Dipesan.');
    }

    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'action' => ['required', Rule::in(['repeat'])],
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'distinct', Rule::exists('purchase_orders', 'id')],
        ], ['ids.required' => 'Centang minimal satu biaya operasional.']);
        $withoutItems = array_values(array_filter($data['ids'], fn (int $id): bool => ! DB::table('purchase_order_items')->where('purchase_order_id', $id)->exists()));
        if (count($data['ids']) === 1 && $withoutItems !== []) {
            return $this->repeat($request, $data['ids'][0]);
        }
        $numbers = [];
        foreach (array_diff($data['ids'], $withoutItems) as $id) {
            $created = $this->purchasing->repeatSpending($id, $request->user()->id);
            $numbers[] = DB::table('purchase_orders')->where('id', $created)->value('number');
        }
        $redirect = redirect()->route('purchase-orders.index');
        if ($withoutItems !== []) {
            $redirect->withErrors(['repeat' => 'Tidak di-repeat karena belum ada rincian barang: '
                .DB::table('purchase_orders')->whereIn('id', $withoutItems)->orderBy('number')->pluck('number')->implode(', ')
                .'. Isi rincian barangnya di halaman detail dulu, lalu repeat lagi.']);
        }

        return $redirect->with('status', $numbers === [] ? null : count($numbers).' repeat order dibuat: '.implode(', ', $numbers).'.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $order = DB::table('purchase_orders')->find($id);
        abort_unless($order, 404);
        if (! Purchasing::editable($order)) {
            $data = $request->validate([
                'buyer_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
                'notes' => ['nullable', 'string', 'max:4000'],
            ]);
            $this->purchasing->updateSpendingDetails($id, $data, $request->user()->id);

            return redirect()->route('purchase-orders.show', $id)->with('status', 'Biaya '.$order->number.' diperbarui.');
        }
        $data = $this->validatedOrder($request, $id, (bool) $order->is_history);
        $this->purchasing->updateSpending($id, $data, $request->user()->id);

        return redirect()->route('purchase-orders.show', $id)->with('status', 'Biaya '.$order->number.' diperbarui.');
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        if (DB::table('supplier_bills')->where(['purchase_order_id' => $id, 'status' => 'posted'])->exists()) {
            Gate::authorize('finance.post');
        }
        try {
            $number = $this->purchasing->deleteSpending($id, $request->user()->id);
        } catch (QueryException) {
            return back()->withErrors(['delete' => 'Biaya ini sudah memiliki dokumen terkait dan tidak bisa dihapus.']);
        } catch (HttpException $error) {
            return back()->withErrors(['delete' => $error->getMessage()]);
        }

        return redirect()->route('purchase-orders.index')->with('status', 'Biaya '.$number.' dihapus.');
    }

    /**
     * Products for a purchase form, each with the stock still free to use, so the buyer sees what is running low.
     *
     * @return Collection<int, object{id: int, sku: string, name: string, available: int}>
     */
    private function withStock(Builder $products): Collection
    {
        return $products->leftJoinSub(app(Stock::class)->rawBalances(false), 'stock', 'stock.product_id', '=', 'products.id')
            ->get(['products.id', 'products.sku', 'products.name', DB::raw('COALESCE(stock.available, 0) as available')]);
    }

    private function validatedOrder(Request $request, ?int $orderId = null, bool $history = false): array
    {
        $existingProductIds = $orderId === null ? [] : DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->pluck('product_id')->all();
        $productRule = Rule::exists('products', 'id')->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $existingProductIds));
        $currentVendor = $orderId === null ? null : DB::table('purchase_orders')->where('id', $orderId)->value('vendor_id');

        return $request->validate([
            'vendor_id' => ['required', Rule::exists('vendors', 'id')->where(fn ($query) => $query->where('active', true)->orWhere('id', $currentVendor))],
            'total' => [$history ? 'required_without:items' : 'prohibited', 'nullable', 'integer', 'between:0,1000000000000000'],
            'warehouse_id' => ['required', 'exists:warehouses,id'],
            'buyer_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'items' => [$history ? 'nullable' : 'required', 'array', $history ? 'min:0' : 'min:1', 'max:100'],
            'items.*' => ['array:product_id,description,unit,units,unit_price,discount'],
            'items.*.product_id' => ['required', $productRule],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.unit' => ['nullable', 'string', 'max:24'],
            'items.*.units' => ['required', 'integer', 'between:1,1000000'],
            'items.*.unit_price' => ['required', 'integer', 'between:0,1000000000'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
        ]);
    }

    public function show(int $id): View
    {
        Gate::authorize('purchasing.manage');
        if (DB::table('purchase_orders')->where(['id' => $id, 'is_history' => true])->whereNull('buyer_id')->whereNull('buyer_name')->exists()) {
            app(OdooManualImports::class)->fillLegacyBuyers();
        }
        $order = DB::table('purchase_orders')->find($id);
        abort_unless($order, 404);

        $receipts = DB::table('goods_receipts')->where('purchase_order_id', $id)->latest('id')->get();
        $editable = Purchasing::editable($order);
        $receiptItems = DB::table('goods_receipt_items as receipt')->join('purchase_order_items as item', 'item.id', '=', 'receipt.purchase_order_item_id')
            ->whereIn('receipt.goods_receipt_id', $receipts->pluck('id'))->get(['receipt.*', 'item.sku', 'item.name'])->groupBy('goods_receipt_id');

        return view('erp.purchase-detail', [
            'waitingConfirmation' => (int) DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
                ->where('location.code', 'incoming')->whereIn('balance.lot_key', $receipts->pluck('id'))->sum('balance.on_hand'),
            'order' => $order, 'vendor' => DB::table('vendors')->find($order->vendor_id),
            'history' => app(Audit::class)->history([
                'purchase_orders' => [$id],
                'goods_receipts' => DB::table('goods_receipts')->where('purchase_order_id', $id)->pluck('id'),
                'supplier_bills' => DB::table('supplier_bills')->where('purchase_order_id', $id)->pluck('id'),
            ]),
            'buyer' => ($order->buyer_id ? DB::table('users')->where('id', $order->buyer_id)->value('name') : null) ?? $order->buyer_name,
            'editable' => $editable,
            'lines' => $editable ? $this->lines($id) : [],
            'vendors' => DB::table('vendors')->where('active', true)->orWhere('id', $order->vendor_id)->orderBy('name')->pluck('name', 'id'),
            'buyers' => DB::table('users')->where('active', true)->orWhere('id', $order->buyer_id)->orderBy('name')->pluck('name', 'id'),
            'warehouses' => DB::table('warehouses')->orderBy('name')->pluck('name', 'id'),
            'products' => $editable ? $this->withStock(DB::table('products')->whereIn('type', ['raw', 'consumable'])
                ->where(fn ($query) => $query->where('products.active', true)->orWhereIn('products.id', DB::table('purchase_order_items')->where('purchase_order_id', $id)->select('product_id')))
                ->orderBy('name')) : collect(),
            'cashAccounts' => Gate::allows('finance.post') ? DB::table('accounts')->where(['is_cash' => true, 'active' => true])->orderBy('name')->pluck('name', 'id') : collect(),
            'conversions' => $editable ? DB::table('product_unit_conversions')->orderBy('unit')->get(['product_id', 'unit']) : collect(),
            'stage' => Purchasing::stage($order->status),
            'items' => DB::table('purchase_order_items')->where('purchase_order_id', $id)->orderBy('id')
                ->get(['id', 'name', 'sku', 'quantity', 'received', 'billed', 'units', 'unit', 'unit_price', 'discount', 'total']),
            'receipts' => $receipts->where('status', 'posted'), 'receiptItems' => $receiptItems,
            'returnKeys' => $receipts->mapWithKeys(fn ($receipt): array => [$receipt->id => (string) Str::uuid()]),
            'vendorCredits' => Gate::check(['finance.post', 'finance.view_cost']) ? $this->vendorCredits($order->vendor_id) : collect(),
            'vendorOpenBills' => Gate::check(['finance.post', 'finance.view_cost']) ? DB::table('supplier_bills')
                ->where(['vendor_id' => $order->vendor_id, 'status' => 'posted'])->whereRaw('total > paid_amount + credited_amount')->orderBy('due_date')->pluck('number', 'id') : collect(),
            'bills' => DB::table('supplier_bills')->where('purchase_order_id', $id)->latest('id')
                ->get(['id', 'number', 'status', 'issue_date', 'total', 'paid_amount', 'credited_amount']),
        ]);
    }

    public function order(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $this->purchasing->order($id, $request->user()->id);

        return back()->with('status', 'PO dikonfirmasi.');
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        if (DB::table('supplier_bills')->where(['purchase_order_id' => $id, 'status' => 'posted'])->exists()) {
            Gate::authorize('finance.post');
        }
        try {
            $this->purchasing->cancel($id, $data['reason'], $request->user()->id);
        } catch (HttpException $error) {
            return back()->withErrors(['cancel' => $error->getMessage()]);
        }

        return redirect()->route('purchase-orders.show', $id)->with('status', 'Biaya dibatalkan. Stok dan pembukuannya sudah dibalik; dokumennya tetap tersimpan.');
    }

    public function receive(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'], 'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:purchase_order_item_id,good,damaged'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'items.*.good' => ['required', 'integer', 'between:0,10000000000'],
            'items.*.damaged' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $data['items'] = array_filter($data['items'], fn (array $row): bool => $row['good'] + $row['damaged'] > 0);
        abort_if($data['items'] === [], 422, 'Masukkan jumlah yang datang.');
        $this->purchasing->createReceipt($id, $data, $request->user()->id);

        return back()->with('status', 'Draft penerimaan dibuat.');
    }

    public function destroyReceipt(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $this->purchasing->deleteDraftReceipt($id, $request->user()->id);

        return back()->with('status', 'Draft penerimaan dihapus.');
    }

    public function updateReceipt(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:purchase_order_item_id,good,damaged'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'items.*.good' => ['required', 'integer', 'between:0,10000000000'],
            'items.*.damaged' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $this->purchasing->updateDraftReceipt($id, $data, $request->user()->id);

        return redirect()->route('purchase-orders.index')->with('status', 'Draft penerimaan diperbarui.');
    }

    public function postReceipt(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        $this->purchasing->postReceipt($id, $request->user()->id);

        return back()->with('status', 'Penerimaan diposting.');
    }

    public function returnReceipt(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('inventory.approve_count');
        $data = $request->validate([
            'goods_receipt_item_id' => ['required', 'exists:goods_receipt_items,id'],
            'quantity' => ['required', 'integer', 'between:1,10000000000'],
            'request_key' => ['required', 'uuid'], 'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $this->purchasing->returnReceipt($id, $data, $request->user()->id);

        return back()->with('status', 'Retur vendor diposting.');
    }

    public function bill(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'vendor_reference' => ['required', 'string', 'max:128'], 'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:purchase_order_item_id,quantity'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $data['items'] = array_filter($data['items'], fn (array $row): bool => $row['quantity'] > 0);
        abort_if($data['items'] === [], 422, 'Masukkan jumlah yang ditagih.');
        $this->purchasing->createBill($id, $data, $request->user()->id);

        return back()->with('status', 'Draft tagihan vendor dibuat.');
    }

    public function destroyBill(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $this->purchasing->deleteDraftBill($id, $request->user()->id);

        return back()->with('status', 'Draft tagihan vendor dihapus.');
    }

    public function updateBill(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'vendor_reference' => ['required', 'string', 'max:128'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:purchase_order_item_id,quantity'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'between:0,10000000000'],
        ]);
        $this->purchasing->updateDraftBill($id, $data, $request->user()->id);

        return redirect()->route('purchase-orders.index')->with('status', 'Draft tagihan vendor diperbarui.');
    }

    public function postBill(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $this->purchasing->postBill($id, $request->user()->id);

        return back()->with('status', 'Tagihan vendor diposting.');
    }

    public function inventory(Request $request, OdooStockOpening $opening, Stock $stock): View|RedirectResponse
    {
        abort_unless(Gate::any(['inventory.view', 'inventory.view_assigned']), 403);
        if (Gate::allows('catalog.view') && Gate::allows('inventory.view')) {
            // Products and their stock live on one page.
            return redirect()->route('master.index', array_filter(['module' => 'products', 'q' => $request->query('q')]));
        }
        $search = $request->validate(['q' => ['nullable', 'string', 'max:120']])['q'] ?? null;
        $canManage = Gate::allows('inventory.manage');
        $canCost = $canManage && Gate::allows('finance.view_cost');
        $rows = DB::table('products as product')->leftJoinSub($stock->rawBalances($canCost), 'stock', 'stock.product_id', '=', 'product.id')
            ->whereIn('product.type', ['raw', 'consumable'])->orderBy('sku')
            ->select('product.sku', 'product.name')
            ->selectRaw('COALESCE(stock.available, 0) as available')
            ->when(filled($search), fn ($query) => $query->where(fn ($match) => $match
                ->where('product.name', 'like', '%'.$search.'%')->orWhere('product.sku', 'like', '%'.$search.'%')));
        if ($canManage) {
            $incoming = DB::table('purchase_order_items as item')->join('purchase_orders as po', 'po.id', '=', 'item.purchase_order_id')
                ->whereIn('po.status', ['ordered', 'partial_received'])->groupBy('item.product_id')
                ->selectRaw('item.product_id, SUM(item.quantity - item.received) as incoming');
            $rows->leftJoinSub($incoming, 'purchase', 'purchase.product_id', '=', 'product.id')
                ->addSelect('product.minimum_stock', 'stock.on_hand', 'stock.reserved', 'purchase.incoming');
        } else {
            $rows->where('product.active', true);
        }
        if ($canCost) {
            $rows->addSelect('stock.stock_value');
        }
        if (Gate::allows('inventory.view_assigned')) {
            $assigned = DB::table('work_orders as work')->whereNotIn('work.status', ['cancelled', 'done'])
                ->whereExists(fn ($running) => $running->from('sales_order_items as line')->join('sales_orders as running', 'running.id', '=', 'line.sales_order_id')
                    ->whereColumn('line.id', 'work.sales_order_item_id')->where('running.status', '!=', 'cancelled'));
            $primary = (clone $assigned)->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')->select('item.product_id');
            $materials = $assigned->join('work_materials as material', 'material.work_order_id', '=', 'work.id')->select('material.product_id');
            $rows->whereIn('product.id', $primary->union($materials));
        }

        $importCandidates = $canManage ? $opening->candidates()->where('status', '!=', 'active') : collect();
        $canActivateOpening = Gate::check(['inventory.approve_count', 'finance.post', 'finance.view_cost']);

        return view('erp.stock', [
            'rows' => $rows->paginate(25)->withQueryString(), 'canCost' => $canCost, 'canManage' => $canManage,
            'importCandidates' => $importCandidates,
            'canCorrectOpening' => Gate::allows('catalog.manage'),
            'canActivateOpening' => $canActivateOpening,
            'reservationItems' => $canActivateOpening
                ? $opening->availableOrderItems($importCandidates->where('status', 'reserved')->pluck('product_id')->all())
                : collect(),
        ]);
    }

    public function activateOpening(Request $request, OdooStockOpening $opening): RedirectResponse
    {
        abort_unless(Gate::check(['inventory.approve_count', 'finance.post', 'finance.view_cost']), 403);
        $data = $request->validate([
            'opening_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'product_id' => ['sometimes', 'required', 'integer', 'exists:products,id'],
            'reservations' => ['sometimes', 'required', 'array'],
            'reservations.*' => ['nullable', 'integer', 'between:0,10000000000'],
        ]);
        $reservations = array_filter(array_map('intval', $data['reservations'] ?? []));
        if (isset($data['reservations']) && ($reservations === [] || array_filter(array_keys($reservations), fn ($id): bool => ! is_int($id) || $id < 1))) {
            throw ValidationException::withMessages(['reservations' => 'Isi jumlah reservasi pada item order yang sesuai.']);
        }
        $count = $opening->activateReady($data['opening_on'], $request->user()->id, $data['product_id'] ?? null, $reservations);

        return back()->with('status', $count.' produk diaktifkan sebagai stok awal.');
    }

    public function applyVendorCredit(Request $request, int $id, Accounting $accounting): RedirectResponse
    {
        abort_unless(Gate::check(['finance.post', 'finance.view_cost']), 403);
        $data = $request->validate([
            'supplier_bill_id' => ['required', 'exists:supplier_bills,id'], 'amount' => ['required', 'integer', 'between:1,1000000000000'],
            'allocated_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'request_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:2000'],
        ]);
        $accounting->applyVendorCredit($id, $data, $request->user()->id);

        return back()->with('status', 'Kredit vendor dialokasikan ke tagihan.');
    }

    private function vendorCredits(int $vendor): Collection
    {
        $applied = DB::table('supplier_credit_allocations')->groupBy('purchase_return_id')->selectRaw('purchase_return_id, SUM(amount) as applied');

        return DB::table('purchase_returns as document')->join('journal_entries as entry', function ($join): void {
            $join->on('entry.source_id', '=', 'document.id')->where(['entry.source_type' => 'purchase_returns', 'entry.event' => 'return']);
        })->join('journal_lines as line', 'line.journal_entry_id', '=', 'entry.id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')->leftJoinSub($applied, 'allocations', 'allocations.purchase_return_id', '=', 'document.id')
            ->where(['line.vendor_id' => $vendor, 'account.code' => 'vendor_credit'])->whereRaw('line.debit > COALESCE(allocations.applied, 0)')
            ->latest('document.id')->limit(25)->get(['document.id', 'document.number', DB::raw('line.debit - COALESCE(allocations.applied, 0) as remaining')])
            ->each(fn ($credit) => $credit->key = (string) Str::uuid());
    }

    public function movements(Request $request): View
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'sku' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $canCost = Gate::allows('finance.view_cost');
        $query = DB::table('stock_movements as movement')
            ->join('stock_balances as stock', 'stock.id', '=', 'movement.stock_balance_id')
            ->join('products as product', 'product.id', '=', 'stock.product_id')
            ->join('locations as location', 'location.id', '=', 'stock.location_id')
            ->join('users as actor', 'actor.id', '=', 'movement.actor_id')
            ->latest('movement.id')
            ->select('movement.source_type', 'movement.source_id', 'movement.event', 'movement.effective_on',
                'movement.quantity', 'product.sku', 'product.name', 'location.code as location', 'actor.name as actor');
        if ($canCost) {
            $query->addSelect('movement.value');
        }
        if (filled($data['sku'] ?? null)) {
            $query->whereLike('product.sku', '%'.$data['sku'].'%');
        }
        if (filled($data['q'] ?? null)) {
            $query->where(fn ($match) => $match->whereLike('product.sku', '%'.$data['q'].'%')->orWhereLike('product.name', '%'.$data['q'].'%'));
        }
        if (filled($data['from'] ?? null)) {
            $query->where('movement.effective_on', '>=', $data['from']);
        }
        if (filled($data['to'] ?? null)) {
            $query->where('movement.effective_on', '<=', $data['to']);
        }

        return view('erp.stock-movements', ['movements' => $query->paginate(40)->withQueryString(), 'canCost' => $canCost]);
    }
}
