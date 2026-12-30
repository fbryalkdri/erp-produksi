<?php

namespace App\Domain\Erp;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an order earns: its selling value less the cost of the goods in it and the direct costs noted against it.
 *
 * The goods cost per piece comes, in order of preference, from what the delivered pieces actually left stock at, the
 * average value of the stock on hand, or the last purchase price. Goods with none of these have no known cost.
 */
class OrderMargin
{
    public static function supported(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasTable('order_costs');
    }

    /**
     * @return array{sales: int, goods: int, direct: int, margin: ?int, percent: ?float, actual: bool, missing: list<string>, costs: Collection<int, object>}
     */
    public function forOrder(int $orderId): array
    {
        $order = DB::table('sales_orders')->where('id', $orderId)->first(['id', 'total']);
        $figures = $this->figures(collect([$order]))[$orderId];
        $figures['costs'] = self::supported()
            ? DB::table('order_costs')->where('sales_order_id', $orderId)->orderBy('id')->get(['id', 'description', 'amount'])
            : collect();

        return $figures;
    }

    /**
     * Margin of the confirmed orders dated in the period.
     *
     * @return array{orders: int, sales: int, goods: int, direct: int, margin: int, percent: ?float, missing: int}
     */
    public function forPeriod(string $from, string $to): array
    {
        $orders = DB::table('sales_orders')->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('order_date', [$from, $to])->get(['id', 'total']);
        $known = collect($this->figures($orders))->filter(fn (array $row): bool => $row['margin'] !== null);
        $sales = (int) $known->sum('sales');
        $margin = (int) $known->sum('margin');

        return ['orders' => $known->count(), 'sales' => $sales, 'goods' => (int) $known->sum('goods'), 'direct' => (int) $known->sum('direct'),
            'margin' => $margin, 'percent' => $sales > 0 ? round($margin / $sales * 100, 1) : null, 'missing' => $orders->count() - $known->count()];
    }

    /**
     * @param  Collection<int, object>  $orders  rows with id and total
     * @return array<int, array{sales: int, goods: int, direct: int, margin: ?int, percent: ?float, actual: bool, missing: list<string>}>
     */
    private function figures(Collection $orders): array
    {
        $ids = $orders->pluck('id')->all();
        $items = DB::table('sales_order_items')->whereIn('sales_order_id', $ids)->orderBy('id')
            ->get(['id', 'sales_order_id', 'product_id', 'name', 'quantity'])->groupBy('sales_order_id');
        $shipped = DB::table('stock_movements as movement')->join('delivery_items as line', 'line.id', '=', 'movement.source_line_id')
            ->where(['movement.source_type' => 'deliveries', 'movement.event' => 'dispatch_out'])
            ->whereIn('line.sales_order_item_id', $items->flatten()->pluck('id'))->groupBy('line.sales_order_item_id')
            ->selectRaw('line.sales_order_item_id as item_id, SUM(ABS(movement.value)) as value, SUM(ABS(movement.quantity)) as quantity')
            ->get()->keyBy('item_id');
        $unitCosts = $this->unitCosts($items->flatten()->pluck('product_id')->unique()->all());
        $direct = self::supported()
            ? DB::table('order_costs')->whereIn('sales_order_id', $ids)->groupBy('sales_order_id')->selectRaw('sales_order_id, SUM(amount) as amount')->pluck('amount', 'sales_order_id')
            : collect();

        $result = [];
        foreach ($orders as $order) {
            $goods = 0;
            $missing = [];
            $actual = true;
            foreach ($items->get($order->id, collect()) as $item) {
                $sent = $shipped->get($item->id);
                $perPiece = $sent && $sent->quantity > 0 ? $sent->value / $sent->quantity : ($unitCosts[$item->product_id] ?? null);
                $actual = $actual && $sent !== null && $sent->quantity > 0;
                if ($perPiece === null) {
                    $missing[] = $item->name;

                    continue;
                }
                $goods += (int) round($perPiece * $item->quantity);
            }
            if (! $items->has($order->id)) {
                $missing[] = 'rincian barang';
            }
            $directCost = (int) ($direct[$order->id] ?? 0);
            $sales = (int) $order->total;
            $margin = $missing === [] ? $sales - $goods - $directCost : null;
            $result[$order->id] = ['sales' => $sales, 'goods' => $goods, 'direct' => $directCost, 'margin' => $margin,
                'percent' => $margin !== null && $sales > 0 ? round($margin / $sales * 100, 1) : null,
                'actual' => $actual && $missing === [], 'missing' => array_values(array_unique($missing))];
        }

        return $result;
    }

    /**
     * Cost of one piece of each product: the average value of its stock on hand, else its last purchase price.
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    private function unitCosts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $costs = DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('location.code', 'raw')->whereIn('balance.product_id', $productIds)->groupBy('balance.product_id')
            ->havingRaw('SUM(balance.on_hand) > 0 AND SUM(balance.value) > 0')
            ->selectRaw('balance.product_id, SUM(balance.value) * 1.0 / SUM(balance.on_hand) as cost')
            ->pluck('cost', 'product_id')->map(fn ($cost): float => (float) $cost)->all();
        $purchases = DB::table('purchase_order_items as item')->join('purchase_orders as purchase', 'purchase.id', '=', 'item.purchase_order_id')
            ->whereNotIn('purchase.status', ['draft', 'cancelled'])->where('item.quantity', '>', 0)->where('item.total', '>', 0)
            ->whereIn('item.product_id', array_diff($productIds, array_keys($costs)))
            ->orderByDesc('purchase.order_date')->orderByDesc('item.id')->get(['item.product_id', 'item.total', 'item.quantity']);
        foreach ($purchases as $purchase) {
            $costs[$purchase->product_id] ??= $purchase->total / $purchase->quantity;
        }

        return $costs;
    }
}
