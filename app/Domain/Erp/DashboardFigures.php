<?php

namespace App\Domain\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The dashboard's three rows of figures: money for the month, the order floor as it stands now, and how the month went.
 * Each figure is a card: label, value, how to format it, a short note and where a click leads. Cards a user may not see
 * are left out.
 *
 * @phpstan-type Card array{label: string, value: int|float|null, format: string, note: ?string, url: ?string, icon: string, alert: bool}
 */
class DashboardFigures
{
    public function __construct(private MonthlyFinance $finance) {}

    /**
     * @param  Builder  $orders  sales_orders, narrowed by the dashboard's customer/PIC/status/SKU filters
     * @return array<string, list<Card>>
     */
    public function groups(Builder $orders, string $from, string $to): array
    {
        $today = Documents::today();
        $month = (clone $orders)->whereNotIn('sales_orders.status', ['draft', 'cancelled'])->whereBetween('sales_orders.order_date', [$from, $to]);
        $monthQuery = ['bulan' => substr($from, 0, 7)];

        $money = $this->money($month, $from, $to, $today, $monthQuery);
        $performance = $this->performance($orders, $month, $from, $to, $monthQuery);
        if (count($money) === 1) {
            // Only the sales figure is visible: it sits with the month's performance instead of alone in a row.
            [$performance, $money] = [array_merge($money, $performance), []];
        }

        return array_filter(['Uang' => $money, 'Operasional saat ini' => $this->floor($orders, $today), 'Kinerja' => $performance]);
    }

    /**
     * Confirmed customers ranked by what they ordered in the month.
     *
     * @return Collection<int, object{id: int, name: string, orders: int, value: int}>
     */
    public function topCustomers(Builder $orders, string $from, string $to)
    {
        return (clone $orders)->whereNotIn('sales_orders.status', ['draft', 'cancelled'])->whereBetween('sales_orders.order_date', [$from, $to])
            ->join('customers as customer', 'customer.id', '=', 'sales_orders.customer_id')
            ->groupBy('customer.id', 'customer.name')
            ->selectRaw('customer.id, customer.name, COUNT(*) as orders, SUM(sales_orders.total) as value')
            ->orderByDesc('value')->limit(5)->get();
    }

    /** @return list<Card> */
    private function money(Builder $month, string $from, string $to, string $today, array $monthQuery): array
    {
        $cards = [];
        $sales = (clone $month)->selectRaw('COUNT(*) as orders, COALESCE(SUM(sales_orders.total), 0) as value')->first();
        $cards[] = $this->card('Omzet', (int) $sales->value, 'money', $sales->orders.' order dikonfirmasi',
            route('sales-orders.index', $monthQuery), 'banknote');
        if (Gate::allows('finance.view_profit')) {
            $net = $this->finance->summary($from, $to)['net'];
            $cards[] = $this->card('Laba bersih', $net, 'money', 'Uang masuk dikurangi semua biaya',
                Gate::allows('finance.dashboard') ? route('finance.dashboard', $monthQuery) : null, 'pie-chart', $net < 0);
        }
        if (Gate::any(['finance.view_ledger', 'finance.post'])) {
            $cash = (int) DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
                ->join('accounts as account', 'account.id', '=', 'line.account_id')->where('account.is_cash', true)
                ->where('entry.entry_date', '<=', $today)->selectRaw('COALESCE(SUM(line.debit), 0) - COALESCE(SUM(line.credit), 0) as balance')->value('balance');
            $cards[] = $this->card('Saldo kas & bank', $cash, 'money', 'Per hari ini, semua rekening',
                Gate::allows('finance.post') ? route('accounting.operations') : route('reports.show', 'cash'), 'wallet', $cash < 0);
        }
        if (Gate::allows('finance.dashboard')) {
            $owed = 'total - paid_amount - COALESCE(credited_amount, 0)';
            $due = DB::table('invoices')->where('status', 'posted')->whereRaw($owed.' > 0')->where('due_date', '<', $today)
                ->selectRaw("COUNT(*) as documents, COALESCE(SUM({$owed}), 0) as amount")->first();
            $cards[] = $this->card('Piutang jatuh tempo', (int) $due->amount, 'money', $due->documents.' invoice lewat jatuh tempo',
                Gate::any(['invoice.draft', 'finance.view_ledger']) ? route('reports.show', 'ar') : null, 'receipt', $due->documents > 0);
            $bills = DB::table('supplier_bills')->where('status', 'posted')->whereRaw($owed.' > 0')
                ->selectRaw("COUNT(*) as documents, COALESCE(SUM({$owed}), 0) as amount, SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END) as late", [$today])->first();
            $cards[] = $this->card('Utang vendor', (int) $bills->amount, 'money',
                $bills->documents.' tagihan belum lunas'.($bills->late > 0 ? ', '.$bills->late.' lewat jatuh tempo' : ''),
                Gate::allows('purchasing.manage') ? route('general-bills.index') : null, 'landmark', $bills->late > 0);
        }

        return $cards;
    }

    /**
     * Orders in progress right now, whatever month they were made in.
     *
     * @return list<Card>
     */
    private function floor(Builder $orders, string $today): array
    {
        $open = (clone $orders)->whereNotIn('sales_orders.status', ['draft', 'cancelled', 'selesai'])->select('sales_orders.*');
        $staged = Sales::addOrderSummary(DB::query()->fromSub($open, 'document'))->addSelect('document.status', 'document.requested_on');
        $counts = DB::query()->fromSub($staged, 'live')->where('stage', '!=', 'selesai')
            ->selectRaw('COUNT(*) as active')
            ->selectRaw("SUM(CASE WHEN stage = 'produksi' AND status != 'siap_kirim' THEN 1 ELSE 0 END) as production")
            ->selectRaw("SUM(CASE WHEN stage = 'produksi' AND status = 'siap_kirim' THEN 1 ELSE 0 END) as ready")
            ->selectRaw("SUM(CASE WHEN stage = 'pengantaran' THEN 1 ELSE 0 END) as shipping")
            ->selectRaw('SUM(CASE WHEN requested_on < ? THEN 1 ELSE 0 END) as late', [$today])->first();
        $list = fn (array $query = []): string => route('sales-orders.index', $query + ['bulan' => '']);
        $cards = [
            $this->card('Order aktif', (int) $counts->active, 'count', 'Belum selesai dikirim', $list(), 'activity'),
            $this->card('Diproduksi', (int) $counts->production, 'count', 'Sedang dikerjakan', $list(['stage' => 'produksi']), 'factory'),
            $this->card('Siap kirim', (int) $counts->ready, 'count', 'Barang jadi menunggu kirim', $list(['stage' => 'produksi']), 'package'),
            $this->card('Pengantaran', (int) $counts->shipping, 'count', 'Sudah berangkat', $list(['stage' => 'pengantaran']), 'truck'),
            $this->card('Terlambat', (int) $counts->late, 'count', 'Lewat tanggal janji', $list(), 'alert', $counts->late > 0),
        ];
        if (Gate::allows('catalog.view') && Gate::allows('inventory.view')) {
            $low = DB::table('products')->leftJoinSub(app(Stock::class)->rawBalances(false), 'stock', 'stock.product_id', '=', 'products.id')
                ->where('products.active', true)->where('products.minimum_stock', '>', 0)->where('products.sku', '!=', OdooOrders::PLACEHOLDER_SKU)
                ->whereRaw('COALESCE(stock.available, 0) < products.minimum_stock')->count();
            $cards[] = $this->card('Stok minimum', $low, 'count', 'Produk di bawah batas minimum',
                route('master.index', ['module' => 'products', 'stok' => 'minimum']), 'warehouse', $low > 0);
        }

        return $cards;
    }

    /** @return list<Card> */
    private function performance(Builder $orders, Builder $month, string $from, string $to, array $monthQuery): array
    {
        $promised = (clone $orders)->whereNotIn('sales_orders.status', ['draft', 'cancelled'])->whereNotNull('sales_orders.requested_on')->select('sales_orders.*');
        $shipped = DB::query()->fromSub(Sales::addOrderSummary(DB::query()->fromSub($promised, 'document'))->addSelect('document.requested_on'), 'sent')
            ->whereBetween('shipped_on', [$from, $to])
            ->selectRaw('COUNT(*) as orders, SUM(CASE WHEN shipped_on <= requested_on THEN 1 ELSE 0 END) as on_time')->first();
        $cards = [$this->card('Tepat waktu', $shipped->orders ? 100 * $shipped->on_time / $shipped->orders : null, 'percent',
            $shipped->orders ? $shipped->on_time.' dari '.$shipped->orders.' pengiriman' : 'Belum ada pengiriman', null, 'clock',
            $shipped->orders > 0 && $shipped->on_time / $shipped->orders < .8)];

        $qc = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->whereIn('item.sales_order_id', (clone $month)->select('sales_orders.id'))->where('work.status', 'ready')
            ->selectRaw('COALESCE(SUM(work.good), 0) as good, COALESCE(SUM(work.rejected), 0) as rejected')->first();
        $made = $qc->good + $qc->rejected;
        $cards[] = $this->card('Reject produksi', $made ? 100 * $qc->rejected / $made : null, 'percent',
            $made ? number_format($qc->rejected, 0, ',', '.').' dari '.number_format($made, 0, ',', '.').' pcs' : 'Belum ada hasil produksi', null, 'circle-alert',
            $made > 0 && $qc->rejected / $made > .05);

        $repeat = (clone $month)->whereExists(fn ($query) => $query->from('sales_orders as earlier')->selectRaw('1')
            ->whereColumn('earlier.customer_id', 'sales_orders.customer_id')->whereNotIn('earlier.status', ['draft', 'cancelled'])
            ->where(fn ($older) => $older->whereColumn('earlier.order_date', '<', 'sales_orders.order_date')
                ->orWhere(fn ($same) => $same->whereColumn('earlier.order_date', 'sales_orders.order_date')->whereColumn('earlier.id', '<', 'sales_orders.id'))))->count();
        $total = (clone $month)->count();
        $cards[] = $this->card('Repeat order', $repeat, 'count', 'dari '.$total.' order bulan ini dari customer lama', route('sales-orders.index', $monthQuery), 'repeat');

        if (Gate::allows('finance.view_cost') && OrderMargin::supported()) {
            $margin = app(OrderMargin::class)->forPeriod($from, $to);
            $cards[] = $this->card('Margin order', $margin['percent'], 'percent',
                $margin['orders'] ? 'Rp'.number_format($margin['margin'], 0, ',', '.').' dari '.$margin['orders'].' order'.($margin['missing'] ? ', '.$margin['missing'].' tanpa modal' : '') : 'Belum ada data modal',
                Gate::allows('finance.dashboard') ? route('finance.dashboard', $monthQuery) : null, 'chart', $margin['margin'] < 0);
        }

        return $cards;
    }

    /** @return Card */
    private function card(string $label, int|float|null $value, string $format, ?string $note, ?string $url, string $icon, bool $alert = false): array
    {
        return compact('label', 'value', 'format', 'note', 'url', 'icon', 'alert');
    }
}
