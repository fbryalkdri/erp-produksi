<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GeneralBills
{
    private const MAX_AMOUNT = 1_000_000_000_000_000;

    public function __construct(private Documents $documents, private Ledger $ledger, private Audit $audit) {}

    public function create(array $data, int $actor): int
    {
        return DB::transaction(function () use ($data, $actor): int {
            $this->vendor($data['vendor_id']);
            $lines = $this->lines($data['lines']);
            $number = $this->documents->billNumber($data['issue_date']);
            $reference = filled($data['vendor_reference'] ?? null) ? $data['vendor_reference'] : $number;
            $this->assertReferenceAvailable($data['vendor_id'], $reference);
            $total = array_sum(array_column($lines, 'amount'));
            $id = $this->documents->create('supplier_bills', [
                'number' => $number,
                'vendor_reference' => $reference, 'vendor_id' => $data['vendor_id'],
                'purchase_order_id' => null, 'actor_id' => $actor, 'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'] ?? $data['issue_date'], 'status' => 'draft', 'total' => $total,
            ]);
            $this->saveLines($id, $lines);
            $this->audit->record($actor, 'general_bill.create', 'supplier_bills', $id,
                after: ['total' => $total, 'lines' => count($lines)]);

            return $id;
        }, 5);
    }

    /**
     * Copy a bill's lines and supplier into a new bill dated today.
     */
    public function repeat(int $id, int $actor): int
    {
        $bill = DB::table('supplier_bills')->find($id);
        abort_unless($bill && $bill->purchase_order_id === null, 404);
        $today = Documents::today();

        return $this->create([
            'vendor_id' => $bill->vendor_id, 'vendor_reference' => null, 'issue_date' => $today, 'due_date' => $today,
            'lines' => DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->orderBy('id')
                ->get(['account_id', 'description', 'amount'])->map(fn (object $line): array => (array) $line)->all(),
        ], $actor);
    }

    public function updateDraft(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->purchase_order_id === null && $bill->status === 'draft', 409, 'Hanya draft tagihan tanpa PO yang dapat diubah.');
            $this->vendor($data['vendor_id']);
            $lines = $this->lines($data['lines']);
            $this->assertReferenceAvailable($data['vendor_id'], $data['vendor_reference'], $id);
            $total = array_sum(array_column($lines, 'amount'));
            $values = [
                'vendor_reference' => $data['vendor_reference'], 'vendor_id' => $data['vendor_id'],
                'issue_date' => $data['issue_date'], 'due_date' => $data['due_date'], 'total' => $total,
            ];
            if ($data['issue_date'] !== $bill->issue_date) {
                $values['number'] = $this->documents->billNumber($data['issue_date']);
            }
            DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->delete();
            $this->saveLines($id, $lines);
            $this->documents->update('supplier_bills', $id, $values);
            $this->audit->record($actor, 'general_bill.update', 'supplier_bills', $id,
                before: ['total' => $bill->total], after: ['total' => $total, 'lines' => count($lines)]);
        }, 5);
    }

    /**
     * Bills from the old system and drafts without a spending record can be changed on their detail page.
     */
    public static function editable(object $bill): bool
    {
        return $bill->purchase_order_id === null && ($bill->odoo_import_row_id !== null || $bill->status === 'draft');
    }

    /**
     * Change a bill from the old system. It has no journal entry, so date, supplier, total, and lines can all change;
     * the paid part follows the total when the bill was fully paid.
     */
    public function updateHistory(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->odoo_import_row_id !== null, 409, 'Hanya tagihan dari sistem sebelumnya yang diubah dengan cara ini.');
            abort_unless(DB::table('vendors')->where('id', $data['vendor_id'])->where(fn ($query) => $query->where('active', true)->orWhere('id', $bill->vendor_id))->exists(), 422, 'Vendor harus aktif.');
            $lines = ($data['lines'] ?? []) === [] ? [] : $this->lines($data['lines']);
            $total = $lines === [] ? (int) ($data['total'] ?? $bill->total) : array_sum(array_column($lines, 'amount'));
            abort_if($total <= 0 || $total > self::MAX_AMOUNT, 422, 'Total tagihan harus lebih dari nol.');
            $paid = $bill->paid_amount >= $bill->total ? $total : min($bill->paid_amount, $total);
            $values = ['vendor_id' => $data['vendor_id'], 'issue_date' => $data['issue_date'],
                'due_date' => max($data['due_date'] ?? $data['issue_date'], $data['issue_date']), 'total' => $total, 'paid_amount' => $paid];
            DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->delete();
            if ($lines !== []) {
                $this->saveLines($id, $lines);
            }
            $this->documents->update('supplier_bills', $id, $values);
            $this->audit->record($actor, 'general_bill.update', 'supplier_bills', $id,
                before: ['total' => $bill->total, 'vendor_id' => $bill->vendor_id, 'issue_date' => $bill->issue_date],
                after: $values + ['lines' => count($lines)]);
        }, 5);
    }

    /**
     * Delete any bill not tied to a spending record. A bill already in the journal is reversed there first; a paid one
     * must have its payment removed before.
     */
    public function delete(int $id, int $actor): string
    {
        return DB::transaction(function () use ($id, $actor): string {
            $bill = $this->documents->lock('supplier_bills', $id);
            if ($bill->purchase_order_id !== null) {
                abort(409, 'Tagihan ini dibuat dari biaya operasional '.DB::table('purchase_orders')->where('id', $bill->purchase_order_id)->value('number')
                    .'. Hapus dari halaman Biaya Operasional.');
            }
            $history = $bill->odoo_import_row_id !== null;
            // Booked bills stay as records: they are cancelled, never removed. Only drafts and imported history go.
            abort_unless($history || $bill->status === 'draft', 409, 'Tagihan '.$bill->number.' sudah diterbitkan, jadi tidak bisa dihapus. Batalkan sebagai gantinya.');
            DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->delete();
            DB::table('supplier_bills')->where('id', $id)->delete();
            $this->audit->record($actor, 'general_bill.delete', 'supplier_bills', $id,
                before: ['number' => $bill->number, 'status' => $bill->status, 'total' => $bill->total, 'history' => $history]);

            return $bill->number;
        }, 5);
    }

    /** Cancel an issued bill: its journal is reversed and the bill stays, marked Batal. */
    public function cancel(int $id, int $actor, string $reason): string
    {
        return DB::transaction(function () use ($id, $actor, $reason): string {
            $bill = $this->documents->lock('supplier_bills', $id);
            if ($bill->purchase_order_id !== null) {
                abort(409, 'Tagihan ini dibuat dari biaya operasional '.DB::table('purchase_orders')->where('id', $bill->purchase_order_id)->value('number')
                    .'. Batalkan dari halaman Biaya Operasional.');
            }
            abort_unless($bill->status === 'posted', 409, 'Hanya tagihan yang sudah diterbitkan yang bisa dibatalkan.');
            abort_if($bill->paid_amount > 0 || ($bill->credited_amount ?? 0) > 0
                || DB::table('payment_allocations')->where('supplier_bill_id', $id)->exists()
                || DB::table('supplier_credit_allocations')->where('supplier_bill_id', $id)->exists(),
                409, 'Tagihan '.$bill->number.' sudah dibayar. Batalkan pembayarannya dulu.');
            if ($bill->odoo_import_row_id === null) {
                $this->ledger->reverse('supplier_bills', $id, 'reversal', 'post', Documents::today(), $actor, 'Tagihan '.$bill->number.' dibatalkan: '.$reason);
            }
            $this->documents->update('supplier_bills', $id, ['status' => 'cancelled']);
            $this->audit->record($actor, 'general_bill.cancel', 'supplier_bills', $id, ['status' => 'posted'], ['status' => 'cancelled'], $reason);

            return $bill->number;
        }, 5);
    }

    public function deleteDraft(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->purchase_order_id === null && $bill->status === 'draft', 409, 'Hanya draft tagihan tanpa PO yang dapat dihapus.');
            DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->delete();
            DB::table('supplier_bills')->where('id', $id)->delete();
            $this->audit->record($actor, 'general_bill.delete', 'supplier_bills', $id,
                before: ['number' => $bill->number, 'total' => $bill->total]);
        }, 5);
    }

    public function post(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $bill = $this->documents->lock('supplier_bills', $id);
            abort_unless($bill->purchase_order_id === null, 409, 'Tagihan PO memakai alur pembelian.');
            if ($bill->status === 'posted') {
                return;
            }
            abort_unless($bill->status === 'draft', 409, 'Tagihan tidak dapat diposting.');
            abort_if($bill->odoo_import_row_id !== null, 409, 'Tagihan historis menunggu rekonsiliasi saldo awal dan bank.');
            $lines = DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->orderBy('id')->get();
            $this->lines($lines->map(fn (object $line): array => ['account_id' => $line->account_id,
                'description' => $line->description, 'amount' => $line->amount])->all());
            abort_unless($lines->sum('amount') === $bill->total, 409, 'Total tagihan berbeda dari rincian.');
            $journal = $lines->map(fn (object $line): array => [$line->account_id, (int) $line->amount, null, $bill->vendor_id])->all();
            $journal[] = [$this->ledger->account('ap'), -(int) $bill->total, null, $bill->vendor_id];
            $this->ledger->post('supplier_bills', $id, 'post', $bill->issue_date, $actor, $journal);
            $this->documents->update('supplier_bills', $id, ['status' => 'posted']);
            $this->audit->record($actor, 'general_bill.post', 'supplier_bills', $id);
        }, 5);
    }

    private function vendor(int $id): void
    {
        abort_unless(DB::table('vendors')->where(['id' => $id, 'active' => true])->exists(), 422, 'Vendor harus aktif.');
    }

    private function assertReferenceAvailable(int $vendor, string $reference, ?int $except = null): void
    {
        $exists = DB::table('supplier_bills')->where(['vendor_id' => $vendor, 'vendor_reference' => $reference])
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['vendor_reference' => 'Referensi tagihan vendor sudah digunakan.']);
        }
    }

    private function lines(array $submitted): array
    {
        $accounts = DB::table('accounts')->whereIn('id', array_column($submitted, 'account_id'))->get()->keyBy('id');
        $result = [];
        $total = 0;
        foreach ($submitted as $line) {
            $account = $accounts->get($line['account_id']);
            $allowed = $account && $account->active && ! $account->is_cash
                && (in_array($account->type, ['expense', 'equity'], true) || $account->code === 'fixed_assets')
                && ! in_array($account->code, ['cogs', 'reject', 'opening_balance'], true);
            if (! $allowed) {
                throw ValidationException::withMessages(['lines' => 'Pilih akun beban, prive, atau aset tetap yang aktif. Barang stok harus melalui PO dan penerimaan.']);
            }
            $amount = (int) $line['amount'];
            $total += $amount;
            if ($amount <= 0 || $total > self::MAX_AMOUNT) {
                throw ValidationException::withMessages(['lines' => 'Nilai rincian harus positif dan tidak melebihi batas dokumen.']);
            }
            $result[] = ['account_id' => $account->id, 'description' => trim($line['description']), 'amount' => $amount];
        }
        if ($result === []) {
            throw ValidationException::withMessages(['lines' => 'Tagihan memerlukan minimal satu rincian.']);
        }

        return $result;
    }

    private function saveLines(int $bill, array $lines): void
    {
        DB::table('supplier_bill_account_lines')->insert(array_map(fn (array $line): array => $line + [
            'supplier_bill_id' => $bill, 'created_at' => now(), 'updated_at' => now(),
        ], $lines));
    }
}
