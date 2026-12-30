<?php

namespace App\Domain\Erp;

use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class Stock
{
    public function __construct(private Documents $documents, private OdooFulfillment $legacy) {}

    public static function isLidSku(string $sku): bool
    {
        return preg_match('/(?:^|[-_\s])LID(?:[-_\s]|$)/i', $sku) === 1;
    }

    public function location(string $code, ?int $warehouse = null): int
    {
        $id = $warehouse ?? DB::table('warehouses')->where('code', 'MAIN')->value('id');

        return DB::table('locations')->where(['warehouse_id' => $id, 'code' => $code])->value('id');
    }

    public function balance(int $product, int $location, int $lot = 0): stdClass
    {
        $key = ['product_id' => $product, 'location_id' => $location, 'lot_key' => $lot];
        DB::table('stock_balances')->insertOrIgnore($key);

        return DB::table('stock_balances')->where($key)->lockForUpdate()->first();
    }

    /**
     * Set a product's total stock to the counted number in one step, like an approved stock count: the difference goes in
     * or out of the main stock, valued at the average cost (or the last purchase price when the stock was empty), and the
     * value change is booked to inventory adjustment. Stock held for orders cannot be removed.
     *
     * @return int the change in pcs
     */
    public function setOnHand(int $productId, int $target, string $reason, int $actor): int
    {
        return DB::transaction(function () use ($productId, $target, $reason, $actor): int {
            $product = $this->documents->lock('products', $productId);
            $raw = $this->location('raw');
            $main = $this->balance($product->id, $raw);
            $totals = DB::table('stock_balances')->where(['product_id' => $product->id, 'location_id' => $raw])
                ->selectRaw('COALESCE(SUM(on_hand), 0) as on_hand, COALESCE(SUM(reserved), 0) as reserved')->first();
            $delta = $target - (int) $totals->on_hand;
            if ($delta === 0) {
                return 0;
            }
            abort_if($target < (int) $totals->reserved, 409, 'Stok tidak bisa kurang dari '.number_format($totals->reserved, 0, ',', '.')
                .' pcs karena sudah dipesan order.');
            abort_if($delta < 0 && $main->on_hand - $main->reserved < -$delta, 409, 'Stok utama tidak cukup untuk dikurangi sebanyak itu.');
            $date = Documents::today();
            $count = $this->documents->create('stock_counts', [
                'stock_balance_id' => $main->id, 'actor_id' => $actor, 'approved_by' => $actor, 'status' => 'posted',
                'snapshot_on_hand' => $main->on_hand, 'snapshot_movement_id' => DB::table('stock_movements')->where('stock_balance_id', $main->id)->max('id'),
                'actual' => $main->on_hand + $delta, 'reason' => $reason, 'posted_on' => $date,
            ]);
            $amount = null;
            if ($delta > 0) {
                $amount = $main->on_hand > 0 ? Ledger::portion($main->value, $delta, $main->on_hand)
                    : $delta * (int) (DB::table('purchase_order_items')->where('product_id', $product->id)->where('quantity', '>', 0)
                        ->latest('id')->selectRaw('total / quantity as cost')->value('cost') ?? 0);
            }
            $value = $this->movement($main->id, $delta, $amount, 0, [
                'source_type' => 'stock_counts', 'source_id' => $count, 'source_line_id' => $count, 'event' => 'adjust',
                'effective_on' => $date, 'actor_id' => $actor,
            ]);
            if ($value > 0) {
                $signed = $delta > 0 ? $value : -$value;
                app(Ledger::class)->post('stock_counts', $count, 'adjust', $date, $actor, [
                    [app(Ledger::class)->account('inventory'), $signed], [app(Ledger::class)->account('inventory_adjustment'), -$signed],
                ], reason: $reason);
            }
            app(Audit::class)->record($actor, 'stock_count.adjustment', 'stock_counts', $count,
                ['on_hand' => (int) $totals->on_hand], ['on_hand' => $target], $reason);

            return $delta;
        }, 5);
    }

    /**
     * Set how many pcs of a product are held ("Stok dipesan") by hand. Lowering it first drops holds made by hand, then
     * frees order holds from the newest order back; raising it adds a hold by hand on the main stock. It can never exceed
     * the total stock.
     *
     * @return int the change in pcs
     */
    public function setReserved(int $productId, int $target, int $actor): int
    {
        return DB::transaction(function () use ($productId, $target, $actor): int {
            $this->documents->lock('products', $productId);
            $raw = $this->location('raw');
            $main = $this->balance($productId, $raw);
            $balances = DB::table('stock_balances')->where(['product_id' => $productId, 'location_id' => $raw])->lockForUpdate()->get();
            $current = (int) $balances->sum('reserved');
            $total = (int) $balances->sum('on_hand');
            abort_if($target > $total, 409, 'Stok dipesan tidak bisa lebih dari stok keseluruhan ('.number_format($total, 0, ',', '.').' pcs).');
            $delta = $target - $current;
            if ($delta === 0) {
                return 0;
            }
            if ($delta > 0) {
                DB::table('stock_balances')->where('id', $main->id)->increment('reserved', $delta);
            } else {
                $release = -$delta;
                foreach ($balances as $balance) {
                    $byHand = $balance->reserved - (int) DB::table('stock_reservations')->where('stock_balance_id', $balance->id)->sum('held');
                    $take = min($release, max(0, $byHand));
                    if ($take > 0) {
                        DB::table('stock_balances')->where('id', $balance->id)->decrement('reserved', $take);
                        $release -= $take;
                    }
                }
                $holds = DB::table('stock_reservations')->whereIn('stock_balance_id', $balances->pluck('id'))->where('held', '>', 0)
                    ->orderByDesc('id')->lockForUpdate()->get();
                foreach ($holds as $hold) {
                    if ($release === 0) {
                        break;
                    }
                    $take = min($release, $hold->held);
                    $this->documents->update('stock_reservations', $hold->id, ['held' => $hold->held - $take]);
                    DB::table('stock_balances')->where('id', $hold->stock_balance_id)->decrement('reserved', $take);
                    $release -= $take;
                }
            }
            app(Audit::class)->record($actor, 'stock.reserved_set', 'products', $productId, ['reserved' => $current], ['reserved' => $target],
                'Ubah stok dipesan dari halaman produk');

            return $delta;
        }, 5);
    }

    /**
     * Save the three stock figures of the product page in a safe order. Two of them decide the third, because
     * total = usable + held.
     *
     * @return array{total: int, reserved: int}
     */
    public function setFigures(int $productId, int $onHand, int $reserved, string $reason, int $actor): array
    {
        return DB::transaction(function () use ($productId, $onHand, $reserved, $reason, $actor): array {
            abort_if($reserved > $onHand, 409, 'Stok dipesan tidak bisa lebih dari stok keseluruhan.');
            $current = (int) DB::table('stock_balances')->where(['product_id' => $productId, 'location_id' => $this->location('raw')])->sum('reserved');
            if ($reserved < $current) {
                $held = $this->setReserved($productId, $reserved, $actor);
                $total = $this->setOnHand($productId, $onHand, $reason, $actor);
            } else {
                $total = $this->setOnHand($productId, $onHand, $reason, $actor);
                $held = $this->setReserved($productId, $reserved, $actor);
            }

            return ['total' => $total, 'reserved' => $held];
        }, 5);
    }

    /** Where goods from a vendor wait until someone confirms them into the main stock; null until the release migration ran. */
    public function incomingLocation(?int $warehouse = null): ?int
    {
        $id = $warehouse ?? DB::table('warehouses')->where('code', 'MAIN')->value('id');
        $location = DB::table('locations')->where(['warehouse_id' => $id, 'code' => 'incoming'])->value('id');

        return $location === null ? null : (int) $location;
    }

    /**
     * Pcs ordered from vendors that are not in the total stock yet, per product: still on order, or arrived and waiting
     * for confirmation ("waiting").
     */
    public function onOrder(): Builder
    {
        $ordered = DB::table('purchase_order_items as item')->join('purchase_orders as purchase', 'purchase.id', '=', 'item.purchase_order_id')
            ->whereIn('purchase.status', ['ordered', 'shipped', 'partial_received'])->whereColumn('item.received', '<', 'item.quantity')
            ->when(Schema::hasColumn('purchase_orders', 'is_history'), fn (Builder $query) => $query->where('purchase.is_history', false))
            ->selectRaw('item.product_id, item.quantity - item.received as quantity, 0 as waiting');
        $arrived = DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('location.code', 'incoming')->where('balance.on_hand', '>', 0)
            ->selectRaw('balance.product_id, balance.on_hand as quantity, balance.on_hand as waiting');

        return DB::query()->fromSub($ordered->unionAll($arrived), 'incoming')->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as on_order, SUM(waiting) as waiting');
    }

    /** Vendor goods waiting for confirmation, one group per goods receipt. */
    public function pendingReceipts(): Collection
    {
        return DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->join('products as product', 'product.id', '=', 'balance.product_id')
            ->join('goods_receipts as receipt', 'receipt.id', '=', 'balance.lot_key')
            ->join('purchase_orders as purchase', 'purchase.id', '=', 'receipt.purchase_order_id')
            ->leftJoin('vendors as vendor', 'vendor.id', '=', 'purchase.vendor_id')
            ->where('location.code', 'incoming')->where('balance.on_hand', '>', 0)
            ->orderBy('receipt.receipt_date')->orderBy('receipt.id')->orderBy('product.name')
            ->get(['receipt.id as receipt_id', 'receipt.receipt_date', 'purchase.id as purchase_id', 'purchase.number as purchase_number',
                'vendor.name as vendor', 'product.name as product', 'balance.on_hand as quantity'])
            ->groupBy('receipt_id');
    }

    /**
     * Move the goods of one vendor receipt from "waiting for confirmation" into the main stock, at the value they came in with.
     *
     * @return int the pcs added to the total stock
     */
    public function confirmReceipt(int $receiptId, int $actor): int
    {
        return DB::transaction(function () use ($receiptId, $actor): int {
            $receipt = $this->documents->lock('goods_receipts', $receiptId);
            $warehouse = DB::table('purchase_orders')->where('id', $receipt->purchase_order_id)->value('warehouse_id');
            $incoming = $this->incomingLocation($warehouse);
            $waiting = $incoming === null ? collect() : DB::table('stock_balances')->where(['location_id' => $incoming, 'lot_key' => $receiptId])
                ->where('on_hand', '>', 0)->orderBy('product_id')->lockForUpdate()->get();
            $raw = $this->location('raw', $warehouse);
            $date = Documents::today();
            $total = 0;
            foreach ($waiting as $balance) {
                $source = ['source_type' => 'goods_receipts', 'source_id' => $receiptId, 'source_line_id' => $balance->id, 'effective_on' => $date, 'actor_id' => $actor];
                $value = $this->movement($balance->id, -(int) $balance->on_hand, null, 0, $source + ['event' => 'confirm_out']);
                $this->movement($this->balance($balance->product_id, $raw)->id, (int) $balance->on_hand, $value, 0, $source + ['event' => 'confirm_in']);
                $total += (int) $balance->on_hand;
            }
            if ($total > 0) {
                app(Audit::class)->record($actor, 'stock.receipt_confirmed', 'goods_receipts', $receiptId, after: ['quantity' => $total]);
            }

            return $total;
        }, 5);
    }

    public function rawBalances(bool $canReadCost): Builder
    {
        $balances = DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('location.code', 'raw')->groupBy('balance.product_id')
            ->selectRaw('balance.product_id, SUM(balance.on_hand) as on_hand, SUM(balance.reserved) as reserved, SUM(balance.on_hand) - SUM(balance.reserved) as available');
        if ($canReadCost) {
            $balances->selectRaw('SUM(balance.value) as stock_value');
        }

        return $balances;
    }

    /** @param array<int, int>|null $itemIds */
    public function reserveOrder(int $id, ?array $itemIds = null): void
    {
        $raw = $this->location('raw');
        $lines = DB::table('sales_order_items as item')->join('products as product', 'product.id', '=', 'item.product_id')
            ->where('sales_order_id', $id)->whereIn('product.type', ['raw', 'consumable'])
            ->orderBy('item.product_id')->orderBy('item.id')->get(['item.*']);
        $history = $this->legacy->report($id);
        $reservations = DB::table('stock_reservations')->whereIn('sales_order_item_id', $lines->pluck('id'))->get()->keyBy('sales_order_item_id');
        $remaining = [];
        foreach ($history['items'] ?? [] as $itemId => $item) {
            if ($item['product_key'] !== null) {
                $key = $item['product_key'];
                $remaining[$key] = ($remaining[$key] ?? $item['remaining']) - ($reservations->get($itemId)->held ?? 0);
            }
        }
        foreach ($lines as $line) {
            if ($itemIds !== null && ! in_array($line->id, $itemIds, true)) {
                continue;
            }
            $balance = $this->balance($line->product_id, $raw);
            $reservation = $reservations->get($line->id);
            $needed = $line->quantity - ($reservation->held ?? 0) - ($reservation->issued ?? 0);
            $key = $history['items'][$line->id]['product_key'] ?? null;
            if ($history !== null) {
                $needed = min($needed, max(0, $remaining[$key] ?? 0));
            }
            $held = min($needed, $balance->on_hand - $balance->reserved);
            if ($key !== null) {
                $remaining[$key] -= $held;
            }
            if ($reservation) {
                $this->documents->update('stock_reservations', $reservation->id, ['held' => $reservation->held + $held]);
            } else {
                $this->documents->create('stock_reservations', [
                    'sales_order_item_id' => $line->id, 'stock_balance_id' => $balance->id, 'needed' => $line->quantity, 'held' => $held,
                ]);
            }
            DB::table('stock_balances')->where('id', $balance->id)->increment('reserved', $held);
        }
    }

    public function releaseOrder(int $id): void
    {
        $reservations = DB::table('stock_reservations as reservation')->join('sales_order_items as item', 'item.id', '=', 'reservation.sales_order_item_id')
            ->where('item.sales_order_id', $id)->orderBy('reservation.stock_balance_id')->get(['reservation.*']);
        foreach ($reservations as $reservation) {
            DB::table('stock_balances')->where('id', $reservation->stock_balance_id)->decrement('reserved', $reservation->held);
            $this->documents->update('stock_reservations', $reservation->id, ['held' => 0]);
        }
    }

    public function movement(int $balanceId, int $quantity, ?int $value, int $reservedUse, array $source): int
    {
        $balance = $this->documents->lock('stock_balances', $balanceId);
        $resultQuantity = BigInteger::of($balance->on_hand)->plus($quantity);
        $reserved = $balance->reserved - $reservedUse;
        abort_if($quantity === 0 || $reservedUse < 0 || $reserved < 0 || $resultQuantity->isLessThan($reserved)
            || $resultQuantity->isGreaterThan(PHP_INT_MAX), 409, 'Stok tersedia tidak mencukupi atau melebihi batas.');
        $onHand = $resultQuantity->toInt();

        $change = $value ?? -Ledger::portion($balance->value, abs($quantity), $balance->on_hand);
        $resultValue = BigInteger::of($balance->value)->plus($change);
        abort_if($resultValue->isNegative() || $resultValue->isGreaterThan(PHP_INT_MAX) || ($onHand === 0 && ! $resultValue->isZero()),
            409, 'Valuasi stok tidak konsisten.');
        DB::table('stock_movements')->insert([
            'stock_balance_id' => $balanceId, 'quantity' => $quantity, 'value' => $change, 'created_at' => now(),
        ] + $source);
        DB::table('stock_balances')->where('id', $balanceId)->update([
            'on_hand' => $onHand, 'reserved' => $reserved, 'value' => $resultValue->toInt(),
        ]);

        return abs($change);
    }
}
