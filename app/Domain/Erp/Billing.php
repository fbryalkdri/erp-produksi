<?php

namespace App\Domain\Erp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class Billing
{
    public function __construct(private Documents $documents, private Ledger $ledger, private Audit $audit) {}

    public function createInvoice(array $data, int $actor): int
    {
        return DB::transaction(function () use ($data, $actor): int {
            $order = $this->documents->lock('sales_orders', $data['sales_order_id']);
            abort_if(in_array($order->status, ['draft', 'cancelled'], true), 409, 'Order harus sudah dikonfirmasi.');
            if ($data['copy_order_items'] ?? false) {
                $data['items'] = DB::table('sales_order_items')->where('sales_order_id', $order->id)->orderBy('id')->get()->map(fn ($line): array => [
                    'description' => $line->sku === OdooOrders::PLACEHOLDER_SKU ? 'Tagihan order '.$order->number
                        : str($line->name.($line->description && ! str_starts_with($line->description, 'Total order ') ? ' · '.$line->description : ''))->limit(255)->toString(),
                    'quantity' => $line->units, 'unit_price' => $line->unit_price, 'discount' => $line->discount,
                ])->all();
                $data['description'] ??= 'Tagihan penuh untuk order '.$order->number;
            }
            $lines = $data['items'] ?? [['description' => $data['description'], 'quantity' => 1, 'unit_price' => $data['total'], 'discount' => 0]];
            $lines = array_map(function (array $line): array {
                $line['discount'] ??= 0;
                $line['total'] = $line['quantity'] * $line['unit_price'] - $line['discount'];
                if ($line['total'] < 0) {
                    throw ValidationException::withMessages(['items' => 'Diskon item melampaui nilai item.']);
                }

                return $line;
            }, $lines);
            $lineTotal = array_sum(array_column($lines, 'total'));
            if ($data['copy_order_items'] ?? false) {
                $data['total'] = $lineTotal;
            }
            if ($data['total'] < 1 || $data['total'] > 1_000_000_000_000_000) {
                throw ValidationException::withMessages(['total' => 'Total invoice harus lebih dari nol dan tidak melebihi batas nominal dokumen.']);
            }
            if ($lineTotal !== (int) $data['total']) {
                throw ValidationException::withMessages(['total' => 'Total invoice harus sama dengan jumlah seluruh item setelah diskon.']);
            }
            $used = DB::table('invoices')->where('sales_order_id', $order->id)->whereIn('status', ['draft', 'posted'])->selectRaw('COALESCE(SUM(total - credited_amount), 0) as invoiced')->value('invoiced');
            if ($used + $data['total'] > $order->total) {
                throw ValidationException::withMessages([
                    ($data['copy_order_items'] ?? false) ? 'copy_order_items' : 'total' => 'Nilai invoice melampaui sisa nilai order. Jika order sudah pernah ditagih, buat invoice ringkas untuk sisa nilainya.',
                ]);
            }
            $invoice = $this->documents->create('invoices', Arr::except($data, ['items', 'copy_order_items']) + [
                'number' => $this->documents->invoiceNumber($data['issue_date']), 'customer_id' => $order->customer_id,
                'actor_id' => $actor, 'status' => 'draft',
            ]);
            DB::table('invoice_items')->insert(array_map(fn (array $line): array => $line + ['invoice_id' => $invoice], $lines));
            $this->audit->record($actor, 'invoice.create', 'invoices', $invoice, after: ['sales_order_id' => $order->id, 'total' => $data['total']]);

            return $invoice;
        }, 5);
    }

    public function updateDraftInvoice(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $invoice = DB::table('invoices')->where('id', $id)->first();
            abort_unless($invoice, 404);
            $order = $this->documents->lock('sales_orders', $invoice->sales_order_id);
            $invoice = $this->documents->lock('invoices', $id);
            abort_unless($invoice->status === 'draft' && $order->status !== 'cancelled', 409, 'Hanya draft invoice dari order aktif yang bisa diubah.');
            $used = DB::table('invoices')->where('sales_order_id', $order->id)->where('id', '!=', $id)
                ->whereIn('status', ['draft', 'posted'])->selectRaw('COALESCE(SUM(total - credited_amount), 0) as invoiced')->value('invoiced');
            abort_if($used + $data['total'] > $order->total, 409, 'Nilai invoice melampaui sisa nilai order.');
            $lines = array_map(function (array $line): array {
                $line['discount'] ??= 0;
                $line['total'] = $line['quantity'] * $line['unit_price'] - $line['discount'];
                if ($line['total'] < 0) {
                    throw ValidationException::withMessages(['items' => 'Diskon item melampaui nilai item.']);
                }

                return $line;
            }, $data['items']);
            if (array_sum(array_column($lines, 'total')) !== (int) $data['total']) {
                throw ValidationException::withMessages(['total' => 'Total invoice harus sama dengan jumlah seluruh item setelah diskon.']);
            }
            $values = Arr::only($data, ['issue_date', 'due_date', 'terms', 'description', 'total']);
            if ($invoice->issue_date !== $data['issue_date']) {
                $values['number'] = $this->documents->invoiceNumber($data['issue_date'], $invoice->number);
            }
            DB::table('invoice_items')->where('invoice_id', $id)->delete();
            DB::table('invoice_items')->insert(array_map(fn (array $line): array => $line + ['invoice_id' => $id], $lines));
            $this->documents->update('invoices', $id, $values);
            $this->audit->record($actor, 'invoice.update', 'invoices', $id,
                before: ['number' => $invoice->number, 'total' => $invoice->total],
                after: ['number' => $values['number'] ?? $invoice->number, 'total' => $data['total']]);
        }, 5);
    }

    /**
     * Bill what was delivered but not invoiced yet, the moment the customer receives the goods.
     * A fully delivered order that was never invoiced gets its order lines; otherwise one line for the delivered value.
     *
     * @return int|null The new invoice, or null when nothing is left to bill.
     */
    public function invoiceDelivered(int $orderId, string $date, int $actor): ?int
    {
        $order = DB::table('sales_orders')->find($orderId);
        if (! $order || $order->status === 'cancelled' || (int) $order->unbilled_value < 1) {
            return null;
        }
        $invoiced = DB::table('invoices')->where('sales_order_id', $orderId)->whereIn('status', ['draft', 'posted'])->exists();
        $data = ['sales_order_id' => $orderId, 'issue_date' => $date,
            'due_date' => CarbonImmutable::parse($date)->addDays(Sales::PAYMENT_TERM_DAYS)->toDateString(),
            'terms' => $order->terms ?: Sales::PAYMENT_TERM_DAYS.' hari setelah pengantaran'];
        $data += ! $invoiced && (int) $order->unbilled_value === (int) $order->total
            ? ['copy_order_items' => true]
            : ['description' => 'Tagihan barang terkirim order '.$order->number, 'total' => (int) $order->unbilled_value];

        return DB::transaction(function () use ($data, $actor): int {
            $invoice = $this->createInvoice($data, $actor);
            $this->postInvoice($invoice, $actor);

            return $invoice;
        }, 5);
    }

    /**
     * Record a customer payment in one step, as "register payment" does: saved, checked and booked against the invoice at once.
     */
    public function receivePayment(array $data, array $allocations, int $actor): int
    {
        return DB::transaction(function () use ($data, $allocations, $actor): int {
            $payment = $this->createPayment($data, $allocations, $actor);
            $this->verifyPayment($payment, $actor);
            $this->postPayment($payment, $actor);

            return $payment;
        }, 5);
    }

    /**
     * Pay what is left on a supplier bill in one step, which marks the bill "Selesai".
     */
    public function payBill(int $billId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($billId, $data, $actor): int {
            $bill = $this->documents->lock('supplier_bills', $billId);
            abort_unless($bill->status === 'posted', 409, 'Tagihan ini belum bisa dibayar.');
            $outstanding = $bill->total - $bill->paid_amount - ($bill->credited_amount ?? 0);
            abort_if($outstanding <= 0, 409, 'Tagihan ini sudah lunas.');

            return $this->receivePayment($data + [
                'request_key' => (string) Str::uuid(), 'vendor_id' => $bill->vendor_id, 'amount' => $outstanding,
            ], [['supplier_bill_id' => $billId, 'amount' => $outstanding]], $actor);
        }, 5);
    }

    public function postInvoice(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $snapshot = DB::table('invoices')->where('id', $id)->first();
            abort_unless($snapshot, 404);
            $order = $this->documents->lock('sales_orders', $snapshot->sales_order_id);
            $invoice = $this->documents->lock('invoices', $id);
            if ($invoice->status === 'posted') {
                return;
            }

            abort_unless($invoice->status === 'draft' && $order->status !== 'cancelled', 409, 'Invoice tidak dapat diposting.');
            $unbilled = min($order->unbilled_value, $invoice->total);
            $deferred = $invoice->total - $unbilled;
            $this->ledger->post('invoices', $id, 'post', $invoice->issue_date, $actor, [
                [$this->ledger->account('ar'), $invoice->total, $invoice->customer_id],
                [$this->ledger->account('unbilled'), -$unbilled, $invoice->customer_id],
                [$this->ledger->account('deferred'), -$deferred, $invoice->customer_id],
            ]);
            $this->documents->update('sales_orders', $order->id, [
                'unbilled_value' => $order->unbilled_value - $unbilled, 'deferred_value' => $order->deferred_value + $deferred,
            ]);
            $this->documents->update('invoices', $id, ['status' => 'posted', 'posted_at' => now()]);
            $this->audit->record($actor, 'invoice.post', 'invoices', $id, ['status' => 'draft'], ['status' => 'posted']);
        }, 5);
    }

    /** Why this invoice cannot be rejected, or null when it can. */
    public static function rejectBlocker(object $invoice): ?string
    {
        if ($invoice->paid_amount > 0 || DB::table('payment_allocations as allocation')->join('payments as payment', 'payment.id', '=', 'allocation.payment_id')
            ->where('allocation.invoice_id', $invoice->id)->whereNotIn('payment.status', ['reversed', 'cancelled'])->exists()) {
            return 'Invoice '.$invoice->number.' sudah punya pembayaran. Kembalikan uang customer (refund) atau batalkan pembayarannya dulu.';
        }
        if (($invoice->credited_amount ?? 0) > 0) {
            return 'Invoice '.$invoice->number.' sudah punya credit note, jadi tidak bisa ditolak.';
        }
        if ($invoice->sales_order_id === null) {
            return 'Invoice dari sistem lama tidak bisa ditolak.';
        }

        return null;
    }

    /**
     * Reject ("Ditolak") an invoice: a draft simply stops; a posted, unpaid invoice is also taken back out of the books,
     * so the receivable disappears. The invoice stays in the list as history.
     */
    public function rejectInvoice(int $id, string $reason, int $actor): void
    {
        DB::transaction(function () use ($id, $reason, $actor): void {
            $snapshot = DB::table('invoices')->where('id', $id)->first();
            abort_unless($snapshot, 404);
            $order = $snapshot->sales_order_id ? $this->documents->lock('sales_orders', $snapshot->sales_order_id) : null;
            $invoice = $this->documents->lock('invoices', $id);
            if ($invoice->status === 'cancelled') {
                return;
            }
            if (! in_array($invoice->status, ['draft', 'posted'], true)) {
                throw ValidationException::withMessages(['reject' => 'Invoice '.$invoice->number.' tidak bisa ditolak.']);
            }
            if ($invoice->status === 'posted' && ($blocker = self::rejectBlocker($invoice))) {
                throw ValidationException::withMessages(['reject' => $blocker]);
            }
            if ($invoice->status === 'posted') {
                $entry = DB::table('journal_entries')->where(['source_type' => 'invoices', 'source_id' => $id, 'event' => 'post'])->first();
                $back = fn (string $code): int => $entry === null ? 0 : (int) DB::table('journal_lines')->where('journal_entry_id', $entry->id)
                    ->where('account_id', $this->ledger->account($code))->sum(DB::raw('credit - debit'));
                if ($entry !== null) {
                    $this->ledger->reverse('invoices', $id, 'reject', 'post', Documents::today(), $actor, $reason);
                }
                if ($order !== null) {
                    $this->documents->update('sales_orders', $order->id, [
                        'unbilled_value' => $order->unbilled_value + $back('unbilled'),
                        'deferred_value' => max(0, $order->deferred_value - $back('deferred')),
                    ]);
                }
            }
            $this->documents->update('invoices', $id, ['status' => 'cancelled']);
            $this->audit->record($actor, 'invoice.reject', 'invoices', $id, ['status' => $invoice->status], ['status' => 'cancelled'], $reason);
        }, 5);
    }

    public function cancelInvoice(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $invoice = $this->documents->lock('invoices', $id);
            if ($invoice->status === 'cancelled') {
                return;
            }
            abort_unless($invoice->status === 'draft', 409, 'Hanya draft invoice yang dapat dibatalkan.');
            $this->documents->update('invoices', $id, ['status' => 'cancelled']);
            $this->audit->record($actor, 'invoice.cancel', 'invoices', $id, ['status' => 'draft'], ['status' => 'cancelled']);
        }, 5);
    }

    public function deleteDraftInvoice(int $id, int $actor): ?string
    {
        return DB::transaction(function () use ($id, $actor): ?string {
            $invoice = $this->documents->lock('invoices', $id);
            abort_unless($invoice->status === 'draft', 409, 'Hanya draft invoice yang bisa dihapus.');
            abort_if(DB::table('payment_allocations')->where('invoice_id', $id)->exists()
                || DB::table('credit_notes')->where('invoice_id', $id)->exists(), 409, 'Invoice sudah memiliki transaksi terkait.');
            DB::table('invoice_items')->where('invoice_id', $id)->delete();
            DB::table('invoices')->where('id', $id)->delete();
            $this->audit->record($actor, 'invoice.delete', 'invoices', $id,
                before: ['number' => $invoice->number, 'status' => $invoice->status, 'total' => $invoice->total]);

            return $invoice->attachment_path;
        }, 5);
    }

    public function createPayment(array $data, array $allocations, int $actor): int
    {
        return DB::transaction(function () use ($data, $allocations, $actor): int {
            $bank = $this->documents->lock('accounts', $data['account_id']);
            abort_unless($bank->active && $bank->is_cash, 409, 'Pilih rekening kas atau bank aktif.');
            DB::table('document_sequences')->insertOrIgnore(['scope' => 'payment-idempotency', 'value' => 0]);
            DB::table('document_sequences')->where('scope', 'payment-idempotency')->increment('value');

            $existing = DB::table('payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->actor_id === $actor, 409, 'Kunci pembayaran sudah digunakan.');

                return $existing->id;
            }
            abort_if(array_sum(array_column($allocations, 'amount')) > $data['amount'], 409, 'Jumlah alokasi melebihi nominal pembayaran.');
            $mode = $data['method'] === 'transfer'
                ? (DB::table('accounting_policies')->where('id', 1)->value('payment_mode') ?? 'direct')
                : 'direct';
            abort_unless(in_array($mode, ['direct', 'outstanding'], true), 409, 'Mode pembayaran tidak valid.');
            $payment = $this->documents->create('payments', $data + [
                'number' => $this->documents->number('PAY', $data['actual_paid_on']), 'actor_id' => $actor, 'status' => 'draft',
                'settlement_mode' => $mode,
            ]);
            foreach ($allocations as $allocation) {
                $target = $this->lockTarget($allocation);
                $this->checkAllocation($data['customer_id'] ?? null, $data['vendor_id'] ?? null, $target, $allocation['amount']);
                DB::table('payment_allocations')->insert(['payment_id' => $payment] + $allocation);
            }
            $this->audit->record($actor, 'payment.create', 'payments', $payment, after: ['amount' => $data['amount']]);

            return $payment;
        }, 5);
    }

    public function updateDraftPayment(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            abort_unless($payment->status === 'draft', 409, 'Hanya draft pembayaran yang dapat diubah.');
            $account = $this->documents->lock('accounts', $data['account_id']);
            abort_unless($account->active && $account->is_cash, 409, 'Pilih rekening kas atau bank aktif.');
            $allocated = DB::table('payment_allocations')->where('payment_id', $id)->sum('amount');
            abort_if($data['amount'] < $allocated, 409, 'Nominal pembayaran lebih kecil dari alokasi tagihan.');
            $values = $data;
            if ($data['method'] !== $payment->method) {
                $values['settlement_mode'] = $data['method'] === 'transfer'
                    ? (DB::table('accounting_policies')->where('id', 1)->value('payment_mode') ?? 'direct')
                    : 'direct';
            }
            if ($payment->actual_paid_on !== $data['actual_paid_on']) {
                $values['number'] = $this->documents->number('PAY', $data['actual_paid_on']);
            }
            $this->documents->update('payments', $id, $values);
            $this->audit->record($actor, 'payment.update', 'payments', $id,
                before: ['number' => $payment->number, 'amount' => $payment->amount],
                after: ['number' => $values['number'] ?? $payment->number, 'amount' => $data['amount']]);
        }, 5);
    }

    public function verifyPayment(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            if (in_array($payment->status, ['verified', 'posted'], true)) {
                return;
            }
            abort_unless($payment->status === 'draft', 409, 'Pembayaran tidak dapat diverifikasi.');
            $this->documents->update('payments', $id, ['status' => 'verified', 'verified_by' => $actor]);
            $this->audit->record($actor, 'payment.verify', 'payments', $id);
        }, 5);
    }

    public function postPayment(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            if ($payment->status === 'posted') {
                return;
            }
            abort_unless($payment->status === 'verified' && $payment->verified_by, 409, 'Verifikasi pembayaran sebelum memposting.');
            $bank = DB::table('accounts')->where('id', $payment->account_id)->first();
            abort_unless($bank?->active && $bank->is_cash, 409, 'Rekening pembayaran nonaktif.');
            $allocations = $this->allocations($id);
            $direction = $payment->customer_id ? 1 : -1;
            $settlementAccount = $payment->settlement_mode === 'outstanding'
                ? $this->ledger->account($payment->customer_id ? 'outstanding_receipts' : 'outstanding_payments')
                : $payment->account_id;
            $lines = [[$settlementAccount, $direction * $payment->amount, $payment->customer_id, $payment->vendor_id]];
            $allocated = 0;
            $this->documents->update('payments', $id, ['status' => 'posted', 'posted_at' => now()]);
            foreach ($allocations as $allocation) {
                $target = $this->lockTarget((array) $allocation);
                $this->checkAllocation($payment->customer_id, $payment->vendor_id, $target, $allocation->amount);
                $allocated += $allocation->amount;
                $lines[] = [$this->ledger->account($payment->customer_id ? 'ar' : 'ap'), -$direction * $allocation->amount, $payment->customer_id, $payment->vendor_id];
                DB::table('payment_allocations')->where('id', $allocation->id)->update(['effective_on' => $payment->actual_paid_on]);
                $this->refreshTarget($target, $id, $payment->actual_paid_on);
            }
            $this->ledger->post('payments', $id, 'post', $payment->actual_paid_on, $actor, [...$lines, [
                $this->ledger->account($payment->customer_id ? 'customer_advance' : 'supplier_advance'),
                -$direction * ($payment->amount - $allocated), $payment->customer_id, $payment->vendor_id,
            ]]);
            $this->audit->record($actor, 'payment.post', 'payments', $id, ['status' => 'verified'], ['status' => 'posted']);
        }, 5);
    }

    public function allocate(int $id, array $allocation, int $actor): void
    {
        DB::transaction(function () use ($id, $allocation, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            $existing = DB::table('payment_allocations')->where('request_key', $allocation['request_key'])->first();
            if ($existing) {
                abort_unless($existing->payment_id === $id, 409, 'Kunci alokasi sudah digunakan.');

                return;
            }

            abort_unless($payment->status === 'posted', 409, 'Alokasi uang muka memerlukan pembayaran terposting.');
            abort_if($allocation['effective_on'] < $payment->actual_paid_on, 409, 'Tanggal alokasi mendahului pembayaran.');
            $total = DB::table('payment_allocations')->where('payment_id', $id)->sum('amount');
            $refunded = DB::table('customer_refunds')->where('payment_id', $id)->sum('amount');
            abort_if($total + $refunded + $allocation['amount'] > $payment->amount, 409, 'Saldo uang muka tidak mencukupi.');
            $target = $this->lockTarget($allocation);
            $this->checkAllocation($payment->customer_id, $payment->vendor_id, $target, $allocation['amount']);

            $allocationId = DB::table('payment_allocations')->insertGetId(['payment_id' => $id] + $allocation);
            $customer = $payment->customer_id;
            $amount = $customer ? $allocation['amount'] : -$allocation['amount'];
            $this->ledger->post('payment_allocations', $allocationId, 'allocate', $allocation['effective_on'], $actor, [
                [$this->ledger->account($customer ? 'customer_advance' : 'supplier_advance'), $amount, $customer, $payment->vendor_id],
                [$this->ledger->account($customer ? 'ar' : 'ap'), -$amount, $customer, $payment->vendor_id],
            ]);
            $this->refreshTarget($target, $id, $allocation['effective_on']);
            $this->audit->record($actor, 'payment.allocate', 'payments', $id, after: ['allocation_id' => $allocationId]);
        }, 5);
    }

    public function reversePayment(int $id, string $date, string $reason, int $actor): void
    {
        DB::transaction(function () use ($id, $date, $reason, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            if ($payment->status === 'reversed') {
                return;
            }
            abort_unless($payment->status === 'posted' && $date >= $payment->actual_paid_on, 409, 'Pembayaran atau tanggal reversal tidak valid.');
            abort_if(DB::table('bank_payment_matches')->where('payment_id', $id)->whereNull('reversed_at')->exists(),
                409, 'Batalkan kecocokan bank sebelum membalik pembayaran.');
            abort_if(DB::table('customer_refunds')->where('payment_id', $id)->exists(), 409, 'Pembayaran sudah memiliki refund.');
            $allocations = $this->allocations($id);
            $this->documents->update('payments', $id, ['status' => 'reversed']);
            foreach ($allocations as $allocation) {
                abort_if($allocation->effective_on > $date, 409, 'Tanggal reversal mendahului alokasi.');
                if ($allocation->request_key) {
                    $this->ledger->reverse('payment_allocations', $allocation->id, 'reverse', 'allocate', $date, $actor, $reason);
                }
                $this->refreshTarget($this->lockTarget((array) $allocation), $id, $date);
            }
            $this->ledger->reverse('payments', $id, 'reverse', 'post', $date, $actor, $reason);
            $this->audit->record($actor, 'payment.reverse', 'payments', $id, ['status' => 'posted'], ['status' => 'reversed'], $reason);
        }, 5);
    }

    public function creditInvoice(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $snapshot = DB::table('invoices')->where('id', $id)->first();
            abort_unless($snapshot, 404);
            abort_if($snapshot->sales_order_id === null, 409, 'Invoice dari sistem lama tidak bisa dikoreksi dengan credit note.');
            $order = $this->documents->lock('sales_orders', $snapshot->sales_order_id);
            $invoice = $this->documents->lock('invoices', $id);
            $existing = DB::table('credit_notes')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->invoice_id === $id && $existing->amount === (int) $data['amount'], 409, 'Kunci credit note sudah digunakan.');

                return;
            }
            $amount = (int) $data['amount'];
            $total = $invoice->credited_amount + $amount;
            abort_unless($invoice->status === 'posted' && $data['credit_on'] >= $invoice->issue_date
                && $total <= $invoice->total - $invoice->paid_amount
                && $amount <= $order->deferred_value, 409, 'Credit note tagihan hanya mencakup saldo belum dibayar dan pendapatan yang masih ditangguhkan.');
            $note = $this->documents->create('credit_notes', $data + [
                'number' => $this->documents->number('CN', $data['credit_on']), 'invoice_id' => $id, 'actor_id' => $actor,
            ]);
            $this->ledger->post('credit_notes', $note, 'post', $data['credit_on'], $actor, [
                [$this->ledger->account('deferred'), $amount, $invoice->customer_id],
                [$this->ledger->account('ar'), -$amount, $invoice->customer_id],
            ], reason: $data['reason']);
            $this->documents->update('sales_orders', $order->id, ['deferred_value' => $order->deferred_value - $amount]);
            $this->documents->update('invoices', $id, [
                'credited_amount' => $total, 'status' => $total === $invoice->total ? 'voided_by_reversal' : 'posted',
            ]);
            $this->audit->record($actor, 'invoice.credit_note', 'invoices', $id, after: ['credit_note_id' => $note], reason: $data['reason']);
        }, 5);
    }

    public function refundAdvance(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $payment = $this->documents->lock('payments', $id);
            $existing = DB::table('customer_refunds')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->payment_id === $id && $existing->amount === (int) $data['amount'], 409, 'Kunci refund sudah digunakan.');

                return;
            }
            $paid = (int) $data['amount'];
            $applied = DB::table('payment_allocations')->where('payment_id', $id)->sum('amount');
            $refunded = DB::table('customer_refunds')->where('payment_id', $id)->sum('amount');
            $bank = DB::table('accounts')->where('id', $data['account_id'])->where(['active' => true, 'is_cash' => true])->exists();
            abort_unless($payment->customer_id && $payment->status === 'posted' && $bank
                && $data['refund_on'] >= $payment->actual_paid_on
                && $paid <= $payment->amount - $applied - $refunded, 409, 'Refund melebihi saldo uang muka customer atau tanggal tidak valid.');
            $refund = $this->documents->create('customer_refunds', $data + [
                'number' => $this->documents->number('RF', $data['refund_on']), 'payment_id' => $id, 'actor_id' => $actor,
            ]);
            $this->ledger->post('customer_refunds', $refund, 'post', $data['refund_on'], $actor, [
                [$this->ledger->account('customer_advance'), $paid, $payment->customer_id],
                [$data['account_id'], -$paid, $payment->customer_id],
            ], reason: $data['reason']);
            $this->audit->record($actor, 'payment.refund', 'payments', $id, after: ['refund_id' => $refund], reason: $data['reason']);
        }, 5);
    }

    private function allocations(int $paymentId): iterable
    {
        return DB::table('payment_allocations')->where('payment_id', $paymentId)
            ->orderBy('invoice_id')->orderBy('supplier_bill_id')->orderBy('id')->get();
    }

    private function lockTarget(array $allocation): stdClass
    {
        $invoice = ! empty($allocation['invoice_id']);
        abort_if($invoice === ! empty($allocation['supplier_bill_id']), 422, 'Pilih tepat satu invoice atau tagihan.');
        $column = $invoice ? 'invoice_id' : 'supplier_bill_id';
        $table = $invoice ? 'invoices' : 'supplier_bills';
        $target = $this->documents->lock($table, $allocation[$column]);
        $target->table = $table;
        $target->allocation_column = $column;

        return $target;
    }

    private function checkAllocation(?int $customer, ?int $vendor, stdClass $target, int $amount): void
    {
        $invoice = $target->table === 'invoices';
        abort_unless($target->status === 'posted'
            && ($invoice ? $target->customer_id === $customer : $target->vendor_id === $vendor)
            && $amount <= $target->total - ($target->credited_amount ?? 0) - $target->paid_amount, 409, 'Alokasi melebihi saldo atau berbeda rekanan.');
    }

    public function refreshBankMatchedTargets(int $paymentId, string $date): void
    {
        $targets = DB::table('payment_allocations')->where('payment_id', $paymentId)->get(['invoice_id', 'supplier_bill_id']);
        foreach ($targets as $allocation) {
            $target = $this->lockTarget((array) $allocation);
            $this->refreshTarget($target, $paymentId, $date);
        }
    }

    private function refreshTarget(stdClass $target, int $paymentId, string $date): void
    {
        $allocations = DB::table('payment_allocations as allocation')->join('payments as payment', 'payment.id', '=', 'allocation.payment_id')
            ->where('allocation.'.$target->allocation_column, $target->id)
            ->where('payment.status', 'posted')->whereNotNull('allocation.effective_on');
        // Part paid in the previous system stays paid; payments recorded here add to it.
        $amount = (int) (clone $allocations)->sum('allocation.amount') + (int) ($target->opening_paid ?? 0);
        $paidOn = null;
        if ($amount > 0 && $amount === $target->total - ($target->credited_amount ?? 0)) {
            $payments = (clone $allocations)->get(['payment.id', 'payment.settlement_mode', 'payment.bank_reconciled_at', 'allocation.effective_on']);
            if ($payments->every(fn (object $row): bool => $row->settlement_mode === 'direct' || $row->bank_reconciled_at !== null)) {
                $paidOn = $payments->map(function (object $row): string {
                    if ($row->settlement_mode === 'direct') {
                        return $row->effective_on;
                    }

                    return DB::table('bank_payment_matches as match')
                        ->join('bank_statement_lines as statement', 'statement.id', '=', 'match.bank_statement_line_id')
                        ->where('match.payment_id', $row->id)->whereNull('match.reversed_at')->max('statement.statement_on');
                })->max();
            }
        }
        $this->documents->update($target->table, $target->id, ['paid_amount' => $amount, 'paid_on' => $paidOn]);
        if ($target->table === 'invoices' && ($target->paid_amount !== $amount || $target->paid_on !== $paidOn)) {
            DB::table('payment_status_history')->insert([
                'invoice_id' => $target->id, 'payment_id' => $paymentId, 'effective_on' => $date, 'created_at' => now(),
                'status' => $amount === 0 ? 'unpaid' : ($paidOn ? 'paid' : ($amount === $target->total - ($target->credited_amount ?? 0) ? 'in_payment' : 'partial')),
                'was_late' => ($target->paid_on ?? $paidOn ?? $date) > $target->due_date,
            ]);
        }
    }
}
