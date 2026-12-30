<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Crm;
use App\Domain\Erp\DashboardFigures;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooOrders;
use App\Domain\Erp\OdooStockOpening;
use App\Domain\Erp\ProductCatalog;
use App\Domain\Erp\Sales;
use App\Domain\Erp\SalesDocumentList;
use App\Domain\Erp\Stock;
use App\Domain\Erp\WorkStage;
use App\Http\Controllers\Concerns\ExportsList;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class WorkspaceController extends Controller
{
    use ExportsList;

    private const MODULES = [
        'customers' => ['Customer', 'customers.manage', 'customers.manage'],
        'vendors' => ['Vendor', 'purchasing.manage', 'purchasing.manage'],
        'products' => ['Produk', 'catalog.view', 'catalog.manage'],
        'leads' => ['Prospek', 'crm.manage', 'crm.manage'],
    ];

    public const LEAD_STATES = ['contact', 'interested', 'quotation', 'negotiation', 'won', 'lost'];

    public function __construct(private Documents $documents, private Audit $audit) {}

    public function dashboard(Request $request, SalesDocumentList $list, DashboardFigures $figures): View
    {
        $sales = Gate::allows('sales.manage');
        $crm = Gate::allows('crm.manage');
        $today = Documents::today();
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
            'customer' => ['nullable', 'integer'], 'sku' => ['nullable', 'string', 'max:60'],
            'pic' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(['draft', 'confirmed', 'pengerjaan', 'siap_kirim', 'pengantaran', 'selesai', 'cancelled'])],
        ]);
        $listFilters = $filters;
        if (! $request->query->has('bulan') && blank($filters['from'] ?? null) && blank($filters['to'] ?? null)) {
            // The dashboard opens on the current month.
            $filters['from'] = CarbonImmutable::parse($today)->startOfMonth()->toDateString();
            $filters['to'] = CarbonImmutable::parse($today)->endOfMonth()->toDateString();
        }
        $orders = $sales ? DB::table('sales_orders') : null;
        $groups = [];
        $topCustomers = collect();
        $salesTrend = [];
        $topProducts = collect();
        if ($orders) {
            foreach (['customer' => 'customer_id', 'pic' => 'pic_id', 'status' => 'status'] as $filter => $column) {
                if (filled($filters[$filter] ?? null)) {
                    $orders->where('sales_orders.'.$column, $filters[$filter]);
                }
            }
            if (filled($filters['sku'] ?? null)) {
                $orders->whereExists(fn ($query) => $query->from('sales_order_items as item')->selectRaw('1')
                    ->whereColumn('item.sales_order_id', 'sales_orders.id')->whereLike('item.sku', '%'.$filters['sku'].'%'));
            }

            $trendOrders = (clone $orders)->whereNotIn('status', ['draft', 'cancelled']);
            $periodFrom = $filters['from'] ?? '1900-01-01';
            $periodTo = $filters['to'] ?? '2999-12-31';
            $groups = $figures->groups(clone $orders, $periodFrom, $periodTo);
            $topCustomers = $figures->topCustomers(clone $orders, $periodFrom, $periodTo);
            if (filled($filters['from'] ?? null)) {
                $orders->where('sales_orders.order_date', '>=', $filters['from']);
            }
            if (filled($filters['to'] ?? null)) {
                $orders->where('sales_orders.order_date', '<=', $filters['to']);
            }
            $confirmed = (clone $orders)->whereNotIn('status', ['draft', 'cancelled']);

            $trendEnd = CarbonImmutable::parse(min($filters['to'] ?? $today, $today));
            $trendStart = $trendEnd->startOfMonth();
            $dailyValues = $trendOrders->whereBetween('order_date', [$trendStart->toDateString(), $trendEnd->toDateString()])
                ->groupBy('order_date')->selectRaw('order_date, SUM(total) as value, COUNT(*) as orders')->get()->keyBy('order_date');
            for ($day = $trendStart; $day->lte($trendEnd); $day = $day->addDay()) {
                $point = $dailyValues->get($day->toDateString());
                $salesTrend[] = ['date' => $day->toDateString(), 'value' => (int) ($point->value ?? 0), 'orders' => (int) ($point->orders ?? 0)];
            }

            $topProducts = DB::table('sales_order_items as item')
                ->whereIn('item.sales_order_id', (clone $confirmed)->select('sales_orders.id'))
                ->where('item.sku', '!=', OdooOrders::PLACEHOLDER_SKU)
                ->groupBy('item.product_id', 'item.sku', 'item.name')
                ->selectRaw('item.product_id, item.sku, item.name, SUM(item.quantity) as quantity, COUNT(DISTINCT item.sales_order_id) as orders, SUM(item.total) as value')
                ->orderByDesc('value')->limit(5)->get();
        }

        return view('erp.dashboard', [
            'groups' => $groups, 'topCustomers' => $topCustomers, 'filters' => $filters, 'chosenFilters' => $listFilters, 'salesTrend' => $salesTrend, 'topProducts' => $topProducts,
            'customerOptions' => $sales ? DB::table('customers')->orderBy('name')->pluck('name', 'id') : collect(),
            'picOptions' => $sales ? DB::table('users')->whereNotNull('role')->orderBy('name')->pluck('name', 'id') : collect(),
            'orders' => $sales ? $list->query(false, $listFilters)->limit(8)->get()->map($list->display(...)) : collect(),
            'today' => $today, 'canSales' => $sales, 'canCrm' => $crm,
            'repeatReminders' => $crm ? app(Crm::class)->dueReminders(6) : collect(),
            'followUps' => $crm ? app(Crm::class)->dueFollowUps(limit: 6) : collect(),
            'myWork' => ! $sales && Gate::allows('production.assigned') ? $this->productionWork($today) : null,
        ]);
    }

    /**
     * The production account's own queue for the dashboard: counts per step and the open work orders, nearest target first.
     *
     * @return array{cards: list<array<string, mixed>>, open: Collection<int, object>}
     */
    private function productionWork(string $today): array
    {
        $work = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')
            ->join('customers as customer', 'customer.id', '=', 'orders.customer_id')
            ->whereNotIn('work.status', ['cancelled', 'done'])->where('orders.status', '!=', 'cancelled')
            ->select('work.*')->addSelect('item.name as product_name', 'orders.number as order_number', 'customer.name as customer_name')
            ->get()->map(function (object $row): object {
                $row->step = WorkStage::of($row);
                $row->badge = WorkStage::status($row);

                return $row;
            });
        $open = $work->where('step', '!=', 'pengantaran');
        $monthStart = CarbonImmutable::parse($today)->startOfMonth()->toDateString();
        // Counted by the Selesai tap in Kota Contoh time, shipped work included: the queue above only holds open work.
        $since = CarbonImmutable::parse($monthStart, 'Asia/Pontianak')->utc()->format('Y-m-d H:i:s');
        $delivered = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')
            ->where('work.stage', 'pengantaran')->where('work.status', '!=', 'cancelled')->where('orders.status', '!=', 'cancelled')
            ->whereExists(fn ($tap) => $tap->from('audit_logs')->whereColumn('audit_logs.entity_id', 'work.id')
                ->where(['audit_logs.entity_type' => 'work_orders', 'audit_logs.action' => 'work.stage'])->where('audit_logs.created_at', '>=', $since))
            ->count();
        $late = $open->filter(fn (object $row): bool => filled($row->target_on) && $row->target_on < $today)->count();
        $url = route('work-orders.index');

        return [
            'cards' => [
                ['label' => 'Belum dikerjakan', 'value' => $open->where('step', 'dibuat')->count(), 'icon' => 'clipboard', 'note' => 'Termasuk yang menunggu desain', 'alert' => false, 'url' => $url],
                ['label' => 'Sedang dikerjakan', 'value' => $open->where('step', 'produksi')->count(), 'icon' => 'factory', 'note' => 'Tekan Selesai setelah barangnya jadi', 'alert' => false, 'url' => $url],
                ['label' => 'Lewat target', 'value' => $late, 'icon' => 'alert', 'note' => $late ? 'Kerjakan lebih dulu' : 'Semua masih sesuai jadwal', 'alert' => $late > 0, 'url' => $url],
                ['label' => 'Selesai bulan ini', 'value' => $delivered, 'icon' => 'check', 'note' => 'Sejak '.CarbonImmutable::parse($monthStart)->locale('id')->translatedFormat('j F'), 'alert' => false, 'url' => null],
            ],
            'open' => $open->sortBy(fn (object $row): string => ($row->target_on ?: '9999-12-31').'#'.str_pad((string) $row->id, 10, '0', STR_PAD_LEFT))->take(10)->values(),
        ];
    }

    public function index(Request $request, OdooHistory $imports, string $module): View|RedirectResponse|BinaryFileResponse
    {
        [$title, $view, $manage] = self::MODULES[$module];
        Gate::authorize($view);
        if ($module === 'leads') {
            // Prospects are worked from the pipeline.
            session()->reflash();

            return redirect()->route('crm.pipeline', array_filter(['q' => $request->query('q')]));
        }
        $rules = ['q' => ['nullable', 'string', 'max:120']];
        if ($module === 'products') {
            $rules['product_status'] = ['nullable', Rule::in(['active', 'inactive'])];
            $rules['stok'] = ['nullable', Rule::in(['minimum'])];
        }
        $filters = $request->validate($rules);
        $query = DB::table($module);
        if ($module === 'products') {
            // One list for products and their stock: every product shows its stock, even before anything moved.
            $catalog = $query->leftJoinSub(app(Stock::class)->rawBalances(false), 'stock', 'stock.product_id', '=', 'products.id')
                ->where('sku', '!=', OdooOrders::PLACEHOLDER_SKU)
                ->select('products.id', 'products.name', 'products.sku', 'products.sale_price', 'products.minimum_stock')
                ->selectRaw("CASE WHEN products.active THEN 'active' ELSE 'inactive' END as catalog_status, 0 as imported")
                ->leftJoinSub(app(Stock::class)->onOrder(), 'vendor_order', 'vendor_order.product_id', '=', 'products.id')
                ->selectRaw('COALESCE(stock.on_hand, 0) as on_hand, COALESCE(stock.available, 0) as available, COALESCE(stock.reserved, 0) as reserved')
                ->selectRaw('COALESCE(vendor_order.on_order, 0) as on_order, COALESCE(vendor_order.waiting, 0) as waiting');
            $query = DB::query()->fromSub($catalog, 'catalog')->orderBy('name');
            if (filled($filters['product_status'] ?? null)) {
                $query->where('catalog_status', $filters['product_status']);
            }
            if (($filters['stok'] ?? null) === 'minimum') {
                $query->where('catalog_status', 'active')->where('minimum_stock', '>', 0)->whereColumn('available', '<', 'minimum_stock');
            }
        }
        if (filled($filters['q'] ?? null)) {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($query) use ($module, $term): void {
                $query->whereLike('name', $term);
                if ($module === 'products') {
                    $query->orWhereLike('sku', $term);
                } else {
                    $query->orWhereLike('phone', $term)->orWhereLike('email', $term);
                }
            });
        }

        if ($this->wantsExport($request)) {
            $all = ($module === 'products' ? $query : $query->orderBy('name'))->orderBy('id');
            if ($module === 'products') {
                return $this->exportList($request, 'produk', ['Nama', 'SKU', 'Harga jual (Rp)', 'Stok keseluruhan', 'Dipesan ke vendor', 'Bisa dipakai', 'Minimum', 'Status'],
                    $all->lazy(500)->map(fn ($row): array => [$row->name, $row->sku, $row->sale_price === null ? null : (int) $row->sale_price,
                        (float) $row->on_hand, (float) $row->on_order, (float) $row->available, (float) $row->minimum_stock, $row->catalog_status === 'active' ? 'Aktif' : 'Nonaktif']));
            }

            return $this->exportList($request, $module === 'customers' ? 'customer' : 'vendor', ['Nama', 'Kontak', 'Telepon', 'Email', 'Alamat', 'Status'],
                $all->lazy(500)->map(fn ($row): array => [$row->name, $row->contact, $row->phone, $row->email, $row->address, $row->active ? 'Aktif' : 'Nonaktif']));
        }

        return view('erp.master-index', [
            'module' => $module, 'title' => $title, 'canManage' => Gate::allows($manage),
            'rows' => ($module === 'products' ? $query : $query->orderBy('name'))->orderBy('id')->paginate(25)->withQueryString(),
            'pendingReceipts' => $module === 'products' && Gate::allows('inventory.manage') ? app(Stock::class)->pendingReceipts() : collect(),
        ]);
    }

    public function importedProduct(Request $request, OdooHistory $imports, int $id): View|RedirectResponse
    {
        Gate::authorize('catalog.view');
        $listContext = $this->listContext($request, 'products');
        $record = $imports->records('product.product')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->where('imported.id', $id)->first(['imported.*', 'source.encrypted_payload']);
        abort_unless($record, 404);
        if ($record->product_id !== null) {
            return redirect()->route('master.edit', ['module' => 'products', 'id' => $record->product_id] + $listContext);
        }

        return view('erp.product-imported', [
            'record' => $record,
            'listContext' => $listContext,
            'listIndexParams' => $this->listIndexParams($listContext, 'products'),
            'snapshot' => $imports->stockSnapshot($record->encrypted_payload, Gate::allows('finance.view_cost')),
        ]);
    }

    public function archiveVariant(Request $request, OdooHistory $imports, int $id): RedirectResponse
    {
        Gate::authorize('catalog.manage');
        $request->validate(['archived' => ['required', 'boolean']]);
        $archived = $request->boolean('archived');

        DB::transaction(function () use ($request, $imports, $id, $archived): void {
            $variant = $imports->records('product.product')->where('imported.id', $id)->lockForUpdate()->first();
            abort_unless($variant, 404);
            abort_if($variant->product_id !== null, 409, 'Varian sudah menjadi produk. Kelola statusnya dari detail produk.');
            if (($variant->archived_at !== null) === $archived) {
                return;
            }

            DB::table('odoo_history_records')->where('id', $id)->update(['archived_at' => $archived ? now() : null]);
            $this->audit->record($request->user()->id, $archived ? 'import.product_archived' : 'import.product_restored', 'imported_records', $id, after: ['archived' => $archived]);
        }, 5);

        return redirect()->route('master.index', 'products')->with('status', $archived ? 'Varian diarsipkan.' : 'Varian dikembalikan ke katalog.');
    }

    public function form(Request $request, OdooHistory $imports, OdooStockOpening $opening, Stock $stock, string $module, ?int $id = null): View
    {
        [$title, $view, $manage] = self::MODULES[$module];
        Gate::authorize($id && $module === 'products' ? $view : $manage);
        $listContext = $this->listContext($request, $module);
        $row = $id ? DB::table($module)->find($id) : null;
        abort_if($id && ! $row, 404);
        abort_if($module === 'products' && $row?->sku === OdooOrders::PLACEHOLDER_SKU, 404);

        $variant = null;
        if ($module === 'products' && $id === null && $request->filled('variant')) {
            $data = $request->validate(['variant' => ['required', 'integer']]);
            $variant = $imports->records('product.product')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                ->whereNull('imported.product_id')->whereNull('imported.archived_at')
                ->where('imported.id', $data['variant'])->first(['imported.id', 'imported.reference', 'source.encrypted_payload']);
            abort_unless($variant, 404);
        }

        $canViewActiveStock = $module === 'products' && $row && in_array($row->type, ['raw', 'consumable'], true)
            && Gate::allows('inventory.view');
        $canReadCost = Gate::allows('finance.view_cost');
        $openingStatus = $canViewActiveStock ? $opening->candidates($row->id)->first()['status'] ?? null : null;
        $correctOpening = $module === 'products' && $row && $request->boolean('stock_import');
        $stockPayload = $variant?->encrypted_payload;
        if ($correctOpening) {
            Gate::authorize($manage);
            abort_unless($openingStatus && $openingStatus !== 'active', 404);
            $stockPayload = $imports->records('product.product')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                ->where('imported.product_id', $row->id)->value('source.encrypted_payload');
        }
        $canConfigureLids = $module === 'products' && Gate::allows($manage) && ! $correctOpening
            && Documents::supportsLidPackages();

        if ($module === 'products' && ! $correctOpening) {
            $canViewStock = Gate::allows('inventory.view');

            return view('erp.product-form', [
                'row' => $row, 'variant' => $variant, 'canManage' => Gate::allows($manage),
                'listContext' => $listContext, 'listIndexParams' => $this->listIndexParams($listContext, $module),
                'canViewStock' => $canViewStock,
                'openingIssue' => $openingStatus === 'blocked' && Gate::allows($manage) ? $opening->candidates($row->id)->first() : null,
                'stock' => $row && $canViewStock ? $stock->rawBalances(false)->where('balance.product_id', $row->id)->first() : null,
                'vendorOrder' => $row && $canViewStock ? DB::query()->fromSub($stock->onOrder(), 'incoming')->where('product_id', $row->id)->first() : null,
                'canConfigureLids' => $canConfigureLids,
                'lidProducts' => $canConfigureLids
                    ? DB::table('products')->where(fn ($query) => $query->where('active', true)->whereIn('type', ['raw', 'consumable'])
                        ->where(fn ($query) => $query->where('sku', 'like', 'LID-%')->orWhere('sku', 'LID')))
                        ->when($row->lid_product_id ?? null, fn ($query, $lid) => $query->orWhere('id', $lid))
                        ->orderBy('name')->get(['id', 'sku', 'name', 'active'])
                    : collect(),
                'conversions' => $id ? DB::table('product_unit_conversions')->where('product_id', $id)->orderBy('unit')->get() : collect(),
            ]);
        }

        return view('erp.master-form', [
            'module' => $module, 'title' => $title, 'row' => $row, 'variant' => $variant, 'canManage' => Gate::allows($manage),
            'listContext' => $listContext, 'listIndexParams' => $this->listIndexParams($listContext, $module),
            'suggestion' => $variant ? $imports->productSuggestion($variant->reference) : [],
            'stockValues' => $stockPayload ? $imports->stockValues($stockPayload, $canReadCost) : [],
            'stockFields' => OdooHistory::STOCK_FIELDS,
            'correctOpening' => $correctOpening,
            'canViewActiveStock' => $canViewActiveStock && ! $correctOpening,
            'activeStock' => $canViewActiveStock && ! $correctOpening ? $stock->rawBalances($canReadCost)->where('balance.product_id', $row->id)->first() : null,
            'openingStatus' => $openingStatus,
            'canConfigureLids' => $canConfigureLids,
            'lidProducts' => $canConfigureLids
                ? DB::table('products')->where(fn ($query) => $query->where('active', true)->whereIn('type', ['raw', 'consumable'])
                    ->where(fn ($query) => $query->where('sku', 'like', 'LID-%')->orWhere('sku', 'LID')))
                    ->when($row->lid_product_id ?? null, fn ($query, $lid) => $query->orWhere('id', $lid))
                    ->orderBy('sku')->get(['id', 'sku', 'name', 'active'])
                : collect(),
            'canActivateOpening' => Gate::check(['inventory.approve_count', 'finance.post', 'finance.view_cost']),
            'conversions' => $module === 'products' && $id ? DB::table('product_unit_conversions')->where('product_id', $id)->orderBy('unit')->get() : collect(),
            'leadPics' => $module === 'leads' ? DB::table('users')->whereIn('role', ['owner', 'admin', 'sales'])->where('active', true)->orderBy('name')->pluck('name', 'id') : collect(),
            'activities' => $module === 'leads' && $id ? DB::table('lead_activities')->where('lead_id', $id)->latest('id')->limit(25)->get() : collect(),
            'states' => self::LEAD_STATES,
        ]);
    }

    public function save(Request $request, OdooHistory $imports, string $module, ?int $id = null): RedirectResponse
    {
        Gate::authorize(self::MODULES[$module][2]);
        if ($module === 'products' && $id && $request->boolean('stock_import')) {
            return $this->saveImportedStock($request, $imports, $id);
        }
        $listContext = $this->listContext($request, $module);
        $rules = ['name' => ['required', 'string', 'max:255']];
        if ($module === 'products') {
            if ($request->filled('lid_product_id') && ! Documents::supportsLidPackages()) {
                throw ValidationException::withMessages(['lid_product_id' => 'Jalankan migrasi paket CUP dan LID sebelum menyimpan pasangan tutup.']);
            }
            $previousLid = $id && $request->filled('lid_product_id') ? DB::table('products')->where('id', $id)->value('lid_product_id') : null;
            $rules = ['name' => ['required', 'string', 'max:120']];
            $rules += [
                'cup_type' => ['required', 'string', 'max:120'], 'size' => ['required', 'string', 'max:40'],
                'sale_price' => ['required', 'integer', 'between:0,1000000000'], 'active' => ['sometimes', 'boolean'],
                'lid_product_id' => ['sometimes', 'nullable', 'integer', Rule::exists('products', 'id')
                    ->where(fn ($query) => $query->where(fn ($active) => $active->where('active', true)->whereIn('type', ['raw', 'consumable'])
                        ->where(fn ($sku) => $sku->where('sku', 'like', 'LID-%')->orWhere('sku', 'LID')))
                        ->when($previousLid !== null, fn ($query) => $query->orWhere('id', $previousLid)))],
            ];
        } else {
            $rules += ['contact' => ['nullable', 'string', 'max:255'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:40']];
        }
        if ($module === 'leads') {
            $rules += [
                'source' => ['nullable', 'string', 'max:255'], 'status' => ['required', Rule::in(self::LEAD_STATES)],
                'estimated_value' => ['required', 'integer', 'between:0,1000000000000'],
                'notes' => ['nullable', 'string', 'max:4000'], 'lost_reason' => ['nullable', 'string', 'max:2000'],
            ];
            if (Crm::supported()) {
                $rules += [
                    'pic_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('active', true)],
                    'lost_category' => ['required_if:status,lost', 'nullable', Rule::in(array_keys(Crm::LOST_REASONS))],
                ];
            } else {
                $rules['lost_reason'][] = 'required_if:status,lost';
            }
        } elseif ($module !== 'products') {
            $rules += ['active' => ['required', 'boolean']];
        }
        if (in_array($module, ['customers', 'vendors'], true)) {
            $rules += ['address' => ['nullable', 'string', 'max:2000'], 'reminder_opt_out' => ['sometimes', 'boolean']];
        }
        $variantId = null;
        if ($module === 'products' && $id === null) {
            $variantId = $request->validate(['variant' => ['nullable', 'integer']])['variant'] ?? null;
        }
        $data = $request->validate($rules, [], ['cup_type' => 'jenis cup/lid', 'size' => 'ukuran', 'sale_price' => 'harga jual']);
        $newStock = $module === 'products' && Gate::allows('inventory.manage') && $request->filled('on_hand')
            ? $this->stockFigures($request) : null;
        $odooStock = null;
        if ($module === 'products') {
            // The name always follows "nama jenis ukuran"; SKU, type, minimum and status are kept or filled in by the system.
            $existing = $id ? DB::table('products')->find($id) : null;
            abort_if($id && ! $existing, 404);
            $data['size'] = ProductCatalog::normalizeSize($data['size']);
            $data['cup_type'] = trim($data['cup_type']);
            $data['name'] = ProductCatalog::compose($data['name'], $data['cup_type'], $data['size']);
            if (mb_strlen($data['name']) > 255) {
                throw ValidationException::withMessages(['name' => 'Nama, jenis cup, dan ukuran terlalu panjang.']);
            }
            $data += [
                'sku' => $existing->sku ?? app(ProductCatalog::class)->skuFor($data['name']),
                'type' => $existing->type ?? 'raw',
                'minimum_stock' => $existing->minimum_stock ?? 0,
                'active' => $existing->active ?? true,
            ];
            if (filled($data['lid_product_id'] ?? null) && (! preg_match('/^CUP(?:[-_\s]|$)/i', $data['sku'])
                || ! in_array($data['type'], ['raw', 'consumable'], true) || (int) $data['lid_product_id'] === $id)) {
                throw ValidationException::withMessages(['lid_product_id' => 'Tutup paket hanya bisa dipasang pada produk cup.']);
            }
            if (array_key_exists('lid_product_id', $data) && $data['lid_product_id'] === null && ! Documents::supportsLidPackages()) {
                unset($data['lid_product_id']);
            }
            $data['sale_price'] ??= 0;
            $odooStock = $data['stock'] ?? null;
            unset($data['stock']);
        }
        $canEditCost = Gate::allows('finance.view_cost');
        if (array_key_exists('email', $data)) {
            $data['email'] = $data['email'] ? strtolower($data['email']) : null;
        }
        if (array_key_exists('phone', $data)) {
            $data['phone'] = preg_replace('/[^0-9+]/', '', $data['phone'] ?? '') ?: null;
        }
        if ($module === 'leads' && Crm::supported()) {
            if ($data['status'] !== Crm::LOST) {
                $data['lost_category'] = null;
            }
            $data['won_at'] = $data['status'] === 'won' ? ($id ? DB::table('leads')->where('id', $id)->value('won_at') : null) ?? now() : null;
        }
        $actor = $request->user()->id;
        $savedId = DB::transaction(function () use ($module, $id, $data, $actor, $variantId, $imports, $odooStock, $canEditCost): int {
            if ($id) {
                $record = $this->documents->lock($module, $id);
                abort_if($module === 'products' && $record->sku === OdooOrders::PLACEHOLDER_SKU, 404);
                if ($module === 'products' && $data['sku'] !== $record->sku) {
                    abort_if(DB::table('sales_order_items')->where('product_id', $id)->exists()
                        || DB::table('quotation_items')->where('product_id', $id)->exists(), 409, 'SKU yang digunakan dalam dokumen tidak dapat diganti.');
                }
                $this->documents->update($module, $id, $data);
                $this->audit->record($actor, 'master.update', $module, $id, array_intersect_key((array) $record, $data), $data);
                $linked = $module === 'products' && $odooStock !== null
                    ? $imports->records('product.product')->where('imported.product_id', $id)->value('imported.id') : null;
                if ($linked !== null) {
                    $imports->updateStock($linked, $odooStock, $canEditCost, $actor);
                }

                return $id;
            }
            if ($variantId !== null) {
                $variant = $imports->records('product.product')->where('imported.id', $variantId)->lockForUpdate()->first();
                abort_unless($variant, 404);
                abort_if($variant->archived_at !== null, 409, 'Pulihkan varian dari arsip sebelum melengkapi produk.');
                abort_if($variant->product_id !== null, 409, 'Data produk ini sudah dilengkapi.');
            }
            $recordId = $this->documents->create($module, $data + ($module === 'leads' ? ['owner_id' => $actor] : []));
            if ($variantId !== null) {
                DB::table('odoo_history_records')->where('id', $variantId)->update(['product_id' => $recordId]);
                $this->audit->record($actor, 'import.product_completed', 'imported_records', $variantId, after: ['product_id' => $recordId]);
                if ($odooStock !== null) {
                    $imports->updateStock($variantId, $odooStock, $canEditCost, $actor);
                }
            }
            $this->audit->record($actor, 'master.create', $module, $recordId, after: $data);

            return $recordId;
        }, 5);

        $status = $variantId !== null && ($listContext['list_status'] ?? null) === 'product_incomplete'
            ? 'Produk disimpan. Produk yang sudah lengkap tidak muncul lagi pada filter Perlu dilengkapi.'
            : self::MODULES[$module][0].' disimpan.';
        if ($newStock !== null) {
            try {
                $change = app(Stock::class)->setFigures($savedId, $newStock['on_hand'], $newStock['reserved'], 'Ubah stok dari halaman produk', $actor);
            } catch (HttpException $error) {
                return redirect()->route('master.edit', ['products', $savedId] + $listContext)->withInput()
                    ->withErrors(['on_hand' => 'Produk disimpan, tapi stok belum diubah: '.$error->getMessage()]);
            }
            $pcs = fn (int $value): string => number_format($value, 0, ',', '.').' pcs';
            if ($change['total'] !== 0 || $change['reserved'] !== 0) {
                $status .= ' Stok sekarang: keseluruhan '.$pcs($newStock['on_hand']).', bisa dipakai '.$pcs($newStock['on_hand'] - $newStock['reserved']).'.';
            }
        }

        if ($module === 'customers' && $id === null && $request->input('kembali') === 'order' && Gate::allows('sales.manage')) {
            return redirect()->route('sales-orders.create', ['customer_id' => $savedId])->with('status', 'Pelanggan disimpan. Lanjutkan isian order.');
        }

        return redirect()->route('master.index', ['module' => $module] + $this->listIndexParams($listContext, $module))
            ->with('status', $status);
    }

    /**
     * Correct the figures of an imported product's stock that the system could not use, then try to make it usable at once.
     * Only the stock figures change here: the product's name, price and other data stay as they are.
     */
    private function saveImportedStock(Request $request, OdooHistory $imports, int $id): RedirectResponse
    {
        $opening = app(OdooStockOpening::class);
        $status = $opening->candidates($id)->first()['status'] ?? null;
        abort_unless($status !== null && $status !== 'active', 404);
        $data = $request->validate([
            'stock' => ['required', 'array:'.implode(',', array_keys(OdooHistory::STOCK_FIELDS))],
            'stock.*' => ['nullable', 'numeric', 'between:-1000000000000,1000000000000'],
        ]);
        $linked = $imports->records('product.product')->where('imported.product_id', $id)->value('imported.id');
        abort_unless($linked !== null, 404);
        $actor = $request->user()->id;
        DB::transaction(fn () => $imports->updateStock($linked, $data['stock'], Gate::allows('finance.view_cost'), $actor), 5);

        $message = 'Data stok impor disimpan.';
        try {
            if ($opening->activateAutomatically($id, Documents::today(), $actor) > 0) {
                $message = 'Data stok impor disimpan dan stoknya sekarang bisa dipakai.';
            }
        } catch (Throwable $error) {
            $message .= ' Stok belum aktif: '.($error instanceof ValidationException ? collect($error->errors())->flatten()->first() : $error->getMessage());
        }

        return redirect()->route('master.edit', ['products', $id])->with('status', $message);
    }

    /**
     * Read the stock figures of the product form. Two of the three decide the third (total = usable + held).
     *
     * @return array{on_hand: int, reserved: int}
     */
    private function stockFigures(Request $request): array
    {
        // Both figures are typed in on their own. Stock that is counted but not usable (held for customer orders or set aside)
        // is the difference; usable can never be more than the total.
        $data = $request->validate([
            'on_hand' => ['required', 'integer', 'between:0,10000000000'],
            'available' => ['nullable', 'integer', 'between:0,10000000000'],
        ], [], ['on_hand' => 'stok keseluruhan', 'available' => 'stok bisa dipakai']);
        $onHand = (int) $data['on_hand'];
        if (isset($data['available'])) {
            $available = (int) $data['available'];
        } else {
            $current = DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
                ->where('location.code', 'raw')->where('balance.product_id', (int) $request->route('id'))
                ->selectRaw('COALESCE(SUM(balance.on_hand), 0) as on_hand, COALESCE(SUM(balance.reserved), 0) as reserved')->first();
            $available = min($onHand, (int) $current->on_hand - (int) $current->reserved);
        }
        if ($available > $onHand) {
            throw ValidationException::withMessages(['available' => 'Stok bisa dipakai tidak boleh lebih dari stok keseluruhan ('.number_format($onHand, 0, ',', '.').' pcs).']);
        }

        return ['on_hand' => $onHand, 'reserved' => $onHand - $available];
    }

    /**
     * Change a product's total stock straight from its page, like Odoo's "update quantity".
     */
    public function confirmReceipt(Request $request, Stock $stock, int $receipt): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        abort_unless(DB::table('goods_receipts')->where('id', $receipt)->exists(), 404);
        $pcs = $stock->confirmReceipt($receipt, $request->user()->id);

        return back()->with('status', $pcs === 0 ? 'Barang ini sudah dikonfirmasi sebelumnya.'
            : number_format($pcs, 0, ',', '.').' pcs masuk ke stok keseluruhan dan bisa dipakai.');
    }

    public function setStock(Request $request, Stock $stock, int $id): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        abort_unless(DB::table('products')->where('id', $id)->where('sku', '!=', OdooOrders::PLACEHOLDER_SKU)->exists(), 404);
        $data = $request->validate([
            'on_hand' => ['required', 'integer', 'between:0,10000000000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['on_hand.required' => 'Isi stok keseluruhan yang baru.']);
        try {
            $delta = $stock->setOnHand($id, (int) $data['on_hand'], filled($data['reason'] ?? null) ? $data['reason'] : 'Ubah stok dari halaman produk', $request->user()->id);
        } catch (HttpException $error) {
            return back()->withInput()->withErrors(['on_hand' => $error->getMessage()]);
        }

        return back()->with('status', $delta === 0 ? 'Stok tidak berubah.'
            : 'Stok '.($delta > 0 ? 'bertambah ' : 'berkurang ').number_format(abs($delta), 0, ',', '.').' pcs menjadi '.number_format((int) $data['on_hand'], 0, ',', '.').' pcs.');
    }

    public function setStatus(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('catalog.manage');
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $name = DB::transaction(function () use ($request, $id, $data): string {
            $product = $this->documents->lock('products', $id);
            abort_if($product->sku === OdooOrders::PLACEHOLDER_SKU, 404);
            $this->documents->update('products', $id, ['active' => (bool) $data['active']]);
            $this->audit->record($request->user()->id, 'product.status', 'products', $id, ['active' => (bool) $product->active], ['active' => (bool) $data['active']]);

            return $product->name;
        }, 5);

        return back()->with('status', '“'.$name.'” '.($data['active'] ? 'diaktifkan.' : 'dinonaktifkan.'));
    }

    public function conversion(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('catalog.manage');
        $data = $request->validate([
            'unit' => ['required', 'string', 'max:24', 'regex:/^[a-z0-9_-]+$/', 'not_in:pcs'],
            'pcs_per_unit' => ['required', 'integer', 'between:1,10000'],
        ]);
        DB::transaction(function () use ($id, $request, $data): void {
            $this->documents->lock('products', $id);
            $key = ['product_id' => $id, 'unit' => $data['unit']];
            $before = DB::table('product_unit_conversions')->where($key)->first();
            DB::table('product_unit_conversions')->updateOrInsert($key, ['pcs_per_unit' => $data['pcs_per_unit']]);
            $this->audit->record($request->user()->id, 'product.conversion', 'products', $id, $before ? (array) $before : null, $data);
        }, 5);

        return back()->with('status', 'Konversi satuan disimpan.');
    }

    public function deleteConversion(Request $request, int $id, string $unit): RedirectResponse
    {
        Gate::authorize('catalog.manage');
        DB::transaction(function () use ($request, $id, $unit): void {
            $this->documents->lock('products', $id);
            $conversion = DB::table('product_unit_conversions')->where(['product_id' => $id, 'unit' => $unit])->lockForUpdate()->first();
            abort_unless($conversion, 404);
            DB::table('product_unit_conversions')->where('id', $conversion->id)->delete();
            $this->audit->record($request->user()->id, 'product.conversion_deleted', 'products', $id, before: (array) $conversion);
        }, 5);

        return back()->with('status', 'Konversi satuan dihapus.');
    }

    public function destroy(Request $request, string $module, int $id): RedirectResponse
    {
        abort_unless(in_array($module, ['customers', 'vendors', 'products', 'leads'], true), 404);
        [$title, , $manage] = self::MODULES[$module];
        Gate::authorize($manage);
        $actor = $request->user()->id;

        try {
            $name = DB::transaction(function () use ($module, $id, $actor): string {
                $record = $this->documents->lock($module, $id);
                if ($module === 'products') {
                    DB::table('product_unit_conversions')->where('product_id', $id)->delete();
                    // Empty stock rows that never moved are only placeholders and must not block the delete.
                    DB::table('stock_balances')->where(['product_id' => $id, 'on_hand' => 0, 'reserved' => 0, 'value' => 0])
                        ->whereNotExists(fn ($used) => $used->from('stock_movements')->whereColumn('stock_movements.stock_balance_id', 'stock_balances.id'))
                        ->whereNotExists(fn ($used) => $used->from('stock_reservations')->whereColumn('stock_reservations.stock_balance_id', 'stock_balances.id'))
                        ->whereNotExists(fn ($used) => $used->from('stock_counts')->whereColumn('stock_counts.stock_balance_id', 'stock_balances.id'))
                        ->delete();
                } elseif ($module === 'leads') {
                    abort_if(DB::table('quotations')->where('lead_id', $id)->exists(), 409, 'Prospek sudah terkait penawaran dan tidak bisa dihapus.');
                    DB::table('lead_activities')->where('lead_id', $id)->delete();
                }
                DB::table($module)->where('id', $id)->delete();
                $this->audit->record($actor, 'master.delete', $module, $id, (array) $record);

                return $record->name;
            });
        } catch (QueryException $exception) {
            if ($module === 'products') {
                if (! in_array($exception->errorInfo[0] ?? null, ['23000', '23503'], true)) {
                    throw $exception;
                }

                return redirect()->route('master.edit', [$module, $id])->withErrors(['delete' => 'Produk ini terkait dengan transaksi, persediaan, atau data impor, jadi tidak bisa dihapus. Nonaktifkan saja agar tidak bisa dipilih di order.']);
            }

            return back()->withErrors(['delete' => $title.' ini sudah dipakai di transaksi sehingga tidak bisa dihapus. Ubah statusnya menjadi nonaktif agar riwayatnya tetap utuh.']);
        }

        return redirect()->route('master.index', $module)->with('status', '“'.$name.'” dihapus dari daftar '.strtolower($title).'.');
    }

    public function convertLead(Request $request, int $id, Sales $sales): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $customer = $sales->customerFromLead($id, $request->user()->id);

        return redirect()->route('master.edit', ['customers', $customer])->with('status', 'Customer terhubung dengan prospek.');
    }

    public function followUp(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'], 'follow_up_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        DB::transaction(function () use ($id, $data, $request): void {
            $this->documents->lock('leads', $id);
            $this->documents->create('lead_activities', $data + ['lead_id' => $id, 'actor_id' => $request->user()->id]);
            $this->audit->record($request->user()->id, 'lead.activity', 'leads', $id);
        });

        return back()->with('status', 'Aktivitas dicatat.');
    }

    public function closeFollowUp(Request $request, int $id, int $activity): RedirectResponse
    {
        Gate::authorize('crm.manage');
        DB::transaction(function () use ($request, $id, $activity): void {
            $row = $this->documents->lock('lead_activities', $activity);
            abort_unless($row->lead_id === $id, 404);
            if ($row->done_at === null) {
                $this->documents->update('lead_activities', $activity, ['done_at' => now()]);
                $this->audit->record($request->user()->id, 'lead.follow_up_done', 'leads', $id);
            }
        });

        return back()->with('status', 'Tindak lanjut selesai.');
    }

    public function updateActivity(Request $request, int $id, int $activity): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'follow_up_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        DB::transaction(function () use ($request, $id, $activity, $data): void {
            $row = $this->documents->lock('lead_activities', $activity);
            abort_unless($row->lead_id === $id, 404);
            $this->documents->update('lead_activities', $activity, $data);
            $this->audit->record($request->user()->id, 'lead.activity_updated', 'leads', $id,
                before: ['activity_id' => $activity, 'description' => $row->description, 'follow_up_on' => $row->follow_up_on],
                after: ['activity_id' => $activity, ...$data]);
        }, 5);

        return redirect()->route('master.index', 'leads')->with('status', 'Aktivitas prospek diperbarui.');
    }

    public function destroyActivity(Request $request, int $id, int $activity): RedirectResponse
    {
        Gate::authorize('crm.manage');
        DB::transaction(function () use ($request, $id, $activity): void {
            $row = $this->documents->lock('lead_activities', $activity);
            abort_unless($row->lead_id === $id, 404);
            DB::table('lead_activities')->where('id', $activity)->delete();
            $this->audit->record($request->user()->id, 'lead.activity_deleted', 'leads', $id, before: ['activity_id' => $activity]);
        }, 5);

        return back()->with('status', 'Aktivitas prospek dihapus.');
    }

    /** @return array<string, string|int> */
    private function listContext(Request $request, string $module): array
    {
        $context = $request->validate([
            'list_q' => ['nullable', 'string', 'max:120'],
            'list_status' => ['nullable', Rule::in(['active', 'inactive', 'product_incomplete', 'archived'])],
            'list_page' => ['nullable', 'integer', 'between:1,100000'],
        ]);
        if ($module !== 'products') {
            unset($context['list_status']);
        }

        return array_filter($context, fn ($value): bool => filled($value));
    }

    /**
     * @param  array<string, string|int>  $context
     * @return array<string, string|int>
     */
    private function listIndexParams(array $context, string $module): array
    {
        return array_filter([
            'q' => $context['list_q'] ?? null,
            'product_status' => $module === 'products' ? ($context['list_status'] ?? null) : null,
            'page' => $context['list_page'] ?? null,
        ], fn ($value): bool => filled($value));
    }
}
