<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class OdooStockOpening
{
    private const OPEN_ORDER_STATES = ['confirmed', 'pengerjaan', 'siap_kirim', 'pengantaran'];

    public function __construct(
        private OdooHistory $imports,
        private Documents $documents,
        private Stock $stock,
        private Ledger $ledger,
        private Audit $audit,
        private OdooFulfillment $legacy,
    ) {}

    public function candidates(?int $productId = null): Collection
    {
        return DB::table('odoo_history_records as variant')
            ->join('import_rows as source', 'source.id', '=', 'variant.import_row_id')
            ->join('products as product', 'product.id', '=', 'variant.product_id')
            ->where('variant.dataset', 'product.product')->whereNull('variant.archived_at')
            ->when($productId !== null, fn ($query) => $query->where('product.id', $productId))
            ->whereIn('product.type', ['raw', 'consumable'])->orderBy('product.sku')
            ->get(['variant.id as variant_id', 'variant.product_id', 'product.sku', 'product.name', 'source.encrypted_payload'])
            ->map(fn ($variant): array => $this->inspect($variant));
    }

    public function availableOrderItems(array $productIds): Collection
    {
        $items = DB::table('sales_order_items as item')->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')
            ->join('customers as customer', 'customer.id', '=', 'orders.customer_id')
            ->leftJoin('odoo_history_records as legacy', fn ($join) => $join->on('legacy.sales_order_id', '=', 'orders.id')->where('legacy.dataset', 'sale.order'))
            ->whereIn('item.product_id', $productIds)->whereIn('orders.status', self::OPEN_ORDER_STATES)
            ->whereRaw('item.quantity > item.net_delivered + item.in_transit')
            ->orderBy('orders.number')->orderBy('item.id')
            ->get(['item.id', 'item.sales_order_id', 'item.product_id', 'item.quantity', 'item.net_delivered', 'item.in_transit', 'orders.number', 'legacy.reference', 'customer.name as customer']);
        $reports = [];
        foreach ($items as $item) {
            $item->remaining = $item->quantity - $item->net_delivered - $item->in_transit;
            if ($item->reference !== null) {
                $reports[$item->sales_order_id] ??= $this->legacy->report($item->sales_order_id);
                $item->remaining = min($item->remaining, $reports[$item->sales_order_id]['items'][$item->id]['remaining'] ?? 0);
            }
        }

        return $items->where('remaining', '>', 0)->groupBy('product_id');
    }

    /**
     * Turn one product's imported stock into usable stock without asking anyone to match it by hand.
     * Stock Odoo held for orders is reserved for the oldest open orders of that product; whatever cannot be
     * matched to an open order stays usable.
     */
    public function activateAutomatically(int $productId, string $date, int $actor): int
    {
        $candidate = $this->candidates($productId)->first();
        if (! $candidate || ! in_array($candidate['status'], ['ready', 'reserved'], true)) {
            return 0;
        }
        if ($candidate['status'] === 'ready') {
            return $this->activateReady($date, $actor, $productId);
        }
        $left = $candidate['quantity'] - $candidate['free'];
        $reservations = [];
        foreach ($this->availableOrderItems([$productId])->get($productId, collect()) as $item) {
            if ($left < 1) {
                break;
            }
            $reservations[$item->id] = min($left, $item->remaining);
            $left -= $reservations[$item->id];
        }
        if ($reservations !== []) {
            try {
                return $this->activateReady($date, $actor, $productId, $reservations, true);
            } catch (ValidationException) {
                // An old order cannot take the reservation: keep the stock usable instead.
            }
        }

        return $this->activateReady($date, $actor, $productId, [], true);
    }

    /** @param array<int, int> $reservations */
    public function activateReady(string $date, int $actor, ?int $productId = null, array $reservations = [], bool $partial = false): int
    {
        return DB::transaction(function () use ($date, $actor, $productId, $reservations, $partial): int {
            abort_if(Ledger::period($date)->locked, 409, 'Periode tanggal saldo awal sudah dikunci.');
            DB::table('document_sequences')->insertOrIgnore(['scope' => 'odoo_stock_opening', 'value' => 0]);
            DB::table('document_sequences')->where('scope', 'odoo_stock_opening')->lockForUpdate()->first();
            $status = $reservations === [] ? 'ready' : 'reserved';
            $candidates = $partial ? $this->candidates($productId)->whereIn('status', ['ready', 'reserved'])
                : $this->candidates($productId)->where('status', $status);
            $orderItems = collect();
            if ($reservations !== []) {
                if ($productId === null || $candidates->count() !== 1) {
                    throw ValidationException::withMessages(['reservations' => 'Pilih satu produk dengan reservasi dari stok awal impor.']);
                }
                $orderItems = $this->lockReservationItems($productId, $reservations);
            }
            $count = 0;
            foreach ($candidates as $candidate) {
                $product = $this->documents->lock('products', $candidate['product_id']);
                $variant = $this->documents->lock('odoo_history_records', $candidate['variant_id']);
                abort_unless($variant->product_id === $product->id && $variant->archived_at === null
                    && in_array($product->type, ['raw', 'consumable'], true), 409, 'Kaitan produk impor telah berubah. Muat ulang halaman.');
                $balance = $this->stock->balance($candidate['product_id'], $this->stock->location('raw'));
                $source = $this->documents->lock('import_rows', $variant->import_row_id);
                $candidate = $this->inspect((object) [
                    'variant_id' => $variant->id, 'product_id' => $product->id,
                    'sku' => $product->sku, 'name' => $product->name, 'encrypted_payload' => $source->encrypted_payload,
                ], true);
                abort_unless($partial ? in_array($candidate['status'], ['ready', 'reserved'], true) : $candidate['status'] === $status,
                    409, $candidate['reason'] ?? 'Status stok awal berubah. Muat ulang halaman.');
                if ($partial ? array_sum($reservations) > $candidate['quantity'] - $candidate['free'] : array_sum($reservations) !== $candidate['quantity'] - $candidate['free']) {
                    throw ValidationException::withMessages(['reservations' => 'Jumlah reservasi harus sama dengan selisih stok fisik dan stok tersedia pada data impor.']);
                }
                $this->stock->movement($balance->id, $candidate['quantity'], $candidate['value'], 0, [
                    'source_type' => 'odoo_history_records', 'source_id' => $candidate['variant_id'],
                    'source_line_id' => $candidate['variant_id'], 'event' => 'opening_import',
                    'effective_on' => $date, 'actor_id' => $actor,
                ]);
                foreach ($orderItems as $item) {
                    $existing = DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->lockForUpdate()->first();
                    $values = ['stock_balance_id' => $balance->id, 'needed' => $item->quantity, 'held' => $reservations[$item->id]];
                    if ($existing) {
                        abort_unless($existing->held === 0 && $existing->issued === 0, 409, 'Reservasi order sudah berubah. Muat ulang halaman.');
                        $this->documents->update('stock_reservations', $existing->id, $values);
                    } else {
                        $this->documents->create('stock_reservations', ['sales_order_item_id' => $item->id] + $values);
                    }
                }
                if ($reservations !== []) {
                    DB::table('stock_balances')->where('id', $balance->id)->increment('reserved', array_sum($reservations));
                }
                if ($candidate['value'] > 0) {
                    $this->ledger->post('odoo_history_records', $candidate['variant_id'], 'opening_import', $date, $actor, [
                        [$this->ledger->account('inventory'), $candidate['value']],
                        [$this->ledger->account('opening_balance'), -$candidate['value']],
                    ]);
                }
                $this->audit->record($actor, 'import.product_stock_activated', 'products', $candidate['product_id'],
                    after: ['variant_id' => $candidate['variant_id'], 'quantity' => $candidate['quantity'], 'value' => $candidate['value'], 'reservations' => $reservations]);
                $count++;
            }

            return $count;
        }, 5);
    }

    private function lockReservationItems(int $productId, array $reservations): Collection
    {
        $items = DB::table('sales_order_items')->whereIn('id', array_keys($reservations))
            ->orderBy('id')->get(['id', 'sales_order_id']);
        abort_unless($items->count() === count($reservations), 409, 'Item order untuk reservasi sudah berubah.');
        $orders = $items->pluck('sales_order_id')->unique()->sort()->mapWithKeys(function (int $id): array {
            return [$id => $this->documents->lock('sales_orders', $id)];
        });

        $items = $items->map(function ($selected) use ($orders, $productId, $reservations): object {
            $item = $this->documents->lock('sales_order_items', $selected->id);
            $order = $orders->get($item->sales_order_id);
            if (! $order || ! in_array($order->status, self::OPEN_ORDER_STATES, true) || $item->product_id !== $productId
                || $reservations[$item->id] > $item->quantity - $item->net_delivered - $item->in_transit) {
                throw ValidationException::withMessages(['reservations' => 'Reservasi harus dialokasikan ke item produk yang sama pada order aktif, sesuai sisa yang belum dikirim.']);
            }

            return $item;
        });
        foreach ($items->groupBy('sales_order_id') as $orderId => $orderItems) {
            $this->legacy->ensureCanShip($orderId, $orderItems->map(fn ($item): array => [
                'sales_order_item_id' => $item->id, 'quantity' => $reservations[$item->id],
            ])->all());
        }

        return $items;
    }

    private function inspect(object $variant, bool $locking = false): array
    {
        $row = ['variant_id' => $variant->variant_id, 'product_id' => $variant->product_id,
            'sku' => $variant->sku, 'name' => $variant->name,
            'quantity' => null, 'free' => null, 'value' => null, 'status' => 'blocked', 'reason' => null];
        try {
            $fields = $this->imports->decode($variant->encrypted_payload);
            $row['quantity'] = $this->whole($fields['Kuantitas Di Tangan'] ?? null);
            $row['free'] = $this->whole($fields['Free To Use Quantity'] ?? null);
            $row['value'] = $this->whole($fields['Nilai Total'] ?? null);
        } catch (Throwable) {
            $row['reason'] = 'Angka stok impor tidak valid atau belum lengkap.';

            return $row;
        }
        if ($this->openingExists($variant->variant_id, $locking)) {
            $row['status'] = 'active';
        } elseif ($row['quantity'] < 0 || $row['free'] < 0 || $row['value'] < 0 || $row['value'] > 1_000_000_000_000_000
            || $row['free'] > $row['quantity'] || ($row['quantity'] === 0 && $row['value'] > 0)) {
            $row['reason'] = 'Kuantitas atau nilai stok impor tidak konsisten.';
        } elseif (! $this->unmoved($variant->product_id, $locking)) {
            $row['reason'] = 'Produk sudah punya mutasi atau reservasi di sistem.';
        } elseif ($row['free'] !== $row['quantity']) {
            $row['status'] = 'reserved';
            $row['reason'] = 'Cocokkan selisih dengan order yang memegang reservasi.';
        } elseif ($row['quantity'] === 0) {
            $row['status'] = 'zero';
        } else {
            $row['status'] = 'ready';
        }

        return $row;
    }

    private function whole(?string $raw): int
    {
        if ($raw === null || trim($raw) === '') {
            throw new \InvalidArgumentException('Angka kosong.');
        }

        return BigDecimal::of(trim($raw))->toScale(0)->toInt();
    }

    private function openingExists(int $variantId, bool $locking): bool
    {
        return DB::table('stock_movements')->where([
            'source_type' => 'odoo_history_records', 'source_id' => $variantId, 'event' => 'opening_import',
        ])->when($locking, fn ($query) => $query->lockForUpdate())->first(['id']) !== null;
    }

    private function unmoved(int $productId, bool $locking): bool
    {
        $balances = DB::table('stock_balances')->where('product_id', $productId)->select('id');

        return DB::table('stock_movements')->whereIn('stock_balance_id', $balances)
            ->when($locking, fn ($query) => $query->lockForUpdate())->first(['id']) === null
            && DB::table('stock_reservations')->whereIn('stock_balance_id', $balances)
                ->where(fn ($query) => $query->where('held', '>', 0)->orWhere('issued', '>', 0))
                ->when($locking, fn ($query) => $query->lockForUpdate())->first(['id']) === null
            && DB::table('stock_balances')->where('product_id', $productId)
                ->where(fn ($query) => $query->where('on_hand', '>', 0)->orWhere('reserved', '>', 0)->orWhere('value', '>', 0))
                ->when($locking, fn ($query) => $query->lockForUpdate())->first(['id']) === null;
    }
}
