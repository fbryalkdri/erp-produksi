<?php

namespace App\Domain\Erp;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class Purchasing
{
    /**
     * Stages of operational spending as the user sees them.
     *
     * @var array<string, string>
     */
    public const STAGES = ['dipesan' => 'Dipesan', 'dikirim' => 'Dikirim', 'selesai' => 'Selesai'];

    /**
     * Purchase order statuses behind each stage.
     *
     * @var array<string, list<string>>
     */
    public const STAGE_STATUSES = ['dipesan' => ['draft', 'ordered', 'partial_received'], 'dikirim' => ['shipped'], 'selesai' => ['received']];

    public function __construct(private Documents $documents, private Ledger $ledger, private Stock $stock, private Audit $audit) {}

    /**
     * Whether goods still on the way have passed the day they were expected to arrive.
     */
    public static function isLate(object $order): bool
    {
        return ($order->expected_on ?? null) !== null && in_array($order->status, ['ordered', 'shipped', 'partial_received'], true)
            && $order->expected_on < Documents::today();
    }

    public static function stage(string $status): string
    {
        foreach (self::STAGE_STATUSES as $stage => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $stage;
            }
        }

        return $status;
    }

    public function createOrder(array $data, int $actor): int
    {
        return $this->insertOrder($data, $actor, fn (): string => $this->documents->number('PO', $data['order_date']), 'draft');
    }

    /**
     * Record operational spending on cup and lid stock: numbered P0001, P0002, … and ordered from the supplier at once.
     */
    public function createSpending(array $data, int $actor): int
    {
        return $this->insertOrder($data, $actor, fn (): string => $this->documents->serial('P', 5), 'ordered');
    }

    /**
     * Order the same goods from the same supplier again, bought by the given user today.
     */
    public function repeatSpending(int $id, int $actor): int
    {
        $order = DB::table('purchase_orders')->find($id);
        abort_unless($order, 404);
        $items = DB::table('purchase_order_items')->where('purchase_order_id', $id)->orderBy('id')
            ->get(['product_id', 'description', 'unit', 'units', 'unit_price', 'discount'])
            ->map(fn (object $line): array => (array) $line)->all();
        abort_if($items === [], 409, 'Biaya '.$order->number.' adalah data lama tanpa rincian barang, jadi tidak bisa di-repeat.');

        return $this->createSpending([
            'vendor_id' => $order->vendor_id, 'warehouse_id' => $order->warehouse_id, 'buyer_id' => $actor,
            'order_date' => Documents::today(), 'notes' => $order->notes, 'items' => $items,
        ], $actor);
    }

    public function markShipped(int $id, string $date, int $actor): void
    {
        DB::transaction(function () use ($id, $date, $actor): void {
            $order = $this->documents->lock('purchase_orders', $id);
            if ($order->status === 'shipped') {
                return;
            }
            abort_unless(in_array($order->status, ['ordered', 'partial_received'], true), 409, 'Hanya biaya operasional yang masih dipesan yang bisa ditandai dikirim.');
            $this->documents->update('purchase_orders', $id, ['status' => 'shipped', 'shipped_on' => $date]);
            $this->audit->record($actor, 'purchase.ship', 'purchase_orders', $id, ['status' => $order->status], ['status' => 'shipped']);
        }, 5);
    }

    /**
     * Finish the spending: every item still outstanding is received into stock and billed as one supplier bill, which then
     * waits on the Tagihan page to be paid. Returns the new bill id, or null when everything was already billed.
     */
    public function complete(int $id, string $date, int $actor): ?int
    {
        return DB::transaction(function () use ($id, $date, $actor): ?int {
            $order = $this->documents->lock('purchase_orders', $id);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received', 'received'], true), 409, 'Biaya operasional ini tidak bisa diselesaikan.');
            foreach (DB::table('goods_receipts')->where(['purchase_order_id' => $id, 'status' => 'draft'])->orderBy('id')->pluck('id') as $draft) {
                $this->postReceipt($draft, $actor);
            }
            $items = DB::table('purchase_order_items')->where('purchase_order_id', $id)->orderBy('id')->get();
            $outstanding = $items->filter(fn (object $item): bool => $item->quantity > $item->received);
            if ($outstanding->isNotEmpty()) {
                $receipt = $this->createReceipt($id, [
                    'request_key' => (string) Str::uuid(), 'receipt_date' => $date,
                    'items' => $outstanding->map(fn (object $item): array => [
                        'purchase_order_item_id' => $item->id, 'good' => $item->quantity - $item->received, 'damaged' => 0,
                    ])->values()->all(),
                ], $actor);
                $this->postReceipt($receipt, $actor);
            }
            foreach (DB::table('supplier_bills')->where(['purchase_order_id' => $id, 'status' => 'draft'])->orderBy('id')->pluck('id') as $draft) {
                $this->postBill($draft, $actor);
            }
            $unbilled = DB::table('purchase_order_items')->where('purchase_order_id', $id)->whereColumn('billed', '<', 'quantity')->orderBy('id')->get();
            $bill = null;
            if ($unbilled->isNotEmpty()) {
                $reference = $order->number;
                $suffix = 1;
                while (DB::table('supplier_bills')->where(['vendor_id' => $order->vendor_id, 'vendor_reference' => $reference])->exists()) {
                    $reference = $order->number.'-'.++$suffix;
                }
                $bill = $this->createBill($id, [
                    'vendor_reference' => $reference, 'issue_date' => $date, 'due_date' => $date,
                    'items' => $unbilled->map(fn (object $item): array => [
                        'purchase_order_item_id' => $item->id, 'quantity' => $item->quantity - $item->billed,
                    ])->values()->all(),
                ], $actor);
                $this->postBill($bill, $actor);
            }
            $this->audit->record($actor, 'purchase.complete', 'purchase_orders', $id, ['status' => $order->status], ['status' => 'received']);

            return $bill;
        }, 5);
    }

    private function insertOrder(array $data, int $actor, callable $number, string $status): int
    {
        return DB::transaction(function () use ($data, $actor, $number, $status): int {
            $vendor = $this->documents->lock('vendors', $data['vendor_id']);
            abort_unless($vendor->active, 409, 'Vendor nonaktif.');
            $lines = $this->documents->lines($data['items']);
            $products = DB::table('products')->whereIn('id', array_column($lines, 'product_id'))->pluck('type', 'id');
            abort_if($products->contains(fn (string $type): bool => ! in_array($type, ['raw', 'consumable'], true)), 422, 'PO persediaan hanya menerima bahan baku dan bahan habis pakai.');
            $total = array_sum(array_column($lines, 'total'));
            $id = $this->documents->create('purchase_orders', Arr::except($data, 'items') + [
                'number' => $number(), 'actor_id' => $actor, 'status' => $status, 'total' => $total,
            ]);
            DB::table('purchase_order_items')->insert(array_map(fn (array $line): array => ['purchase_order_id' => $id] + $line, $lines));
            $this->audit->record($actor, 'purchase.create', 'purchase_orders', $id, after: ['total' => $total]);

            return $id;
        }, 5);
    }

    /**
     * Whether the record can still be changed or deleted: old history at any time, anything else until goods or a bill exist.
     */
    public static function editable(object $order): bool
    {
        if ($order->is_history ?? false) {
            return true;
        }

        return in_array($order->status, ['draft', 'ordered', 'shipped'], true)
            && ! DB::table('goods_receipts')->where('purchase_order_id', $order->id)->exists()
            && ! DB::table('supplier_bills')->where('purchase_order_id', $order->id)->exists();
    }

    /**
     * Change date, vendor, buyer, notes and items. Old history may have no items, and then keeps the total typed in; it
     * never moves stock either way.
     */
    public function updateSpending(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $order = $this->documents->lock('purchase_orders', $id);
            abort_unless(self::editable($order), 409, 'Biaya ini sudah punya penerimaan barang atau tagihan, jadi tidak bisa diubah.');
            $vendor = $this->documents->lock('vendors', $data['vendor_id']);
            abort_unless($vendor->active || $vendor->id === $order->vendor_id, 409, 'Vendor nonaktif.');
            $existingProductIds = DB::table('purchase_order_items')->where('purchase_order_id', $id)->pluck('product_id')->all();
            $lines = ($data['items'] ?? []) === [] ? [] : $this->documents->lines($data['items'], $existingProductIds);
            abort_if($lines === [] && ! $order->is_history, 422, 'Isi minimal satu barang.');
            $products = DB::table('products')->whereIn('id', array_column($lines, 'product_id'))->pluck('type', 'id');
            abort_if($products->contains(fn (string $type): bool => ! in_array($type, ['raw', 'consumable'], true)), 422, 'Biaya operasional hanya menerima bahan baku dan bahan habis pakai.');
            $total = $lines === [] ? (int) ($data['total'] ?? $order->total) : array_sum(array_column($lines, 'total'));
            $values = Arr::only($data, ['vendor_id', 'warehouse_id', 'order_date', 'expected_on', 'notes']) + ['total' => $total];
            if (array_key_exists('buyer_id', $data)) {
                $values['buyer_id'] = $data['buyer_id'];
                if ($data['buyer_id'] !== null) {
                    $values['buyer_name'] = null;
                }
            }
            if ($order->status === 'draft' && str_starts_with($order->number, 'PO/') && $order->order_date !== $data['order_date']) {
                $values['number'] = $this->documents->number('PO', $data['order_date']);
            }
            DB::table('purchase_order_items')->where('purchase_order_id', $id)->delete();
            DB::table('purchase_order_items')->insert(array_map(fn (array $line): array => ['purchase_order_id' => $id] + $line, $lines));
            $this->documents->update('purchase_orders', $id, $values);
            $this->audit->record($actor, 'purchase.update', 'purchase_orders', $id,
                before: ['number' => $order->number, 'total' => $order->total, 'vendor_id' => $order->vendor_id, 'order_date' => $order->order_date],
                after: ['number' => $values['number'] ?? $order->number, 'total' => $total, 'vendor_id' => $data['vendor_id'], 'order_date' => $data['order_date']]);
        }, 5);
    }

    /**
     * Change only the buyer and notes, which do not touch stock or the ledger, on a record whose goods are already in.
     */
    public function updateSpendingDetails(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $order = $this->documents->lock('purchase_orders', $id);
            abort_if($order->status === 'cancelled', 409, 'Biaya yang dibatalkan tidak bisa diubah.');
            $values = ['notes' => $data['notes'] ?? null];
            if (($data['buyer_id'] ?? null) !== null) {
                $values += ['buyer_id' => $data['buyer_id'], 'buyer_name' => null];
            }
            $this->documents->update('purchase_orders', $id, $values);
            $this->audit->record($actor, 'purchase.update', 'purchase_orders', $id,
                before: ['buyer_id' => $order->buyer_id, 'notes' => $order->notes], after: $values);
        }, 5);
    }

    /**
     * Delete a spending record. A finished one is undone first: its goods leave stock again and its unpaid vendor bill is
     * reversed in the journal, so stock and the ledger stay balanced. Paid bills and returned goods must be undone by hand.
     */
    public function deleteSpending(int $id, int $actor): string
    {
        return DB::transaction(function () use ($id, $actor): string {
            $order = $this->documents->lock('purchase_orders', $id);
            abort_if(self::isBooked($order), 409, 'Biaya '.$order->number.' sudah masuk stok atau pembukuan, jadi tidak dihapus. Gunakan "Batalkan": stok dan jurnalnya dibalik, dokumennya tetap tersimpan.');
            $bills = DB::table('supplier_bills')->where('purchase_order_id', $id)->lockForUpdate()->get();
            foreach ($bills as $bill) {
                abort_if($bill->paid_amount > 0 || ($bill->credited_amount ?? 0) > 0
                    || DB::table('payment_allocations')->where('supplier_bill_id', $bill->id)->exists()
                    || DB::table('supplier_credit_allocations')->where('supplier_bill_id', $bill->id)->exists(),
                    409, 'Tagihan '.$bill->number.' sudah dibayar. Hapus pembayarannya dulu sebelum menghapus biaya ini.');
            }
            $receipts = DB::table('goods_receipts')->where('purchase_order_id', $id)->lockForUpdate()->get();
            abort_if(DB::table('purchase_returns')->whereIn('goods_receipt_item_id',
                DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $receipts->pluck('id'))->select('id'))->exists(),
                409, 'Sebagian barang biaya ini sudah diretur ke vendor, jadi tidak bisa dihapus.');
            $date = Documents::today();
            $reason = 'Biaya operasional '.$order->number.' dihapus.';
            foreach ($receipts->where('status', 'posted') as $receipt) {
                $this->undoReceipt($receipt, $order, $date, $actor, $reason);
            }
            foreach ($bills->where('status', 'posted') as $bill) {
                $this->ledger->reverse('supplier_bills', $bill->id, 'reversal', 'post', $date, $actor, $reason);
            }
            $billIds = $bills->pluck('id');
            DB::table('supplier_bill_items')->whereIn('supplier_bill_id', $billIds)->delete();
            DB::table('supplier_bill_account_lines')->whereIn('supplier_bill_id', $billIds)->delete();
            DB::table('supplier_bills')->whereIn('id', $billIds)->delete();
            DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $receipts->pluck('id'))->delete();
            DB::table('goods_receipts')->whereIn('id', $receipts->pluck('id'))->delete();
            DB::table('purchase_order_items')->where('purchase_order_id', $id)->delete();
            DB::table('purchase_orders')->where('id', $id)->delete();
            $this->audit->record($actor, 'purchase.delete', 'purchase_orders', $id,
                before: ['number' => $order->number, 'status' => $order->status, 'total' => $order->total, 'history' => (bool) ($order->is_history ?? false),
                    'receipts' => $receipts->pluck('number')->all(), 'bills' => $bills->pluck('number')->all()], reason: $reason);

            return $order->number;
        }, 5);
    }

    /**
     * Take received goods back out of stock at the value they came in with, and reverse the receipt's journal entry.
     */
    private function undoReceipt(object $receipt, object $order, string $date, int $actor, string $reason): void
    {
        $incoming = $this->stock->incomingLocation($order->warehouse_id);
        foreach (DB::table('stock_movements')->where(['source_type' => 'goods_receipts', 'source_id' => $receipt->id])
            ->whereIn('event', ['receipt', 'quarantine'])->orderBy('id')->get() as $movement) {
            $balance = DB::table('stock_balances')->where('id', $movement->stock_balance_id)->first();
            $left = (int) $movement->quantity;
            $parts = [];
            if ($incoming !== null && $balance->location_id === $incoming) {
                // Still waiting for confirmation, or already moved into the main stock by the confirmation.
                $take = min($left, (int) $balance->on_hand);
                if ($take > 0) {
                    $parts[] = [$balance, $take, $balance->on_hand === $take ? (int) $balance->value : Ledger::portion($balance->value, $take, $balance->on_hand)];
                    $left -= $take;
                }
                if ($left > 0) {
                    $balance = $this->stock->balance($balance->product_id, $this->stock->location('raw', $order->warehouse_id));
                }
            }
            if ($left > 0) {
                abort_if($balance->on_hand - $balance->reserved < $left, 409,
                    'Stok '.DB::table('products')->where('id', $balance->product_id)->value('name').' sudah terpakai, jadi biaya '.$order->number.' tidak bisa dibatalkan.');
                $parts[] = [$balance, $left, $balance->on_hand === $left ? (int) $balance->value
                    : min(Ledger::portion($movement->value, $left, $movement->quantity), (int) $balance->value)];
            }
            foreach ($parts as [$from, $pcs, $value]) {
                $this->stock->movement($from->id, -$pcs, -$value, 0, [
                    'actor_id' => $actor, 'source_type' => 'goods_receipts', 'source_id' => $receipt->id,
                    'source_line_id' => $movement->source_line_id, 'effective_on' => $date, 'event' => 'receipt_reversal',
                ]);
            }
        }
        if (DB::table('journal_entries')->where(['source_type' => 'goods_receipts', 'source_id' => $receipt->id, 'event' => 'receipt'])->exists()) {
            $this->ledger->reverse('goods_receipts', $receipt->id, 'reversal', 'receipt', $date, $actor, $reason);
        }
    }

    public function order(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $order = $this->documents->lock('purchase_orders', $id);
            if ($order->status === 'ordered') {
                return;
            }
            abort_unless($order->status === 'draft', 409, 'Hanya draft PO yang dapat dikonfirmasi.');
            $this->documents->update('purchase_orders', $id, ['status' => 'ordered']);
            $this->audit->record($actor, 'purchase.order', 'purchase_orders', $id, ['status' => 'draft'], ['status' => 'ordered']);
        }, 5);
    }

    /**
     * Whether a purchase already touched stock or the books (a posted receipt or bill), so it may only be
     * corrected by cancelling it with a reversal, never deleted. Records carried over from the old system never are.
     */
    public static function isBooked(object $order): bool
    {
        return ! ($order->is_history ?? false) && (
            DB::table('goods_receipts')->where('purchase_order_id', $order->id)->whereIn('status', ['posted', 'cancelled'])->exists()
            || DB::table('supplier_bills')->where('purchase_order_id', $order->id)->whereIn('status', ['posted', 'cancelled'])->exists());
    }

    /**
     * Cancel a purchase. One that already reached stock or the books is reversed rather than erased: its goods
     * leave stock at the value they came in with, its receipt and unpaid bill are reversed in the journal, and every
     * document stays on record marked cancelled. A paid bill must have its payment reversed first.
     */
    public function cancel(int $id, string $reason, int $actor): void
    {
        DB::transaction(function () use ($id, $reason, $actor): void {
            $order = $this->documents->lock('purchase_orders', $id);
            if ($order->status === 'cancelled') {
                return;
            }
            abort_if((bool) ($order->is_history ?? false), 409, 'Data lama dari sistem sebelumnya tidak dibatalkan; hapus bila salah.');
            $receipts = DB::table('goods_receipts')->where('purchase_order_id', $id)->lockForUpdate()->get();
            $bills = DB::table('supplier_bills')->where('purchase_order_id', $id)->lockForUpdate()->get();
            foreach ($bills as $bill) {
                abort_if($bill->paid_amount > 0 || ($bill->credited_amount ?? 0) > 0
                    || DB::table('payment_allocations')->where('supplier_bill_id', $bill->id)->exists()
                    || DB::table('supplier_credit_allocations')->where('supplier_bill_id', $bill->id)->exists(),
                    409, 'Tagihan '.$bill->number.' sudah dibayar. Batalkan pembayarannya dulu sebelum membatalkan biaya ini.');
            }
            abort_if(DB::table('purchase_returns')->whereIn('goods_receipt_item_id',
                DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $receipts->pluck('id'))->select('id'))->exists(),
                409, 'Sebagian barang biaya ini sudah diretur ke vendor, jadi tidak bisa dibatalkan.');
            $date = Documents::today();
            foreach ($receipts->where('status', 'posted') as $receipt) {
                $this->undoReceipt($receipt, $order, $date, $actor, $reason);
            }
            foreach ($bills->where('status', 'posted') as $bill) {
                $this->ledger->reverse('supplier_bills', $bill->id, 'reversal', 'post', $date, $actor, $reason);
            }
            DB::table('goods_receipts')->whereIn('id', $receipts->pluck('id'))->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('supplier_bills')->whereIn('id', $bills->pluck('id'))->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('purchase_order_items')->where('purchase_order_id', $id)->update(['received' => 0, 'billed' => 0]);
            $this->documents->update('purchase_orders', $id, ['status' => 'cancelled']);
            $this->audit->record($actor, 'purchase.cancel', 'purchase_orders', $id, ['status' => $order->status], ['status' => 'cancelled'], $reason);
        }, 5);
    }

    public function createReceipt(int $orderId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($orderId, $data, $actor): int {
            $order = $this->documents->lock('purchase_orders', $orderId);
            $existing = DB::table('goods_receipts')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->purchase_order_id === $orderId, 409, 'Kunci penerimaan sudah digunakan.');

                return $existing->id;
            }
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received'], true), 409, 'PO tidak memiliki penerimaan terbuka.');
            $id = $this->documents->create('goods_receipts', Arr::except($data, 'items') + [
                'number' => $this->documents->number('GR', $data['receipt_date']), 'purchase_order_id' => $orderId, 'actor_id' => $actor, 'status' => 'draft',
            ]);
            foreach ($data['items'] as $line) {
                $item = $this->purchaseLine($line['purchase_order_item_id'], $orderId);
                abort_if($item->quantity - $item->received < $line['good'] + $line['damaged'], 409, 'Penerimaan melampaui sisa PO.');
                DB::table('goods_receipt_items')->insert(['goods_receipt_id' => $id] + $line);
            }
            $this->audit->record($actor, 'receipt.create', 'goods_receipts', $id);

            return $id;
        }, 5);
    }

    public function deleteDraftReceipt(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $receipt = $this->documents->lock('goods_receipts', $id);
            abort_unless($receipt->status === 'draft', 409, 'Hanya draft penerimaan yang bisa dihapus.');
            DB::table('goods_receipt_items')->where('goods_receipt_id', $id)->delete();
            DB::table('goods_receipts')->where('id', $id)->delete();
            $this->audit->record($actor, 'receipt.delete', 'goods_receipts', $id, before: ['number' => $receipt->number, 'status' => $receipt->status]);
        }, 5);
    }

    public function updateDraftReceipt(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $receipt = $this->documents->lock('goods_receipts', $id);
            abort_unless($receipt->status === 'draft', 409, 'Hanya draft penerimaan yang dapat diubah.');
            $order = $this->documents->lock('purchase_orders', $receipt->purchase_order_id);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received'], true), 409, 'PO tidak memiliki penerimaan terbuka.');
            $lines = [];
            foreach ($data['items'] as $line) {
                $item = $this->purchaseLine($line['purchase_order_item_id'], $order->id);
                abort_if($item->quantity - $item->received < $line['good'] + $line['damaged'], 409, 'Penerimaan melampaui sisa PO.');
                if ($line['good'] + $line['damaged'] > 0) {
                    $lines[] = $line;
                }
            }
            abort_if($lines === [], 422, 'Masukkan jumlah yang datang.');
            DB::table('goods_receipt_items')->where('goods_receipt_id', $id)->delete();
            DB::table('goods_receipt_items')->insert(array_map(fn (array $line): array => ['goods_receipt_id' => $id] + $line, $lines));
            $values = ['receipt_date' => $data['receipt_date']];
            if ($receipt->receipt_date !== $data['receipt_date']) {
                $values['number'] = $this->documents->number('GR', $data['receipt_date']);
            }
            $this->documents->update('goods_receipts', $id, $values);
            $this->audit->record($actor, 'receipt.update', 'goods_receipts', $id,
                before: ['number' => $receipt->number, 'receipt_date' => $receipt->receipt_date],
                after: ['number' => $values['number'] ?? $receipt->number, 'receipt_date' => $data['receipt_date'], 'items' => count($lines)]);
        }, 5);
    }

    public function postReceipt(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $receipt = $this->documents->lock('goods_receipts', $id);
            if ($receipt->status === 'posted') {
                return;
            }
            $order = $this->documents->lock('purchase_orders', $receipt->purchase_order_id);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received'], true), 409, 'PO tidak memiliki penerimaan terbuka.');
            $raw = $this->stock->location('raw', $order->warehouse_id);
            // Good pcs wait for a confirmation before they count in the total stock.
            $incoming = $this->stock->incomingLocation($order->warehouse_id);
            $waiting = 0;
            $quarantine = $this->stock->location('quarantine', $order->warehouse_id);
            $totalCost = 0;
            $matched = 0;
            foreach (DB::table('goods_receipt_items as receipt')->join('purchase_order_items as item', 'item.id', '=', 'receipt.purchase_order_item_id')
                ->where('goods_receipt_id', $id)->orderBy('item.product_id')->orderBy('item.id')->get(['receipt.*']) as $receiptLine) {
                $item = $this->purchaseLine($receiptLine->purchase_order_item_id, $order->id);
                $received = $item->received + $receiptLine->good;
                abort_if($received + $receiptLine->damaged > $item->quantity, 409, 'Penerimaan melampaui sisa PO.');
                $cost = $this->rangeCost($item, $item->received, $received);
                $matched += $this->rangeCost($item, min($item->billed, $item->received), min($item->billed, $received));
                $totalCost += $cost;
                $source = [
                    'actor_id' => $actor, 'source_type' => 'goods_receipts', 'source_id' => $id,
                    'source_line_id' => $receiptLine->id, 'effective_on' => $receipt->receipt_date,
                ];
                if ($receiptLine->good > 0) {
                    $target = $incoming === null ? $this->stock->balance($item->product_id, $raw) : $this->stock->balance($item->product_id, $incoming, $id);
                    $this->stock->movement($target->id, $receiptLine->good, $cost, 0, $source + ['event' => 'receipt']);
                    $waiting += $incoming === null ? 0 : $receiptLine->good;
                    DB::table('purchase_order_items')->where('id', $item->id)->update(['received' => $received]);
                }
                if ($receiptLine->damaged > 0) {
                    $this->stock->movement($this->stock->balance($item->product_id, $quarantine)->id, $receiptLine->damaged, 0, 0, $source + ['event' => 'quarantine']);
                }
            }
            if ($totalCost > 0) {
                $this->ledger->post('goods_receipts', $id, 'receipt', $receipt->receipt_date, $actor, [
                    [$this->ledger->account('inventory'), $totalCost, null, $order->vendor_id],
                    [$this->ledger->account('purchase_clearing'), -$matched, null, $order->vendor_id],
                    [$this->ledger->account('grni'), -($totalCost - $matched), null, $order->vendor_id],
                ]);
            }
            $unreceived = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->whereColumn('received', '<', 'quantity')->exists();
            $someReceived = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->where('received', '>', 0)->exists();
            $status = $unreceived ? ($order->status === 'shipped' ? 'shipped' : ($someReceived ? 'partial_received' : 'ordered')) : 'received';
            $this->documents->update('purchase_orders', $order->id, ['status' => $status]);
            $this->documents->update('goods_receipts', $id, ['status' => 'posted']);
            $this->audit->record($actor, 'receipt.post', 'goods_receipts', $id);
            if ($waiting > 0) {
                DB::afterCommit(fn () => $this->notifyWaiting($order, $waiting, $actor));
            }
        }, 5);
    }

    /** Tell the people who manage stock that vendor goods are waiting for their confirmation. */
    private function notifyWaiting(object $order, int $pcs, int $actor): void
    {
        $users = DB::table('users')->where('active', true)->whereIn('role', ['owner', 'admin'])->where('id', '!=', $actor)->pluck('id')->all();
        $vendor = DB::table('vendors')->where('id', $order->vendor_id)->value('name');
        app(PushNotifications::class)->notify($users, 'Barang vendor menunggu konfirmasi',
            number_format($pcs, 0, ',', '.').' pcs dari '.($vendor ?: 'vendor').' ('.$order->number.') belum masuk stok. Periksa lalu konfirmasi.',
            route('master.index', 'products'));
    }

    public function createBill(int $orderId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($orderId, $data, $actor): int {
            $order = $this->documents->lock('purchase_orders', $orderId);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received', 'received'], true), 409, 'PO belum dapat ditagih.');
            $previous = DB::table('supplier_bills')->where(['vendor_id' => $order->vendor_id, 'vendor_reference' => $data['vendor_reference']])->first();
            if ($previous) {
                $previousLines = DB::table('supplier_bill_items')->where('supplier_bill_id', $previous->id)->pluck('quantity', 'purchase_order_item_id');
                $submitted = collect($data['items'])->mapWithKeys(fn (array $line): array => [$line['purchase_order_item_id'] => (int) $line['quantity']]);
                abort_unless($previous->purchase_order_id === $orderId && $previous->issue_date === $data['issue_date']
                    && $previous->due_date === $data['due_date'] && $previousLines->sortKeys()->all() === $submitted->sortKeys()->all(),
                    409, 'Referensi tagihan vendor sudah digunakan.');

                return $previous->id;
            }
            $total = 0;
            foreach ($data['items'] as $line) {
                $item = $this->purchaseLine($line['purchase_order_item_id'], $orderId);
                abort_if($item->billed + $line['quantity'] > $item->quantity, 409, 'Tagihan melampaui jumlah PO.');
                $total += $this->rangeCost($item, $item->billed, $item->billed + $line['quantity']);
            }
            $id = $this->documents->create('supplier_bills', Arr::except($data, 'items') + [
                'number' => $this->documents->billNumber($data['issue_date']), 'actor_id' => $actor, 'status' => 'draft',
                'purchase_order_id' => $orderId, 'vendor_id' => $order->vendor_id, 'total' => $total,
            ]);
            foreach ($data['items'] as $line) {
                DB::table('supplier_bill_items')->insert(['supplier_bill_id' => $id] + $line);
            }
            $this->audit->record($actor, 'bill.create', 'supplier_bills', $id);

            return $id;
        }, 5);
    }

    public function deleteDraftBill(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->status === 'draft', 409, 'Hanya draft tagihan yang bisa dihapus.');
            DB::table('supplier_bill_items')->where('supplier_bill_id', $id)->delete();
            DB::table('supplier_bills')->where('id', $id)->delete();
            $this->audit->record($actor, 'bill.delete', 'supplier_bills', $id, before: ['number' => $bill->number, 'status' => $bill->status]);
        }, 5);
    }

    public function updateDraftBill(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->status === 'draft', 409, 'Hanya draft tagihan yang dapat diubah.');
            $order = $this->documents->lock('purchase_orders', $bill->purchase_order_id);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received', 'received'], true), 409, 'PO tidak dapat ditagih.');
            abort_if(DB::table('supplier_bills')->where('vendor_id', $bill->vendor_id)
                ->where('vendor_reference', $data['vendor_reference'])->where('id', '!=', $id)->exists(), 409, 'Referensi tagihan vendor sudah digunakan.');
            $lines = [];
            $total = 0;
            foreach ($data['items'] as $line) {
                $item = $this->purchaseLine($line['purchase_order_item_id'], $order->id);
                abort_if($line['quantity'] > $item->quantity - $item->billed, 409, 'Tagihan melampaui sisa PO.');
                if ($line['quantity'] > 0) {
                    $total += $this->rangeCost($item, $item->billed, $item->billed + $line['quantity']);
                    $lines[] = $line;
                }
            }
            abort_if($lines === [], 422, 'Masukkan jumlah yang ditagih.');
            $values = Arr::only($data, ['vendor_reference', 'issue_date', 'due_date']) + ['total' => $total];
            if ($bill->issue_date !== $data['issue_date']) {
                $values['number'] = $this->documents->billNumber($data['issue_date']);
            }
            DB::table('supplier_bill_items')->where('supplier_bill_id', $id)->delete();
            DB::table('supplier_bill_items')->insert(array_map(fn (array $line): array => ['supplier_bill_id' => $id] + $line, $lines));
            $this->documents->update('supplier_bills', $id, $values);
            $this->audit->record($actor, 'bill.update', 'supplier_bills', $id,
                before: ['number' => $bill->number, 'total' => $bill->total],
                after: ['number' => $values['number'] ?? $bill->number, 'total' => $total]);
        }, 5);
    }

    public function postBill(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            if ($bill->status === 'posted') {
                return;
            }
            abort_unless($bill->status === 'draft', 409, 'Tagihan tidak dapat diposting.');
            $order = $this->documents->lock('purchase_orders', $bill->purchase_order_id);
            abort_unless(in_array($order->status, ['ordered', 'shipped', 'partial_received', 'received'], true), 409, 'PO tidak dapat ditagih.');
            $matched = 0;
            $cost = 0;
            foreach (DB::table('supplier_bill_items')->where('supplier_bill_id', $id)->orderBy('purchase_order_item_id')->get() as $line) {
                $item = $this->purchaseLine($line->purchase_order_item_id, $order->id);
                $billed = $item->billed + $line->quantity;
                abort_if($billed > $item->quantity, 409, 'Tagihan melampaui sisa PO.');
                $cost += $this->rangeCost($item, $item->billed, $billed);
                $matched += $this->rangeCost($item, min($item->billed, $item->received), min($billed, $item->received));
                DB::table('purchase_order_items')->where('id', $item->id)->update(['billed' => $billed]);
            }
            abort_if($cost !== $bill->total || $cost <= 0, 409, 'Nilai tagihan berubah atau bernilai nol.');
            $this->ledger->post('supplier_bills', $id, 'post', $bill->issue_date, $actor, [
                [$this->ledger->account('grni'), $matched, null, $bill->vendor_id],
                [$this->ledger->account('purchase_clearing'), $cost - $matched, null, $bill->vendor_id],
                [$this->ledger->account('ap'), -$cost, null, $bill->vendor_id],
            ]);
            $this->documents->update('supplier_bills', $id, ['status' => 'posted']);
            $this->audit->record($actor, 'bill.post', 'supplier_bills', $id);
        }, 5);
    }

    public function returnReceipt(int $receiptId, array $data, int $actor): void
    {
        DB::transaction(function () use ($receiptId, $data, $actor): void {
            $receipt = $this->documents->lock('goods_receipts', $receiptId);
            $order = $this->documents->lock('purchase_orders', $receipt->purchase_order_id);
            $saved = DB::table('purchase_returns')->where('request_key', $data['request_key'])->first();
            if ($saved) {
                abort_unless($saved->goods_receipt_item_id === (int) $data['goods_receipt_item_id'] && $saved->quantity === (int) $data['quantity'], 409, 'Kunci retur vendor sudah digunakan.');

                return;
            }
            $receiptLine = $this->documents->lock('goods_receipt_items', $data['goods_receipt_item_id']);
            $quantity = (int) $data['quantity'];
            abort_unless($receipt->status === 'posted' && $receiptLine->goods_receipt_id === $receiptId && $data['returned_on'] >= $receipt->receipt_date
                && $quantity <= $receiptLine->good - $receiptLine->returned_good, 409, 'Retur melebihi penerimaan atau tanggal tidak valid.');
            $item = $this->purchaseLine($receiptLine->purchase_order_item_id, $order->id);
            $received = $item->received - $quantity;
            $matchBefore = min($item->received, $item->billed);
            $matchAfter = min($received, $item->billed);
            $billed = $matchBefore - $matchAfter;
            $billedAfter = $item->billed - $billed;
            $credit = $this->rangeCost($item, $billedAfter, $item->billed);
            $expected = $this->rangeCost($item, $received, $item->received);
            $grni = $this->rangeCost($item, $matchBefore, $item->received) - $this->rangeCost($item, $matchAfter, $received);
            $clearing = $this->rangeCost($item, $matchAfter, $billedAfter) - $this->rangeCost($item, $matchBefore, $item->billed);
            $id = $this->documents->create('purchase_returns', $data + [
                'number' => $this->documents->number('PR', $data['returned_on']), 'actor_id' => $actor,
            ]);
            // Goods not confirmed yet go back from the waiting area; confirmed goods from the main stock.
            $incoming = $this->stock->incomingLocation($order->warehouse_id);
            $waiting = $incoming === null ? null : DB::table('stock_balances')
                ->where(['product_id' => $item->product_id, 'location_id' => $incoming, 'lot_key' => $receiptId])->first();
            $raw = $waiting !== null && $waiting->on_hand >= $quantity ? $waiting
                : $this->stock->balance($item->product_id, $this->stock->location('raw', $order->warehouse_id));
            $cost = $this->stock->movement($raw->id, -$quantity, null, 0, [
                'source_type' => 'purchase_returns', 'source_id' => $id, 'source_line_id' => $receiptLine->id,
                'event' => 'purchase_returned', 'effective_on' => $data['returned_on'], 'actor_id' => $actor,
            ]);
            if ($expected > 0 || $cost > 0 || $credit > 0) {
                $this->ledger->post('purchase_returns', $id, 'return', $data['returned_on'], $actor, [
                    [$this->ledger->account('grni'), $grni, null, $order->vendor_id],
                    [$this->ledger->account('purchase_clearing'), $clearing, null, $order->vendor_id],
                    [$this->ledger->account('vendor_credit'), $credit, null, $order->vendor_id],
                    [$this->ledger->account('inventory'), -$cost, null, $order->vendor_id],
                    [$this->ledger->account('inventory_adjustment'), $cost - $expected, null, $order->vendor_id],
                ], reason: $data['reason']);
            }
            DB::table('purchase_order_items')->where('id', $item->id)->update(['received' => $received, 'billed' => $billedAfter]);
            DB::table('goods_receipt_items')->where('id', $receiptLine->id)->increment('returned_good', $quantity);
            $receivedAny = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->where('received', '>', 0)->exists();
            $this->documents->update('purchase_orders', $order->id, ['status' => $receivedAny ? 'partial_received' : 'ordered']);
            $this->audit->record($actor, 'purchase.return', 'goods_receipts', $receiptId, after: ['quantity' => $quantity, 'return_id' => $id], reason: $data['reason']);
        }, 5);
    }

    private function purchaseLine(int $id, int $order): stdClass
    {
        $item = $this->documents->lock('purchase_order_items', $id);
        abort_unless($item->purchase_order_id === $order, 409, 'Item bukan bagian dari PO ini.');

        return $item;
    }

    private function rangeCost(stdClass $item, int $from, int $to): int
    {
        return Ledger::portion($item->total, $to, $item->quantity) - Ledger::portion($item->total, $from, $item->quantity);
    }
}
