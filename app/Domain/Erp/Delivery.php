<?php

namespace App\Domain\Erp;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class Delivery
{
    public function __construct(
        private Documents $documents,
        private Stock $stock,
        private Ledger $ledger,
        private Sales $sales,
        private Audit $audit,
        private OdooStockOpening $opening,
        private OdooFulfillment $legacy,
    ) {}

    public function create(int $orderId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($orderId, $data, $actor): int {
            $order = $this->documents->lock('sales_orders', $orderId);
            $existing = DB::table('deliveries')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->sales_order_id === $orderId, 409, 'Kunci surat jalan sudah digunakan.');

                return $existing->id;
            }
            abort_if(in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Order tidak tersedia untuk pengiriman.');
            $items = $this->packageItems($orderId, $data['items']);
            $this->legacy->ensureCanShip($orderId, $items);
            $delivery = $this->documents->create('deliveries', Arr::except($data, ['items']) + [
                'sales_order_id' => $orderId, 'customer_id' => $order->customer_id, 'actor_id' => $actor,
                'address' => $order->address, 'status' => 'draft', 'number' => $this->documents->number('DO', $data['dispatch_on']),
            ]);
            foreach ($items as $row) {
                $item = $this->documents->lock('sales_order_items', $row['sales_order_item_id']);
                abort_unless($item->sales_order_id === $orderId && $row['quantity'] <= $item->quantity - $item->net_delivered - $item->in_transit, 409, 'Jumlah surat jalan melebihi sisa order.');
                DB::table('delivery_items')->insert(['delivery_id' => $delivery] + $row);
            }
            $this->audit->record($actor, 'delivery.create', 'deliveries', $delivery);

            return $delivery;
        }, 5);
    }

    public function updateDraft(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $delivery] = $this->lockContext($id);
            abort_unless($delivery->status === 'draft', 409, 'Hanya draft surat jalan yang dapat diubah.');
            abort_if(in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Order tidak tersedia untuk pengiriman.');
            $lines = [];
            foreach ($this->packageItems($order->id, $data['items']) as $row) {
                $item = $this->documents->lock('sales_order_items', $row['sales_order_item_id']);
                abort_unless($item->sales_order_id === $order->id && $row['quantity'] <= $item->quantity - $item->net_delivered - $item->in_transit,
                    409, 'Jumlah surat jalan melebihi sisa order.');
                if ($row['quantity'] > 0) {
                    $lines[] = $row;
                }
            }
            abort_if($lines === [], 422, 'Masukkan jumlah yang akan dikirim.');
            $this->legacy->ensureCanShip($order->id, $lines);
            $values = Arr::only($data, ['dispatch_on', 'courier', 'delivery_cost']);
            if ($delivery->dispatch_on !== $data['dispatch_on']) {
                $values['number'] = $this->documents->number('DO', $data['dispatch_on']);
            }
            DB::table('delivery_items')->where('delivery_id', $id)->delete();
            DB::table('delivery_items')->insert(array_map(fn (array $line): array => ['delivery_id' => $id] + $line, $lines));
            $this->documents->update('deliveries', $id, $values);
            $this->audit->record($actor, 'delivery.update', 'deliveries', $id,
                before: ['number' => $delivery->number], after: ['number' => $values['number'] ?? $delivery->number]);
        }, 5);
    }

    public function deleteDraft(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            [, $delivery] = $this->lockContext($id);
            abort_unless($delivery->status === 'draft', 409, 'Hanya draft surat jalan yang bisa dihapus.');
            DB::table('delivery_items')->where('delivery_id', $id)->delete();
            DB::table('deliveries')->where('id', $id)->delete();
            $this->audit->record($actor, 'delivery.delete', 'deliveries', $id, before: ['number' => $delivery->number]);
        }, 5);
    }

    /**
     * Goods whose work order nobody has started can still leave straight from the warehouse when the admin ticks it on
     * the delivery note, for example plain stock sold as is.
     */
    public function canSendLidFromWarehouse(int $itemId, string $sku, bool $locking = false): bool
    {
        return DB::table('work_orders')->where('sales_order_item_id', $itemId)->exists()
            && Production::untouchedItems([$itemId], $locking);
    }

    public function previewStock(Collection $lines): array
    {
        $preview = [];
        foreach ($lines as $line) {
            $item = (object) ['id' => $line->sales_order_item_id, 'sku' => $line->sku, 'product_id' => $line->product_id];
            [$warehouse] = $this->dispatchSource($item, false);
            $preview[$line->id] = [
                'warehouse' => $warehouse,
                'available' => $this->previewBalance($item, $warehouse),
                'lid_warehouse' => ! $warehouse && $this->canSendLidFromWarehouse($item->id, $item->sku)
                    ? $this->previewBalance($item, true) : null,
            ];
        }

        return $preview;
    }

    private function previewBalance(stdClass $item, bool $warehouse): int
    {
        $balance = DB::table('stock_balances')->where([
            'location_id' => $this->stock->location($warehouse ? 'raw' : 'finished'),
            'product_id' => $item->product_id, 'lot_key' => $warehouse ? 0 : $item->id,
        ])->first(['id', 'on_hand', 'reserved']);
        $held = $warehouse && $balance ? DB::table('stock_reservations')->where([
            'sales_order_item_id' => $item->id, 'stock_balance_id' => $balance->id,
        ])->value('held') : 0;

        return ($balance->on_hand ?? 0) - ($balance->reserved ?? 0) + ($held ?? 0);
    }

    /** @return array{bool, bool} */
    private function dispatchSource(stdClass $item, bool $useWarehouseForLid): array
    {
        $hasWorkOrder = DB::table('work_orders')->where('sales_order_item_id', $item->id)->exists();
        $warehouse = (! $hasWorkOrder || ($useWarehouseForLid && $this->canSendLidFromWarehouse($item->id, $item->sku, true)))
            && in_array(DB::table('products')->where('id', $item->product_id)->value('type'), ['raw', 'consumable'], true);

        return [$warehouse, $hasWorkOrder];
    }

    public function dispatch(int $id, int $actor, bool $useWarehouseForLid = false): void
    {
        DB::transaction(function () use ($id, $actor, $useWarehouseForLid): void {
            [$order, $delivery] = $this->lockContext($id);
            if ($delivery->status === 'dispatched') {
                return;
            }
            abort_unless($delivery->status === 'draft' && ! in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Surat jalan tidak dapat diberangkatkan.');
            abort_if($delivery->dispatch_on > Documents::today(), 409, 'Tanggal pemberangkatan belum tiba.');
            $costByAccount = ['inventory' => 0, 'finished' => 0];
            $lines = $this->lines($id);
            $saved = $lines->map(fn ($line): array => ['sales_order_item_id' => $line->sales_order_item_id, 'quantity' => $line->quantity])->all();
            $this->legacy->ensureCanShip($order->id, $saved);
            if (array_sum(array_column($this->packageItems($order->id, $saved), 'quantity')) !== array_sum(array_column($saved, 'quantity'))) {
                throw ValidationException::withMessages(['items' => 'Simpan ulang draft surat jalan agar LID paket ikut tercantum.']);
            }
            foreach ($lines as $line) {
                $item = $this->documents->lock('sales_order_items', $line->sales_order_item_id);
                abort_if($line->quantity > $item->quantity - $item->net_delivered - $item->in_transit, 409, 'Pengiriman melampaui sisa order.');
                $source = $this->source('deliveries', $id, $line->id, $delivery->dispatch_on, $actor);
                [$directStock, $hasWorkOrder] = $this->dispatchSource($item, $useWarehouseForLid);
                $sourceCode = $directStock ? 'raw' : 'finished';
                $origin = $this->stock->balance($item->product_id, $this->stock->location($sourceCode), $directStock ? 0 : $item->id);
                $reservation = $directStock ? DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->lockForUpdate()->first() : null;
                $reservedUse = min($reservation->held ?? 0, $line->quantity);
                $available = $origin->on_hand - $origin->reserved + $reservedUse;
                if ($line->quantity > $available) {
                    if ($hasWorkOrder && ! $directStock) {
                        throw ValidationException::withMessages([
                            'stock' => $item->sku.' membutuhkan '.number_format($line->quantity, 0, ',', '.')
                                .' pcs untuk dikirim. Stok hasil QC untuk item order ini tersedia '
                                .number_format($available, 0, ',', '.').' pcs. '.($this->canSendLidFromWarehouse($item->id, $item->sku)
                                    ? 'Kalau barangnya diambil dari stok gudang, centang Kirim dari stok gudang lalu berangkatkan lagi.'
                                    : 'Periksa work order pada order penjualan.'),
                        ]);
                    }
                    $candidate = $directStock ? $this->opening->candidates($item->product_id)->first() : null;
                    $action = match ($candidate['status'] ?? null) {
                        'ready' => 'Minta owner mengaktifkan stok awal di Persediaan atau detail produk.',
                        'blocked', 'reserved' => 'Periksa bagian Stok awal di Persediaan dan cocokkan data migrasi.',
                        default => 'Periksa Persediaan dan reservasi order.',
                    };
                    throw ValidationException::withMessages(['stock' => 'Stok tersedia untuk '.$item->sku.' tidak cukup. '.$action]);
                }
                $transit = $this->stock->balance($item->product_id, $this->stock->location('transit'), $line->id);
                $value = $this->stock->movement($origin->id, -$line->quantity, null, $reservedUse, $source + ['event' => 'dispatch_out']);
                $this->stock->movement($transit->id, $line->quantity, $value, 0, $source + ['event' => 'dispatch_transit']);
                if ($reservation) {
                    $this->documents->update('stock_reservations', $reservation->id, [
                        'held' => $reservation->held - $reservedUse, 'issued' => $reservation->issued + $line->quantity,
                    ]);
                }
                DB::table('sales_order_items')->where('id', $item->id)->increment('in_transit', $line->quantity);
                if ($directStock) {
                    app(Production::class)->afterWarehouseShipment($item->id, $actor);
                }
                $costByAccount[$directStock ? 'inventory' : 'finished'] += $value;
            }
            $cost = array_sum($costByAccount);
            if ($cost > 0) {
                $journalLines = [[$this->ledger->account('transit'), $cost]];
                foreach ($costByAccount as $account => $amount) {
                    if ($amount > 0) {
                        $journalLines[] = [$this->ledger->account($account), -$amount];
                    }
                }
                $this->ledger->post('deliveries', $id, 'dispatch', $delivery->dispatch_on, $actor, $journalLines);
            }
            $this->documents->update('deliveries', $id, ['status' => 'dispatched']);
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'delivery.dispatch', 'deliveries', $id);
        }, 5);
    }

    public function receive(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $delivery] = $this->lockContext($id);
            if (in_array($delivery->status, ['delivered', 'returned'], true)) {
                return;
            }
            abort_unless($delivery->status === 'dispatched' && $data['delivered_on'] >= $delivery->dispatch_on, 409, 'Pengiriman belum diberangkatkan atau tanggal terima tidak valid.');
            $cost = 0;
            $revenue = 0;
            foreach ($this->lines($id) as $line) {
                $item = $this->documents->lock('sales_order_items', $line->sales_order_item_id);
                $transit = $this->stock->balance($item->product_id, $this->stock->location('transit'), $line->id);
                $value = $this->stock->movement($transit->id, -$line->quantity, null, 0, $this->source('deliveries', $id, $line->id, $data['delivered_on'], $actor) + ['event' => 'delivered']);
                $cost += $value;
                $next = $item->net_delivered + $line->quantity;
                $revenue += $this->revenueAt($item, $next) - $this->revenueAt($item, $item->net_delivered);
                DB::table('delivery_items')->where('id', $line->id)->update(['delivered_cost' => $value]);
                DB::table('sales_order_items')->where('id', $item->id)->update(['net_delivered' => $next, 'in_transit' => $item->in_transit - $line->quantity]);
            }
            $deferred = min($order->deferred_value, $revenue);
            $unbilled = $revenue - $deferred;
            if ($cost > 0 || $revenue > 0) {
                $this->ledger->post('deliveries', $id, 'deliver', $data['delivered_on'], $actor, [
                    [$this->ledger->account('cogs'), $cost], [$this->ledger->account('transit'), -$cost],
                    [$this->ledger->account('deferred'), $deferred, $order->customer_id],
                    [$this->ledger->account('unbilled'), $unbilled, $order->customer_id],
                    [$this->ledger->account('revenue'), -$revenue, $order->customer_id],
                ]);
            }
            $this->documents->update('sales_orders', $order->id, [
                'deferred_value' => $order->deferred_value - $deferred, 'unbilled_value' => $order->unbilled_value + $unbilled,
            ]);
            $this->documents->update('deliveries', $id, $data + ['status' => 'delivered']);
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'delivery.confirm_receipt', 'deliveries', $id);
        }, 5);
    }

    public function fail(int $id, string $date, string $reason, int $actor): void
    {
        DB::transaction(function () use ($id, $date, $reason, $actor): void {
            [$order, $delivery] = $this->lockContext($id);
            if ($delivery->status === 'failed') {
                return;
            }
            abort_unless($delivery->status === 'dispatched' && $date >= $delivery->dispatch_on, 409, 'Surat jalan tidak dapat dikembalikan dari transit.');
            $cost = 0;
            foreach ($this->lines($id) as $line) {
                $item = $this->documents->lock('sales_order_items', $line->sales_order_item_id);
                $source = $this->source('deliveries', $id, $line->id, $date, $actor);
                $origin = $this->dispatchOrigin($id, $line->id);
                $transit = $this->stock->balance($item->product_id, $this->stock->location('transit'), $line->id);
                $value = $this->stock->movement($transit->id, -$line->quantity, null, 0, $source + ['event' => 'failed_transit']);
                $this->stock->movement($origin->balance_id, $line->quantity, $value, 0,
                    $source + ['event' => $origin->location === 'raw' ? 'failed_raw' : 'failed_finished']);
                if ($origin->location === 'raw') {
                    $reservation = DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->lockForUpdate()->first();
                    if ($reservation) {
                        $this->documents->update('stock_reservations', $reservation->id, ['issued' => $reservation->issued - $line->quantity]);
                    }
                }
                DB::table('sales_order_items')->where('id', $item->id)->decrement('in_transit', $line->quantity);
                $cost += $value;
            }
            $this->stock->reserveOrder($order->id);
            if ($cost > 0) {
                $this->ledger->reverse('deliveries', $id, 'failed', 'dispatch', $date, $actor, $reason);
            }
            $this->documents->update('deliveries', $id, ['status' => 'failed', 'failure_reason' => $reason]);
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'delivery.failed', 'deliveries', $id, reason: $reason);
        }, 5);
    }

    public function returnItem(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $delivery] = $this->lockContext($id);
            $saved = DB::table('delivery_returns')->where('request_key', $data['request_key'])->first();
            if ($saved) {
                abort_unless($saved->delivery_item_id === (int) $data['delivery_item_id'], 409, 'Kunci retur sudah digunakan.');

                return;
            }
            abort_unless($delivery->status === 'delivered' && $data['returned_on'] >= $delivery->delivered_on, 409, 'Retur memerlukan pengiriman yang sudah diterima.');
            $line = $this->documents->lock('delivery_items', $data['delivery_item_id']);
            $returned = $line->returned + $data['quantity'];
            abort_unless($line->delivery_id === $id && $returned <= $line->quantity, 409, 'Retur melebihi jumlah barang yang diterima.');
            $item = $this->documents->lock('sales_order_items', $line->sales_order_item_id);
            $next = $item->net_delivered - $data['quantity'];
            $revenue = $this->revenueAt($item, $item->net_delivered) - $this->revenueAt($item, $next);
            $cost = $data['usable'] ? Ledger::portion($line->delivered_cost, $returned, $line->quantity)
                - Ledger::portion($line->delivered_cost, $line->returned, $line->quantity) : 0;
            $return = $this->documents->create('delivery_returns', $data + ['actor_id' => $actor]);
            $origin = $this->dispatchOrigin($delivery->id, $line->id);
            $location = $this->stock->location($data['usable'] ? $origin->location : 'quarantine');
            $balance = $this->stock->balance($item->product_id, $location, $data['usable'] ? $origin->lot_key : $item->id);
            $this->stock->movement($balance->id, $data['quantity'], $cost, 0, $this->source('delivery_returns', $return, $line->id, $data['returned_on'], $actor) + ['event' => 'returned']);
            if ($origin->location === 'raw') {
                $reservation = DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->lockForUpdate()->first();
                if ($reservation) {
                    $this->documents->update('stock_reservations', $reservation->id, ['issued' => $reservation->issued - $data['quantity']]);
                }
                $this->stock->reserveOrder($order->id);
            }
            $unbilled = min($order->unbilled_value, $revenue);
            $deferred = $revenue - $unbilled;
            if ($revenue > 0 || $cost > 0) {
                $this->ledger->post('delivery_returns', $return, 'return', $data['returned_on'], $actor, [
                    [$this->ledger->account($origin->location === 'raw' ? 'inventory' : 'finished'), $cost], [$this->ledger->account('cogs'), -$cost],
                    [$this->ledger->account('revenue'), $revenue, $order->customer_id],
                    [$this->ledger->account('unbilled'), -$unbilled, $order->customer_id],
                    [$this->ledger->account('deferred'), -$deferred, $order->customer_id],
                ], reason: $data['reason']);
            }
            $this->documents->update('sales_orders', $order->id, ['unbilled_value' => $order->unbilled_value - $unbilled, 'deferred_value' => $order->deferred_value + $deferred]);
            DB::table('delivery_items')->where('id', $line->id)->update(['returned' => $returned]);
            DB::table('sales_order_items')->where('id', $item->id)->update(['net_delivered' => $next]);
            if (! DB::table('delivery_items')->where('delivery_id', $id)->whereColumn('returned', '<', 'quantity')->exists()) {
                $this->documents->update('deliveries', $id, ['status' => 'returned']);
            }
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'delivery.return', 'deliveries', $id, after: ['quantity' => $data['quantity']], reason: $data['reason']);
        }, 5);
    }

    private function lockContext(int $id): array
    {
        $orderId = DB::table('deliveries')->where('id', $id)->value('sales_order_id');
        abort_unless($orderId, 404);

        return [$this->documents->lock('sales_orders', $orderId), $this->documents->lock('deliveries', $id)];
    }

    private function packageItems(int $orderId, array $rows): array
    {
        $items = DB::table('sales_order_items')->where('sales_order_id', $orderId)->orderBy('id')->get();
        $cups = $items->whereNotNull('lid_product_id')->groupBy('lid_product_id');
        if ($cups->isEmpty()) {
            return $rows;
        }

        $requested = array_column($rows, 'quantity', 'sales_order_item_id');
        $remaining = fn ($item): int => $item->quantity - $item->net_delivered - $item->in_transit;
        $lids = $items->whereIn('product_id', $cups->keys())->groupBy('product_id');
        foreach ($cups as $lidId => $cupItems) {
            $lidItems = $lids->get($lidId, collect());
            $cupQuantity = $cupItems->sum(fn ($item): int => $requested[$item->id] ?? 0);
            $lidQuantity = $lidItems->sum(fn ($item): int => $requested[$item->id] ?? 0);
            if ($cupQuantity === 0 && $lidQuantity === 0) {
                continue;
            }

            $extra = max(0, $lidItems->sum($remaining) - $cupItems->sum($remaining));
            $sku = $lidItems->first()?->sku ?? 'LID pasangan '.$cupItems->first()->sku;
            if ($lidQuantity > $cupQuantity + $extra) {
                throw ValidationException::withMessages(['items' => $sku.' mencakup tutup untuk paket CUP yang belum dikirim. Sesuaikan jumlah tutup atau sertakan CUP pasangannya.']);
            }

            $missing = max(0, $cupQuantity - $lidQuantity);
            foreach ($lidItems as $lid) {
                $send = $requested[$lid->id] ?? 0;
                $add = min($missing, max(0, $remaining($lid) - $send));
                $requested[$lid->id] = $send + $add;
                $missing -= $add;
            }
            if ($missing > 0) {
                throw ValidationException::withMessages(['items' => 'Sisa '.$sku.' pada order tidak mencukupi kebutuhan tutup paket CUP.']);
            }
        }

        $prepared = [];
        foreach (array_filter($requested) as $id => $quantity) {
            $prepared[] = ['sales_order_item_id' => $id, 'quantity' => $quantity];
        }

        return $prepared;
    }

    private function lines(int $id): Collection
    {
        return DB::table('delivery_items')->where('delivery_id', $id)->orderBy('sales_order_item_id')->get();
    }

    private function dispatchOrigin(int $deliveryId, int $lineId): stdClass
    {
        $origin = DB::table('stock_movements as movement')
            ->join('stock_balances as balance', 'balance.id', '=', 'movement.stock_balance_id')
            ->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('movement.source_type', 'deliveries')->where('movement.source_id', $deliveryId)
            ->where('movement.source_line_id', $lineId)->where('movement.event', 'dispatch_out')
            ->first(['balance.id as balance_id', 'balance.lot_key', 'location.code as location']);
        abort_unless($origin && in_array($origin->location, ['raw', 'finished'], true), 409, 'Sumber stok pengiriman tidak ditemukan.');

        return $origin;
    }

    private function source(string $type, int $id, int $line, string $date, int $actor): array
    {
        return ['source_type' => $type, 'source_id' => $id, 'source_line_id' => $line, 'effective_on' => $date, 'actor_id' => $actor];
    }

    private function revenueAt(stdClass $item, int $quantity): int
    {
        return Ledger::portion($item->total, $quantity, $item->quantity);
    }
}
