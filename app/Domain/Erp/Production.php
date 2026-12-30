<?php

namespace App\Domain\Erp;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class Production
{
    public function __construct(
        private Documents $documents,
        private Stock $stock,
        private Ledger $ledger,
        private Sales $sales,
        private Audit $audit,
        private OdooFulfillment $legacy,
    ) {}

    /** @param array<int, int> $itemIds */
    private function plannedTargets(array $itemIds, ?int $exceptWorkId = null): Collection
    {
        return DB::table('work_orders')->whereIn('sales_order_item_id', $itemIds)
            ->when($exceptWorkId !== null, fn ($query) => $query->where('id', '!=', $exceptWorkId))
            ->groupBy('sales_order_item_id')
            ->selectRaw("sales_order_item_id, SUM(CASE WHEN status = 'ready' THEN good ELSE target_quantity END) as planned")
            ->pluck('planned', 'sales_order_item_id');
    }

    public function remainingTargets(int $orderId, ?int $exceptWorkId = null): Collection
    {
        $items = DB::table('sales_order_items')->where('sales_order_id', $orderId)->get(['id', 'quantity']);
        $planned = $this->plannedTargets($items->pluck('id')->all(), $exceptWorkId);
        $historical = $this->legacy->report($orderId);
        $plannedByProduct = [];
        foreach ($historical['items'] ?? [] as $itemId => $history) {
            if ($history['product_key'] !== null) {
                $key = $history['product_key'];
                $plannedByProduct[$key] = ($plannedByProduct[$key] ?? 0) + $planned->get($itemId, 0);
            }
        }

        return $items->mapWithKeys(function ($item) use ($planned, $historical, $plannedByProduct): array {
            $remaining = $item->quantity - $planned->get($item->id, 0);
            if ($historical !== null) {
                $history = $historical['items'][$item->id];
                $available = ($history['ordered'] ?? 0) - ($history['shipped'] ?? 0)
                    - max($history['erp_sent'], $plannedByProduct[$history['product_key']] ?? 0);
                $remaining = min($remaining, $available);
            }

            return [$item->id => max(0, $remaining)];
        });
    }

    public static function supportsDesignChoice(): bool
    {
        return Schema::hasColumn('work_orders', 'requires_design');
    }

    public function workTargets(int $orderId, Collection $items): Collection
    {
        $eligibleProducts = DB::table('products')->whereIn('id', $items->pluck('product_id'))
            ->whereIn('type', ['raw', 'consumable'])->pluck('id')->flip();

        return $this->remainingTargets($orderId)
            ->only($items->filter(fn ($item): bool => $eligibleProducts->has($item->product_id))->pluck('id')->all())->filter();
    }

    /** @param  bool  $replaceUntouched  An admin's own work order takes the place of untouched ones made on confirmation. */
    public function create(int $orderId, array $data, int $actor, ?string $designPath = null, bool $replaceUntouched = false): int
    {
        return DB::transaction(function () use ($orderId, $data, $actor, $designPath, $replaceUntouched): int {
            $order = $this->documents->lock('sales_orders', $orderId);
            abort_if(in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Order tidak terbuka untuk produksi.');
            $item = $this->documents->lock('sales_order_items', $data['sales_order_item_id']);
            abort_unless($item->sales_order_id === $orderId, 422, 'Item tidak termasuk order.');
            $type = DB::table('products')->where('id', $item->product_id)->value('type');
            abort_unless(in_array($type, ['raw', 'consumable'], true), 409, 'Pilih item dari bahan yang dikelola persediaannya.');
            $remaining = $this->remainingTargets($orderId)->get($item->id, 0);
            if ($data['target_quantity'] > $remaining && $replaceUntouched && self::untouchedItems([$item->id], true)) {
                $this->dropWork(collect([$item->id]), $actor);
                $remaining = $this->remainingTargets($orderId)->get($item->id, 0);
            }
            if ($data['target_quantity'] > $remaining) {
                throw ValidationException::withMessages([
                    'target_quantity' => $item->sku.' memiliki sisa target produksi '.number_format($remaining, 0, ',', '.').' pcs. Periksa work order yang sudah ada.',
                ]);
            }

            $hasDesignChoice = self::supportsDesignChoice();
            $defaultsToDesign = ! $hasDesignChoice || ! Stock::isLidSku($item->sku);
            $requires = (bool) ($data['requires_design'] ?? ($designPath !== null || $defaultsToDesign));
            abort_if(! $hasDesignChoice && ! $requires, 409, 'Jalankan migrasi pilihan desain sebelum membuat work order tanpa desain.');
            if (! $requires && $designPath !== null) {
                throw ValidationException::withMessages(['design' => 'Pilih Perlu desain untuk melampirkan file desain.']);
            }
            if ($hasDesignChoice) {
                $data['requires_design'] = $requires;
            } else {
                unset($data['requires_design']);
            }
            $id = $this->documents->create('work_orders', $data + [
                'number' => $this->documents->number('WO', Documents::today()), 'actor_id' => $actor,
                'status' => $requires ? 'waiting_design' : 'queued',
            ]);
            $this->audit->record($actor, 'production.create', 'work_orders', $id);
            if ($designPath !== null) {
                $this->upload($id, $designPath, $actor);
            }

            return $id;
        }, 5);
    }

    /**
     * A confirmed order goes straight to production: every item still without a work order gets one for its open
     * quantity. Lids are left out because they are sent from the warehouse. Returns how many work orders were made.
     */
    public function openForOrder(int $orderId, int $actor): int
    {
        $order = DB::table('sales_orders')->find($orderId, ['id', 'status', 'target_on']);
        if (! $order || in_array($order->status, ['draft', 'cancelled', 'selesai'], true)) {
            return 0;
        }
        $assignee = self::defaultAssignee($actor);
        if ($assignee === null) {
            return 0;
        }
        $remaining = $this->remainingTargets($orderId);
        $made = 0;
        $items = DB::table('sales_order_items as item')->join('products as product', 'product.id', '=', 'item.product_id')
            ->where('item.sales_order_id', $orderId)->whereIn('product.type', ['raw', 'consumable'])
            ->whereNotExists(fn ($work) => $work->from('work_orders')->whereColumn('sales_order_item_id', 'item.id'))
            ->orderBy('item.id')->get(['item.id', 'item.sku', 'item.quantity', 'item.net_delivered', 'item.in_transit']);
        foreach ($items as $item) {
            // Nothing is made for what already left the warehouse.
            $quantity = min((int) $remaining->get($item->id, 0), $item->quantity - $item->net_delivered - $item->in_transit);
            if ($quantity < 1 || Stock::isLidSku((string) $item->sku)) {
                continue;
            }
            $this->create($orderId, [
                'sales_order_item_id' => $item->id, 'target_quantity' => $quantity, 'assigned_to' => $assignee,
                'target_on' => $order->target_on,
            ], $actor);
            $made++;
        }

        return $made;
    }

    /**
     * A work order nobody has touched yet: not tapped, not started, no design, no material and no cost. Such work
     * orders were made automatically on confirmation and may be replaced or dropped, for example when the goods go
     * straight from the warehouse.
     *
     * @param  Collection<int, int>|array<int, int>  $itemIds
     */
    public static function untouchedItems(Collection|array $itemIds, bool $locking = false): bool
    {
        $works = DB::table('work_orders')->whereIn('sales_order_item_id', $itemIds)
            ->when($locking, fn ($query) => $query->lockForUpdate())->get(['id', 'status', 'started_at', 'issued', 'good', 'stage']);
        $ids = $works->pluck('id');

        return $works->every(fn ($work): bool => in_array($work->status, ['waiting_design', 'queued'], true)
            && $work->started_at === null && (int) $work->issued === 0 && (int) $work->good === 0
            && in_array($work->stage ?? null, [null, 'antrean'], true))
            && ($ids->isEmpty() || (! DB::table('design_versions')->whereIn('work_order_id', $ids)->exists()
                && ! DB::table('work_materials')->whereIn('work_order_id', $ids)->where(fn ($query) => $query->where('issued', '>', 0)->orWhere('returned', '>', 0))->exists()
                && ! DB::table('material_issues')->whereIn('work_order_id', $ids)->exists()
                && ! DB::table('production_cost_entries')->whereIn('work_order_id', $ids)->exists()));
    }

    public function untouchedForOrder(int $orderId): bool
    {
        return self::untouchedItems(DB::table('sales_order_items')->where('sales_order_id', $orderId)->pluck('id'));
    }

    /** Remove untouched work orders of an order whose items are being revised; they are made again afterwards. */
    public function clearUntouched(int $orderId, int $actor): void
    {
        abort_unless($this->untouchedForOrder($orderId), 409, 'Work order order ini sudah berjalan.');
        $this->dropWork(DB::table('sales_order_items')->where('sales_order_id', $orderId)->pluck('id'), $actor);
    }

    /** Drop the untouched work orders of one order line; false when work on it has already begun. */
    public function dropUntouchedForItem(int $itemId, int $actor): bool
    {
        if (! self::untouchedItems([$itemId], true)) {
            return false;
        }
        $this->dropWork(collect([$itemId]), $actor);

        return true;
    }

    /**
     * Goods for this line left straight from the warehouse: its untouched work orders go away, and only the quantity
     * still to send stays in production.
     */
    public function afterWarehouseShipment(int $itemId, int $actor): void
    {
        $item = DB::table('sales_order_items')->find($itemId, ['id', 'sales_order_id', 'quantity', 'net_delivered', 'in_transit']);
        if (! $item || ! DB::table('work_orders')->where('sales_order_item_id', $itemId)->exists() || ! $this->dropUntouchedForItem($itemId, $actor)) {
            return;
        }
        $left = min($item->quantity - $item->net_delivered - $item->in_transit,
            (int) $this->remainingTargets($item->sales_order_id)->get($itemId, 0));
        $assignee = self::defaultAssignee($actor);
        if ($left > 0 && $assignee !== null) {
            $this->create($item->sales_order_id, [
                'sales_order_item_id' => $itemId, 'target_quantity' => $left, 'assigned_to' => $assignee,
                'target_on' => DB::table('sales_orders')->where('id', $item->sales_order_id)->value('target_on'),
            ], $actor);
        }
    }

    /** @param  Collection<int, int>  $itemIds */
    private function dropWork(Collection $itemIds, int $actor): void
    {
        $works = DB::table('work_orders')->whereIn('sales_order_item_id', $itemIds)->get(['id', 'number']);
        DB::table('work_materials')->whereIn('work_order_id', $works->pluck('id'))->delete();
        foreach ($works as $work) {
            DB::table('work_orders')->where('id', $work->id)->delete();
            $this->audit->record($actor, 'production.delete', 'work_orders', $work->id, before: ['number' => $work->number]);
        }
    }

    /** Who a new work order is put on: the first production account, else an owner or admin. */
    public static function defaultAssignee(int $actor): ?int
    {
        $users = DB::table('users')->where('active', true);
        $production = (clone $users)->where('role', 'production')->orderBy('id')->value('id');
        if ($production !== null) {
            return (int) $production;
        }
        if ((clone $users)->where('id', $actor)->whereIn('role', ['owner', 'admin'])->exists()) {
            return $actor;
        }
        $fallback = (clone $users)->whereIn('role', ['owner', 'admin'])->orderByRaw("CASE role WHEN 'owner' THEN 0 ELSE 1 END")->orderBy('id')->value('id');

        return $fallback === null ? null : (int) $fallback;
    }

    public function updatePending(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $work, $item] = $this->lockContext($id);
            abort_unless(in_array($work->status, ['waiting_design', 'queued'], true) && $work->started_at === null,
                409, 'Hanya work order yang belum dimulai dapat diubah.');
            abort_if(in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Order tidak terbuka untuk produksi.');
            abort_if($data['target_quantity'] > $this->remainingTargets($order->id, $id)->get($item->id, 0),
                409, 'Target produksi melampaui sisa order.');
            $assignee = $this->documents->lock('users', $data['assigned_to']);
            abort_unless($assignee->active && in_array($assignee->role, ['owner', 'admin', 'production'], true), 409, 'Penanggung jawab tidak aktif.');
            if (array_key_exists('requires_design', $data)) {
                abort_unless(property_exists($work, 'requires_design'), 409, 'Jalankan migrasi pilihan desain sebelum mengubah mode desain.');
                $data['requires_design'] = (bool) $data['requires_design'];
                $data['status'] = $this->designCleared((object) ['id' => $id, 'requires_design' => $data['requires_design']])
                    ? 'queued' : 'waiting_design';
            }
            $this->documents->update('work_orders', $id, $data);
            $this->audit->record($actor, 'production.update', 'work_orders', $id,
                before: ['target_quantity' => $work->target_quantity, 'assigned_to' => $work->assigned_to],
                after: ['target_quantity' => $data['target_quantity'], 'assigned_to' => $data['assigned_to']]);
        }, 5);
    }

    public function deletePending(int $id, int $actor): array
    {
        return DB::transaction(function () use ($id, $actor): array {
            [, $work] = $this->lockContext($id);
            abort_unless(in_array($work->status, ['waiting_design', 'queued'], true) && $work->started_at === null,
                409, 'Hanya work order yang belum dimulai dapat dihapus.');
            abort_if(DB::table('material_issues')->where('work_order_id', $id)->exists()
                || DB::table('production_cost_entries')->where('work_order_id', $id)->exists(),
                409, 'Work order sudah memiliki transaksi produksi.');
            $materials = DB::table('work_materials')->where('work_order_id', $id)->get();
            abort_if($materials->contains(fn ($material): bool => $material->issued > 0 || $material->returned > 0)
                || DB::table('material_returns')->whereIn('work_material_id', $materials->pluck('id'))->exists(),
                409, 'Work order sudah memiliki mutasi bahan.');
            $paths = DB::table('design_versions')->where('work_order_id', $id)->pluck('file_path')->all();
            DB::table('design_versions')->where('work_order_id', $id)->delete();
            DB::table('work_materials')->where('work_order_id', $id)->delete();
            DB::table('work_orders')->where('id', $id)->delete();
            $this->audit->record($actor, 'production.delete', 'work_orders', $id, before: ['number' => $work->number]);

            return $paths;
        }, 5);
    }

    public function upload(int $id, string $path, int $actor): void
    {
        DB::transaction(function () use ($id, $path, $actor): void {
            $work = $this->documents->lock('work_orders', $id);
            abort_if($work->status === 'ready', 409, 'Produksi sudah lulus QC.');
            abort_unless($work->requires_design ?? true, 409, 'Aktifkan pilihan Perlu desain sebelum mengunggah file.');
            $version = (int) DB::table('design_versions')->where('work_order_id', $id)->max('version') + 1;
            $this->documents->create('design_versions', [
                'work_order_id' => $id, 'actor_id' => $actor, 'version' => $version, 'file_path' => $path, 'status' => 'pending',
            ]);
            $this->audit->record($actor, 'design.upload', 'work_orders', $id, after: ['version' => $version]);
        }, 5);
    }

    public function review(int $id, int $designId, string $status, string $evidence, int $actor): void
    {
        DB::transaction(function () use ($id, $designId, $status, $evidence, $actor): void {
            $work = $this->documents->lock('work_orders', $id);
            abort_if($work->status === 'ready', 409, 'Produksi sudah lulus QC.');
            abort_unless($work->requires_design ?? true, 409, 'Work order ini menggunakan pilihan Tanpa desain.');
            $design = $this->latestDesign($id);
            abort_unless($design && $design->id === $designId, 409, 'Versi desain yang ditinjau sudah berubah.');
            if ($design->status === $status) {
                return;
            }
            abort_unless($design->status === 'pending', 409, 'Unggah revisi untuk membuat keputusan desain baru.');
            $this->documents->update('design_versions', $designId, [
                'status' => $status, 'reviewed_by' => $actor, 'reviewed_at' => now(), 'review_evidence' => $evidence,
            ]);
            if (! $work->started_at) {
                $this->documents->update('work_orders', $id, ['status' => $status === 'approved' ? 'queued' : 'waiting_design']);
            }
            $this->audit->record($actor, 'design.'.$status, 'work_orders', $id, after: ['version' => $design->version]);
        }, 5);
    }

    public function start(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            [$order, $work, $item] = $this->lockContext($id);
            if ($work->status === 'in_progress') {
                return;
            }
            abort_unless($work->status === 'queued' && $this->designCleared($work), 409, 'Desain terbaru harus disetujui jika work order memerlukan desain.');
            $this->legacy->ensureCanShip($order->id, [['sales_order_item_id' => $item->id, 'quantity' => $work->target_quantity]]);
            abort_if(Stock::isLidSku($item->sku) && $work->target_quantity > $item->quantity - $item->net_delivered - $item->in_transit,
                409, 'Target work order LID melebihi sisa pengiriman. Periksa stok yang sudah diberangkatkan dari gudang.');
            $this->documents->update('work_orders', $id, ['status' => 'in_progress', 'started_at' => now()]);
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'production.start', 'work_orders', $id);
        }, 5);
    }

    public function issue(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $work, $item] = $this->lockContext($id);
            $existing = DB::table('material_issues')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->work_order_id === $id && $existing->quantity === (int) $data['quantity'] && ($existing->product_id ?? $item->product_id) === (int) ($data['product_id'] ?? $item->product_id), 409, 'Kunci pengeluaran bahan sudah digunakan.');

                return;
            }
            abort_unless($work->status === 'in_progress' && $this->designCleared($work), 409, 'Produksi harus aktif dan persyaratan desain harus terpenuhi.');
            $product = (int) ($data['product_id'] ?? $item->product_id);
            $isMain = $product === $item->product_id;
            $material = $isMain ? null : DB::table('work_materials')->where(['work_order_id' => $id, 'product_id' => $product])->lockForUpdate()->first();
            abort_if(! $isMain && (! $material || $material->issued - $material->returned + $data['quantity'] > $material->planned), 409, 'Bahan tambahan belum direncanakan atau melampaui BOM.');
            $raw = $this->stock->balance($product, $this->stock->location('raw'));
            $reservation = $isMain ? DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->lockForUpdate()->first() : null;
            $use = min($reservation->held ?? 0, $data['quantity']);
            $issue = $this->documents->create('material_issues', array_replace($data, ['product_id' => $product, 'work_order_id' => $id, 'actor_id' => $actor]));
            $source = [
                'source_type' => 'material_issues', 'source_id' => $issue, 'source_line_id' => $item->id,
                'actor_id' => $actor, 'effective_on' => $data['issue_date'],
            ];
            $value = $this->stock->movement($raw->id, -(int) $data['quantity'], null, $use, $source + ['event' => 'material_out']);
            $wip = $this->stock->balance($product, $this->stock->location('wip'), $id);
            $this->stock->movement($wip->id, $data['quantity'], $value, 0, $source + ['event' => 'wip_in']);
            if ($reservation) {
                $this->documents->update('stock_reservations', $reservation->id, ['held' => $reservation->held - $use, 'issued' => $reservation->issued + $use]);
            }
            if ($value > 0) {
                $this->ledger->post('material_issues', $issue, 'issue', $data['issue_date'], $actor, [
                    [$this->ledger->account('wip'), $value], [$this->ledger->account('inventory'), -$value],
                ]);
            }
            if ($material) {
                $this->documents->update('work_materials', $material->id, ['issued' => $material->issued + $data['quantity']]);
            } else {
                $this->documents->update('work_orders', $id, ['issued' => $work->issued + $data['quantity']]);
            }
            $this->audit->record($actor, 'production.issue', 'work_orders', $id, after: ['quantity' => $data['quantity']]);
        }, 5);
    }

    public function planMaterial(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [, $work, $item] = $this->lockContext($id);
            $product = DB::table('products')->find($data['product_id']);
            abort_unless($work->status !== 'ready' && $product?->active && $product->id !== $item->product_id
                && in_array($product->type, ['raw', 'consumable'], true), 409, 'Bahan tambahan tidak dapat ditambahkan.');
            $key = ['work_order_id' => $id, 'product_id' => $product->id];
            $before = DB::table('work_materials')->where($key)->first();
            abort_if($before && $data['planned'] < $before->issued - $before->returned, 409, 'Rencana bahan di bawah pemakaian.');
            if ($before) {
                $this->documents->update('work_materials', $before->id, ['planned' => $data['planned']]);
            } else {
                $this->documents->create('work_materials', $key + ['planned' => $data['planned']]);
            }
            $this->audit->record($actor, 'production.plan_material', 'work_orders', $id, after: $data);
        }, 5);
    }

    public function returnMaterial(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [, $work] = $this->lockContext($id);
            $existing = DB::table('material_returns')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->work_material_id === (int) $data['work_material_id'], 409, 'Kunci retur bahan telah digunakan.');

                return;
            }
            $material = $this->documents->lock('work_materials', $data['work_material_id']);
            $lastIssue = DB::table('material_issues')->where(['work_order_id' => $id, 'product_id' => $material->product_id])->max('issue_date');
            abort_unless($work->status === 'in_progress' && $material->work_order_id === $id && $data['returned_on'] >= $lastIssue
                && $data['quantity'] <= $material->issued - $material->returned, 409, 'Sisa bahan WIP atau tanggal retur tidak valid.');
            $return = $this->documents->create('material_returns', $data + ['actor_id' => $actor]);
            $source = [
                'source_type' => 'material_returns', 'source_id' => $return, 'source_line_id' => $material->id,
                'effective_on' => $data['returned_on'], 'actor_id' => $actor,
            ];
            $raw = $this->stock->balance($material->product_id, $this->stock->location('raw'));
            $wip = $this->stock->balance($material->product_id, $this->stock->location('wip'), $id);
            $cost = $this->stock->movement($wip->id, -(int) $data['quantity'], null, 0, $source + ['event' => 'material_return_out']);
            $this->stock->movement($raw->id, $data['quantity'], $cost, 0, $source + ['event' => 'material_return_in']);
            if ($cost > 0) {
                $this->ledger->post('material_returns', $return, 'return', $data['returned_on'], $actor, [
                    [$this->ledger->account('inventory'), $cost], [$this->ledger->account('wip'), -$cost],
                ]);
            }
            $this->documents->update('work_materials', $material->id, ['returned' => $material->returned + $data['quantity']]);
            $this->audit->record($actor, 'production.return_material', 'work_orders', $id, after: ['quantity' => $data['quantity']]);
        }, 5);
    }

    public function allocateExpense(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [, $work] = $this->lockContext($id);
            $expense = $this->documents->lock('expenses', $data['expense_id']);
            $existing = DB::table('production_cost_entries')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->work_order_id === $id && $existing->expense_id === $expense->id, 409, 'Kunci alokasi biaya telah digunakan.');

                return;
            }
            $allocated = DB::table('production_cost_entries')->where('expense_id', $expense->id)->sum('amount');
            abort_unless($work->status === 'in_progress' && in_array($expense->status, ['payable', 'paid'], true)
                && $data['allocated_on'] >= $expense->expense_on && $allocated + $data['amount'] <= $expense->amount,
                409, 'Biaya harus sudah diposting dan masih mempunyai sisa alokasi.');
            $entry = $this->documents->create('production_cost_entries', $data + ['work_order_id' => $id, 'actor_id' => $actor]);
            $this->ledger->post('production_cost_entries', $entry, 'allocate', $data['allocated_on'], $actor, [
                [$this->ledger->account('wip'), (int) $data['amount']],
                [$this->ledger->account('operating_expense'), -(int) $data['amount']],
            ], reason: $data['reason']);
            $this->audit->record($actor, 'production.allocate_cost', 'work_orders', $id, after: ['allocation_id' => $entry]);
        }, 5);
    }

    public function complete(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [$order, $work, $item] = $this->lockContext($id);
            if ($work->status === 'ready') {
                return;
            }
            abort_unless($work->status === 'in_progress' && $this->designCleared($work), 409, 'Produksi atau desain belum siap untuk QC.');
            abort_unless($work->issued > 0 && $work->issued === $data['good'] + $data['rejected']
                && $data['good'] <= $work->target_quantity && $data['abnormal_rejected'] <= $data['rejected'], 409, 'Rekonsiliasi jumlah input, hasil baik, dan reject sebelum menyelesaikan QC.');
            $lastIssue = DB::table('material_issues')->where('work_order_id', $id)->max('issue_date');
            $lastReturn = DB::table('material_returns as returns')->join('work_materials as material', 'material.id', '=', 'returns.work_material_id')
                ->where('material.work_order_id', $id)->max('returns.returned_on');
            $lastAllocation = DB::table('production_cost_entries')->where('work_order_id', $id)->max('allocated_on');
            abort_if($data['completed_on'] < max($lastIssue, $lastReturn, $lastAllocation), 409, 'Tanggal QC mendahului pemakaian atau alokasi biaya.');

            $source = [
                'source_type' => 'work_orders', 'source_id' => $id, 'source_line_id' => $item->id,
                'actor_id' => $actor, 'effective_on' => $data['completed_on'],
            ];
            $wip = $this->stock->balance($item->product_id, $this->stock->location('wip'), $id);
            $value = $this->stock->movement($wip->id, -$work->issued, null, 0, $source + ['event' => 'wip_out']);
            foreach (DB::table('work_materials')->where('work_order_id', $id)->orderBy('product_id')->get() as $material) {
                $consumed = $material->issued - $material->returned;
                if ($consumed > 0) {
                    $otherWip = $this->stock->balance($material->product_id, $this->stock->location('wip'), $id);
                    $value += $this->stock->movement($otherWip->id, -$consumed, null, 0,
                        array_replace($source, ['source_line_id' => $material->id, 'event' => 'consumable_used']));
                }
            }
            $value += DB::table('production_cost_entries')->where('work_order_id', $id)->sum('amount');
            $reject = $data['good'] > 0 ? Ledger::portion($value, $data['abnormal_rejected'], $work->issued) : $value;
            $finishedValue = $value - $reject;
            if ($data['good']) {
                $finished = $this->stock->balance($item->product_id, $this->stock->location('finished'), $item->id);
                $this->stock->movement($finished->id, $data['good'], $finishedValue, 0, $source + ['event' => 'finished_in']);
            }
            if ($data['rejected']) {
                $quarantine = $this->stock->balance($item->product_id, $this->stock->location('quarantine'), $item->id);
                $this->stock->movement($quarantine->id, $data['rejected'], 0, 0, $source + ['event' => 'reject']);
            }
            if ($value > 0) {
                $this->ledger->post('work_orders', $id, 'complete', $data['completed_on'], $actor, [
                    [$this->ledger->account('finished'), $finishedValue], [$this->ledger->account('reject'), $reject],
                    [$this->ledger->account('wip'), -$value],
                ]);
            }
            $this->documents->update('work_orders', $id, [
                'status' => 'ready', 'completed_at' => now(), 'good' => $data['good'], 'rejected' => $data['rejected'],
                'abnormal_rejected' => $data['abnormal_rejected'], 'qc_notes' => $data['qc_notes'] ?? null,
            ]);
            $this->sales->refreshFulfillment($order->id);
            $this->audit->record($actor, 'production.complete', 'work_orders', $id, after: ['good' => $data['good'], 'rejected' => $data['rejected']]);
        }, 5);
    }

    /**
     * The usual case in one step: start the work if needed, take the main material for good + reject from stock, and post
     * the QC result.
     *
     * @param  array{good: int, rejected: int, completed_on: string, qc_notes?: ?string}  $data
     */
    public function finish(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            [, $work, $item] = $this->lockContext($id);
            if ($work->status === 'ready') {
                return;
            }
            if ($work->status === 'queued') {
                $this->start($id, $actor);
                $work = $this->documents->lock('work_orders', $id);
            }
            $used = $data['good'] + $data['rejected'];
            if ($data['good'] > $work->target_quantity) {
                throw ValidationException::withMessages(['good' => 'Hasil baik tidak bisa lebih dari target '.number_format($work->target_quantity, 0, ',', '.').' pcs.']);
            }
            if ($used < $work->issued) {
                throw ValidationException::withMessages(['good' => 'Bahan yang sudah diambil '.number_format($work->issued, 0, ',', '.').' pcs. Hasil baik ditambah reject harus sama dengan jumlah itu.']);
            }
            $needed = $used - (int) $work->issued;
            if ($needed > 0) {
                $raw = $this->stock->balance($item->product_id, $this->stock->location('raw'));
                $held = (int) (DB::table('stock_reservations')->where('sales_order_item_id', $item->id)->value('held') ?? 0);
                $free = $raw->on_hand - $raw->reserved + min($held, $needed);
                if ($needed > $free) {
                    throw ValidationException::withMessages(['good' => 'Stok '.$item->name.' di gudang tinggal '.number_format(max(0, $free), 0, ',', '.')
                        .' pcs, padahal butuh '.number_format($needed, 0, ',', '.').' pcs. Tambah stoknya dulu di Produk & stok.']);
                }
                $this->issue($id, ['request_key' => (string) Str::uuid(), 'quantity' => $needed, 'issue_date' => $data['completed_on']], $actor);
            }
            $this->complete($id, [
                'good' => $data['good'], 'rejected' => $data['rejected'], 'abnormal_rejected' => 0,
                'completed_on' => $data['completed_on'], 'qc_notes' => $data['qc_notes'] ?? null,
            ], $actor);
        }, 5);
    }

    public function latestDesign(int $id): ?stdClass
    {
        return DB::table('design_versions')->where('work_order_id', $id)->latest('version')->first();
    }

    private function designCleared(stdClass $work): bool
    {
        return ! ($work->requires_design ?? true) || $this->latestDesign($work->id)?->status === 'approved';
    }

    private function lockContext(int $id): array
    {
        $context = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->where('work.id', $id)->first(['item.id as item_id', 'item.sales_order_id']);
        abort_unless($context, 404);

        return [
            $this->documents->lock('sales_orders', $context->sales_order_id),
            $this->documents->lock('work_orders', $id),
            $this->documents->lock('sales_order_items', $context->item_id),
        ];
    }
}
