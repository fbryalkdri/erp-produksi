<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use stdClass;

class Accounting
{
    /**
     * Jenis pengeluaran yang ditawarkan pada form pengeluaran.
     *
     * @var list<string>
     */
    public const EXPENSE_TYPES = [
        'Listrik & air', 'Internet & telepon', 'Sewa tempat', 'Gaji karyawan', 'Transportasi & bensin',
        'Konsumsi', 'Perlengkapan kantor', 'Perawatan & perbaikan', 'Pajak & retribusi', 'Aset tetap',
        'Prive pemilik', 'Lainnya',
    ];

    /**
     * Status yang bisa dipilih saat mencatat pengeluaran.
     *
     * @var array<string, string>
     */
    public const EXPENSE_STATUSES = ['draft' => 'Draft', 'payable' => 'Belum dibayar (terutang)', 'paid' => 'Lunas'];

    public function __construct(private Documents $documents, private Ledger $ledger, private Audit $audit, private Billing $billing) {}

    public function expense(array $data, int $actor): int
    {
        return DB::transaction(function () use ($data, $actor): int {
            $data['expense_account_id'] = $this->expenseAccountId($data['expense_account_id'] ?? null, $data['category']);
            $id = $this->documents->create('expenses', $data + [
                'number' => $this->documents->number('EXP', $data['expense_on']), 'actor_id' => $actor, 'status' => 'draft',
            ]);
            $this->audit->record($actor, 'expense.create', 'expenses', $id);

            return $id;
        }, 5);
    }

    /**
     * Catat pengeluaran tanpa vendor dan langsung bawa ke status yang dipilih.
     *
     * @param  array{category: string, description: string, spent_by: string, expense_on: string, amount: int}  $data
     */
    public function recordExpense(array $data, string $status, ?int $paidFromAccount, int $actor): int
    {
        return DB::transaction(function () use ($data, $status, $paidFromAccount, $actor): int {
            $id = $this->expense($data + ['vendor_id' => null], $actor);
            if ($status !== 'draft') {
                $this->approveExpense($id, $actor);
            }
            if ($status === 'paid') {
                $this->payExpense($id, (int) $paidFromAccount, $data['expense_on'], $actor);
            }

            return $id;
        }, 5);
    }

    public function deleteDraftExpense(int $id, int $actor): ?string
    {
        return DB::transaction(function () use ($id, $actor): ?string {
            $expense = $this->documents->lock('expenses', $id);
            abort_unless($expense->status === 'draft', 409, 'Hanya draft biaya yang bisa dihapus.');
            DB::table('expenses')->where('id', $id)->delete();
            $this->audit->record($actor, 'expense.delete', 'expenses', $id,
                before: ['number' => $expense->number, 'status' => $expense->status, 'amount' => $expense->amount]);

            return $expense->proof_path;
        }, 5);
    }

    public function updateDraftExpense(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $expense = $this->documents->lock('expenses', $id);
            abort_unless($expense->status === 'draft', 409, 'Hanya draft biaya yang dapat diubah.');
            if ($expense->expense_on !== $data['expense_on']) {
                $data['number'] = $this->documents->number('EXP', $data['expense_on']);
            }
            $data['expense_account_id'] = $this->expenseAccountId(
                $data['expense_account_id'] ?? ($data['category'] === $expense->category ? $expense->expense_account_id : null),
                $data['category'],
            );
            $this->documents->update('expenses', $id, $data);
            $this->audit->record($actor, 'expense.update', 'expenses', $id,
                before: ['number' => $expense->number, 'amount' => $expense->amount],
                after: ['number' => $data['number'] ?? $expense->number, 'amount' => $data['amount']]);
        }, 5);
    }

    public function approveExpense(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $expense = $this->documents->lock('expenses', $id);
            if (in_array($expense->status, ['payable', 'paid'], true)) {
                return;
            }
            abort_unless($expense->status === 'draft', 409, 'Expense belum dapat disetujui.');
            $expenseAccount = $this->expenseAccountId($expense->expense_account_id, $expense->category);
            $this->ledger->post('expenses', $id, 'approve', $expense->expense_on, $actor, [
                [$expenseAccount, $expense->amount, null, $expense->vendor_id],
                [$this->ledger->account('ap'), -$expense->amount, null, $expense->vendor_id],
            ]);
            $this->documents->update('expenses', $id, ['status' => 'payable', 'approved_by' => $actor]);
            $this->audit->record($actor, 'expense.approve', 'expenses', $id);
        }, 5);
    }

    public function payExpense(int $id, int $account, string $date, int $actor): void
    {
        DB::transaction(function () use ($id, $account, $date, $actor): void {
            $expense = $this->documents->lock('expenses', $id);
            if ($expense->status === 'paid') {
                return;
            }
            abort_unless($expense->status === 'payable' && $date >= $expense->expense_on, 409, 'Expense belum dapat dibayar.');
            $this->cashAccount($account);
            $this->ledger->post('expenses', $id, 'pay', $date, $actor, [
                [$this->ledger->account('ap'), $expense->amount, null, $expense->vendor_id],
                [$account, -$expense->amount, null, $expense->vendor_id],
            ]);
            $this->documents->update('expenses', $id, ['status' => 'paid', 'account_id' => $account, 'paid_on' => $date]);
            $this->audit->record($actor, 'expense.pay', 'expenses', $id);
        }, 5);
    }

    public function transfer(array $data, int $actor): void
    {
        DB::transaction(function () use ($data, $actor): void {
            $lockOrder = [$data['from_account_id'], $data['to_account_id']];
            sort($lockOrder, SORT_NUMERIC);
            foreach ($lockOrder as $account) {
                $this->cashAccount($account);
            }
            $existing = DB::table('cash_transfers')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->actor_id === $actor && $existing->amount === (int) $data['amount']
                    && $existing->from_account_id === (int) $data['from_account_id'] && $existing->to_account_id === (int) $data['to_account_id'],
                    409, 'Kunci transfer telah digunakan.');

                return;
            }
            $id = $this->documents->create('cash_transfers', $data + ['actor_id' => $actor, 'status' => 'posted']);
            $this->ledger->post('cash_transfers', $id, 'post', $data['transfer_on'], $actor, [
                [$data['from_account_id'], -$data['amount']], [$data['to_account_id'], (int) $data['amount']],
            ]);
            $this->audit->record($actor, 'cash_transfer.post', 'cash_transfers', $id);
        }, 5);
    }

    public function reverseTransfer(int $journal, string $date, string $reason, int $actor): void
    {
        DB::transaction(function () use ($journal, $date, $reason, $actor): void {
            $entry = DB::table('journal_entries')->find($journal);
            abort_unless($entry && $entry->source_type === 'cash_transfers' && $entry->event === 'post' && $date >= $entry->entry_date, 409, 'Gunakan reversal pada dokumen sumber.');
            $transfer = $this->documents->lock('cash_transfers', $entry->source_id);
            if ($transfer->status === 'reversed') {
                return;
            }
            $this->ledger->reverse('cash_transfers', $transfer->id, 'reverse', 'post', $date, $actor, $reason);
            $this->documents->update('cash_transfers', $transfer->id, ['status' => 'reversed']);
            $this->audit->record($actor, 'cash_transfer.reverse', 'cash_transfers', $transfer->id, reason: $reason);
        }, 5);
    }

    public function statement(array $data, int $actor): void
    {
        DB::transaction(function () use ($data, $actor): void {
            $this->cashAccount($data['account_id']);
            $existing = DB::table('bank_statement_lines')->where(['account_id' => $data['account_id'], 'external_reference' => $data['external_reference']])->first();
            if ($existing) {
                abort_unless((int) $data['amount'] === $existing->amount && $data['statement_on'] === $existing->statement_on, 409, 'Referensi mutasi sudah dipakai untuk data berbeda.');

                return;
            }
            $id = $this->documents->create('bank_statement_lines', $data + ['actor_id' => $actor]);
            $this->audit->record($actor, 'bank_statement.record', 'bank_statement_lines', $id);
        }, 5);
    }

    public function deleteUnmatchedStatement(int $id, int $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $statement = $this->documents->lock('bank_statement_lines', $id);
            abort_if(DB::table('bank_matches')->where('bank_statement_line_id', $id)->exists(), 409, 'Mutasi yang sudah dicocokkan tidak bisa dihapus.');
            DB::table('bank_statement_lines')->where('id', $id)->delete();
            $this->audit->record($actor, 'bank_statement.delete', 'bank_statement_lines', $id,
                before: ['reference' => $statement->external_reference, 'amount' => $statement->amount]);
        }, 5);
    }

    public function updateUnmatchedStatement(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $statement = $this->documents->lock('bank_statement_lines', $id);
            abort_if(DB::table('bank_matches')->where('bank_statement_line_id', $id)->exists(), 409, 'Mutasi yang sudah dicocokkan tidak bisa diubah.');
            $this->cashAccount($data['account_id']);
            abort_if(DB::table('bank_statement_lines')->where('account_id', $data['account_id'])
                ->where('external_reference', $data['external_reference'])->where('id', '!=', $id)->exists(),
                409, 'Referensi mutasi sudah digunakan pada rekening ini.');
            $this->documents->update('bank_statement_lines', $id, $data);
            $this->audit->record($actor, 'bank_statement.update', 'bank_statement_lines', $id,
                before: ['reference' => $statement->external_reference, 'amount' => $statement->amount],
                after: ['reference' => $data['external_reference'], 'amount' => $data['amount']]);
        }, 5);
    }

    public function matchLine(int $statementId, int $lineId, int $amount, int $actor): void
    {
        DB::transaction(function () use ($statementId, $lineId, $amount, $actor): void {
            $statement = $this->documents->lock('bank_statement_lines', $statementId);
            $line = $this->documents->lock('journal_lines', $lineId);
            $source = DB::table('journal_entries')->where('id', $line->journal_entry_id)->first();
            abort_if($source?->source_type === 'bank_payment_matches', 409,
                'Pembayaran dengan akun perantara harus dicocokkan lewat pilihan pembayaran.');
            $key = ['bank_statement_line_id' => $statementId, 'journal_line_id' => $lineId];
            $match = DB::table('bank_matches')->where($key)->first();
            if ($match) {
                abort_unless($match->amount === $amount, 409, 'Mutasi ini sudah direkonsiliasi dengan nominal berbeda.');

                return;
            }
            $value = $line->debit - $line->credit;
            abort_unless($line->account_id === $statement->account_id && ($value > 0) === ($statement->amount > 0), 409, 'Rekening dan arah mutasi harus sama.');
            $statementMatched = DB::table('bank_matches')->where('bank_statement_line_id', $statementId)->sum('amount');
            $journalMatched = DB::table('bank_matches')->where('journal_line_id', $lineId)->sum('amount');
            abort_if($statementMatched + $amount > abs($statement->amount) || $journalMatched + $amount > abs($value), 409, 'Nominal rekonsiliasi melebihi sisa.');
            $id = $this->documents->create('bank_matches', $key + ['amount' => $amount, 'actor_id' => $actor]);
            $this->audit->record($actor, 'bank_match.create', 'bank_matches', $id);
        }, 5);
    }

    public function matchOutstandingPayment(int $statementId, int $paymentId, int $amount, int $actor): void
    {
        DB::transaction(function () use ($statementId, $paymentId, $amount, $actor): void {
            $statement = $this->documents->lock('bank_statement_lines', $statementId);
            $payment = $this->documents->lock('payments', $paymentId);
            abort_unless($payment->settlement_mode === 'outstanding' && $payment->status === 'posted'
                && $payment->account_id === $statement->account_id
                && ($payment->customer_id ? $statement->amount > 0 : $statement->amount < 0)
                && $statement->statement_on >= $payment->actual_paid_on, 409,
                'Pembayaran, rekening, arah mutasi, atau tanggal tidak cocok.');
            $statementMatched = DB::table('bank_matches')->where('bank_statement_line_id', $statementId)->sum('amount');
            $paymentMatched = DB::table('bank_payment_matches')->where('payment_id', $paymentId)->whereNull('reversed_at')->sum('amount');
            abort_unless($amount > 0 && $statementMatched + $amount <= abs($statement->amount)
                && $paymentMatched + $amount <= $payment->amount, 409, 'Nominal rekonsiliasi melebihi sisa.');

            $matchId = $this->documents->create('bank_payment_matches', [
                'bank_statement_line_id' => $statementId, 'payment_id' => $paymentId,
                'amount' => $amount, 'actor_id' => $actor,
            ]);
            $direction = $payment->customer_id ? 1 : -1;
            $clearing = $this->ledger->account($payment->customer_id ? 'outstanding_receipts' : 'outstanding_payments');
            $entry = $this->ledger->post('bank_payment_matches', $matchId, 'reconcile', $statement->statement_on, $actor, [
                [$statement->account_id, $direction * $amount, $payment->customer_id, $payment->vendor_id],
                [$clearing, -$direction * $amount, $payment->customer_id, $payment->vendor_id],
            ]);
            $cashLine = DB::table('journal_lines')->where('journal_entry_id', $entry)
                ->where('account_id', $statement->account_id)->value('id');
            $this->documents->create('bank_matches', [
                'bank_statement_line_id' => $statementId, 'journal_line_id' => $cashLine,
                'amount' => $amount, 'actor_id' => $actor,
            ]);
            if ($paymentMatched + $amount === $payment->amount) {
                $this->documents->update('payments', $paymentId, ['bank_reconciled_at' => now()]);
                $this->billing->refreshBankMatchedTargets($paymentId, $statement->statement_on);
            }
            $this->audit->record($actor, 'bank_payment_match.create', 'bank_payment_matches', $matchId,
                after: ['payment_id' => $paymentId, 'amount' => $amount]);
        }, 5);
    }

    public function reverseOutstandingMatch(int $matchId, string $date, string $reason, int $actor): void
    {
        DB::transaction(function () use ($matchId, $date, $reason, $actor): void {
            $match = $this->documents->lock('bank_payment_matches', $matchId);
            if ($match->reversed_at) {
                return;
            }
            $statement = $this->documents->lock('bank_statement_lines', $match->bank_statement_line_id);
            $payment = $this->documents->lock('payments', $match->payment_id);
            abort_unless($date >= $statement->statement_on, 409, 'Tanggal pembatalan mendahului tanggal mutasi.');
            $entry = DB::table('journal_entries')->where(['source_type' => 'bank_payment_matches',
                'source_id' => $matchId, 'event' => 'reconcile'])->first();
            abort_unless($entry, 409, 'Jurnal rekonsiliasi tidak ditemukan.');
            $cashLine = DB::table('journal_lines')->where('journal_entry_id', $entry->id)
                ->where('account_id', $statement->account_id)->value('id');
            abort_unless(DB::table('bank_matches')->where(['bank_statement_line_id' => $statement->id,
                'journal_line_id' => $cashLine])->delete() === 1, 409, 'Kecocokan mutasi tidak ditemukan.');
            $this->ledger->reverse('bank_payment_matches', $matchId, 'reverse', 'reconcile', $date, $actor, $reason);
            $this->documents->update('bank_payment_matches', $matchId, ['reversed_at' => now()]);
            $this->documents->update('payments', $payment->id, ['bank_reconciled_at' => null]);
            $this->billing->refreshBankMatchedTargets($payment->id, $date);
            $this->audit->record($actor, 'bank_payment_match.reverse', 'bank_payment_matches', $matchId,
                before: ['payment_id' => $payment->id, 'amount' => $match->amount], reason: $reason);
        }, 5);
    }

    public function applyVendorCredit(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $return = $this->documents->lock('purchase_returns', $id);
            $bill = $this->documents->lock('supplier_bills', $data['supplier_bill_id']);
            $existing = DB::table('supplier_credit_allocations')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->purchase_return_id === $id && $existing->supplier_bill_id === $bill->id && $existing->amount === (int) $data['amount'],
                    409, 'Kunci alokasi kredit sudah digunakan.');

                return;
            }
            $credit = DB::table('journal_entries as entry')->join('journal_lines as line', 'line.journal_entry_id', '=', 'entry.id')
                ->where(['entry.source_type' => 'purchase_returns', 'entry.source_id' => $id, 'entry.event' => 'return'])
                ->where('line.account_id', $this->ledger->account('vendor_credit'))->first(['line.debit', 'line.vendor_id']);
            $applied = DB::table('supplier_credit_allocations')->where('purchase_return_id', $id)->sum('amount');
            $amount = (int) $data['amount'];
            abort_unless($credit && $credit->vendor_id === $bill->vendor_id && $bill->status === 'posted'
                && $amount <= $credit->debit - $applied && $amount <= $bill->total - $bill->paid_amount - $bill->credited_amount
                && $data['allocated_on'] >= max($return->returned_on, $bill->issue_date), 409, 'Saldo kredit vendor, tagihan, atau tanggal alokasi tidak valid.');
            $allocation = $this->documents->create('supplier_credit_allocations', $data + ['purchase_return_id' => $id, 'actor_id' => $actor]);
            $this->ledger->post('supplier_credit_allocations', $allocation, 'allocate', $data['allocated_on'], $actor, [
                [$this->ledger->account('ap'), $amount, null, $bill->vendor_id],
                [$this->ledger->account('vendor_credit'), -$amount, null, $bill->vendor_id],
            ], reason: $data['reason']);
            $this->documents->update('supplier_bills', $bill->id, ['credited_amount' => $bill->credited_amount + $amount]);
            $this->audit->record($actor, 'supplier_credit.allocate', 'supplier_credit_allocations', $allocation);
        }, 5);
    }

    private function cashAccount(int $id): stdClass
    {
        $account = $this->documents->lock('accounts', $id);
        abort_unless($account->active && $account->is_cash, 409, 'Rekening kas atau bank harus aktif.');

        return $account;
    }

    private function expenseAccountId(?int $selected, string $category): int
    {
        if ($selected === null) {
            $code = match (mb_strtolower(trim($category))) {
                'prive', 'prive pemilik', 'penarikan pemilik' => 'owner_draw',
                'aset', 'aset tetap' => 'fixed_assets',
                'gaji', 'gaji karyawan' => 'salary_expense',
                default => 'operating_expense',
            };
            $selected = $this->ledger->account($code);
        }
        $account = DB::table('accounts')->where('id', $selected)->first();
        abort_unless($account && $account->active && ! $account->is_cash
            && (in_array($account->type, ['expense', 'equity'], true) || $account->code === 'fixed_assets')
            && ! in_array($account->code, ['cogs', 'reject', 'opening_balance'], true),
            422, 'Pilih akun beban, prive, atau aset tetap yang aktif.');

        return $account->id;
    }
}
