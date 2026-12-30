<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Accounting;
use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooHistory;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AccountingController extends Controller
{
    public function __construct(private Accounting $accounting) {}

    public function index(Request $request): View
    {
        Gate::authorize('finance.post');
        $search = $request->validate(['q' => ['nullable', 'string', 'max:120']])['q'] ?? null;
        $statements = DB::table('bank_statement_lines as statement')->join('accounts as account', 'account.id', '=', 'statement.account_id')
            ->leftJoinSub(DB::table('bank_matches')->groupBy('bank_statement_line_id')
                ->selectRaw('bank_statement_line_id, SUM(amount) as matched'), 'matches', 'matches.bank_statement_line_id', '=', 'statement.id')
            ->latest('statement.id')->paginate(20, ['statement.*', 'account.name as account', 'matches.matched'], 'bank_page');
        $statementIds = $statements->pluck('id')->all();
        $statementAccounts = $statements->pluck('account_id')->unique()->all();

        return view('erp.finance-operations', [
            'expenses' => DB::table('expenses')->when(filled($search), function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn (Builder $match) => $match->where('number', 'like', $term)->orWhere('description', 'like', $term)
                    ->orWhere('category', 'like', $term)->orWhere('spent_by', 'like', $term));
            })->latest('id')->paginate(20, ['*'], 'expense_page')->withQueryString(),
            'statements' => $statements,
            'transfers' => DB::table('cash_transfers as transfer')->join('journal_entries as journal', function ($join): void {
                $join->on('journal.source_id', '=', 'transfer.id')->where(['journal.source_type' => 'cash_transfers', 'journal.event' => 'post']);
            })->latest('transfer.id')->limit(20)->get(['transfer.status', 'transfer.amount', 'transfer.transfer_on', 'journal.id', 'journal.number']),
            'cashLines' => DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
                ->join('accounts as account', 'account.id', '=', 'line.account_id')->where('account.is_cash', true)
                ->where('journal.source_type', '!=', 'bank_payment_matches')
                ->latest('line.id')->limit(100)->get(['line.id', 'line.debit', 'line.credit', 'journal.number', 'account.name as account']),
            'outstandingPayments' => DB::table('payments as payment')->leftJoinSub(
                DB::table('bank_payment_matches')->whereNull('reversed_at')->groupBy('payment_id')
                    ->selectRaw('payment_id, SUM(amount) as matched'), 'matches', 'matches.payment_id', '=', 'payment.id')
                ->where(['payment.settlement_mode' => 'outstanding', 'payment.status' => 'posted'])
                ->whereIn('payment.account_id', $statementAccounts)
                ->whereRaw('payment.amount > COALESCE(matches.matched, 0)')
                ->orderByDesc('payment.id')
                ->get(['payment.id', 'payment.number', 'payment.account_id', 'payment.customer_id', 'payment.vendor_id',
                    'payment.amount', 'payment.actual_paid_on', 'matches.matched']),
            'paymentMatches' => DB::table('bank_payment_matches as match')->join('payments as payment', 'payment.id', '=', 'match.payment_id')
                ->whereIn('match.bank_statement_line_id', $statementIds)
                ->whereNull('match.reversed_at')->orderByDesc('match.id')
                ->get(['match.id', 'match.bank_statement_line_id', 'match.amount', 'payment.number']),
            'accounts' => DB::table('accounts')->where(['is_cash' => true, 'active' => true])->orderBy('name')->pluck('name', 'id'),
            'expenseAccounts' => DB::table('accounts')->where('active', true)->where('is_cash', false)
                ->where(fn (Builder $query) => $query->whereIn('type', ['expense', 'equity'])->orWhere('code', 'fixed_assets'))
                ->whereNotIn('code', ['cogs', 'reject', 'opening_balance'])->orderBy('code')->get(['id', 'code', 'name']),
            'vendors' => DB::table('vendors')->where('active', true)->orderBy('name')->pluck('name', 'id'),
            'key' => (string) Str::uuid(),
        ]);
    }

    public function importedEntry(OdooHistory $imports, int $id): View
    {
        abort_unless(Gate::allows('finance.view_ledger') && Gate::allows('finance.view_cost'), 403);
        $entry = $imports->records('account.move')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->where('imported.id', $id)->first(['imported.*', 'source.encrypted_payload']);
        abort_unless($entry, 404);
        $source = $imports->decode($entry->encrypted_payload);

        return view('erp.journal-entry', [
            'entry' => $entry,
            'reminderOn' => $imports->storedDate($source['Pengingat Terakhir'] ?? null),
            'reference' => $source['Referensi'] ?? null,
            'amounts' => array_map(fn (string $column): ?string => $source[$column] ?? null, OdooHistory::MOVE_AMOUNTS),
            'statuses' => OdooHistory::MOVE_STATUSES,
            'canEdit' => Gate::allows('finance.manage_accounts'),
            'display' => fn (?string $raw): string => $imports->displayNumber($raw),
        ]);
    }

    public function updateImportedEntry(Request $request, OdooHistory $imports, int $id): RedirectResponse
    {
        abort_unless(Gate::allows('finance.view_ledger') && Gate::allows('finance.view_cost') && Gate::allows('finance.manage_accounts'), 403);
        $amount = ['nullable', 'numeric', 'between:-1000000000000000,1000000000000000'];
        $data = $request->validate([
            'number' => ['required', 'string', 'max:120'],
            'partner' => ['required', 'string', 'max:255'],
            'document_date' => ['required', 'date_format:Y-m-d'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'reminder_on' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:255'],
            'untaxed' => $amount,
            'total' => ['required', ...array_slice($amount, 1)],
            'outstanding' => $amount,
            'status' => ['nullable', Rule::in(array_keys(OdooHistory::MOVE_STATUSES))],
        ]);
        DB::transaction(fn () => $imports->updateMove($id, $data + ['due_on' => null, 'reminder_on' => null, 'reference' => null, 'untaxed' => null, 'outstanding' => null, 'status' => null], $request->user()->id), 5);

        return redirect()->route('accounting.journals')->with('status', 'Entri jurnal diperbarui.');
    }

    public function journals(Request $request, OdooHistory $imports): View
    {
        abort_unless(Gate::any(['finance.view_ledger', 'finance.manage_accounts', 'import.manage']), 403);
        $canReadEntries = Gate::allows('finance.view_ledger');
        $canReadAmounts = $canReadEntries && Gate::allows('finance.view_cost');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
        ]);

        $entries = null;
        if ($canReadEntries) {
            $local = DB::table('journal_entries')->select('id', 'number', 'entry_date')
                ->selectRaw('NULL as partner, NULL as due_on, NULL as encrypted_payload, 0 as imported, ? as status', ['posted']);
            if ($canReadAmounts) {
                $sources = $imports->records('account.move')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                    ->select('imported.id', 'imported.reference as number')->selectRaw('DATE(imported.recorded_at) as entry_date')
                    ->addSelect('imported.name as partner', 'imported.due_on', 'source.encrypted_payload')->selectRaw('1 as imported')
                    ->addSelect('imported.source_status as status');
                $local->unionAll($sources);
            }
            $query = DB::query()->fromSub($local, 'entries');
            if (filled($filters['q'] ?? null)) {
                $term = '%'.$filters['q'].'%';
                $query->where(fn (Builder $search) => $search->whereLike('number', $term)->orWhereLike('partner', $term));
            }
            if (filled($filters['from'] ?? null)) {
                $query->where('entry_date', '>=', $filters['from']);
            }
            if (filled($filters['to'] ?? null)) {
                $query->where('entry_date', '<=', $filters['to']);
            }
            $entries = $query->orderByDesc('entry_date')->orderBy('imported')->orderByDesc('id')->paginate(25)->withQueryString();
            $entries->through(function (stdClass $entry) use ($imports): stdClass {
                $source = $entry->encrypted_payload === null ? [] : $imports->decode($entry->encrypted_payload);
                $entry->document_total = $imports->displayNumber($source['Total dalam Mata Uang yang Ditanda-Tangani'] ?? null);
                $entry->outstanding = $imports->displayNumber($source['Jumlah Belum Bayar Ditandatangani'] ?? null);
                $entry->status = match ($entry->status) {
                    'Paid' => 'paid', 'Not Paid' => 'unpaid', 'Partial' => 'partial', 'Reversed' => 'reversed',
                    null => '—', default => OdooHistory::MOVE_STATUSES[$entry->status] ?? $entry->status,
                };
                unset($entry->encrypted_payload);

                return $entry;
            });
        }

        return view('erp.journals', [
            'journals' => $imports->records('account.journal')->orderBy('imported.name')->get(['imported.name', 'imported.source_status']),
            'entries' => $entries,
            'canReadAmounts' => $canReadAmounts,
            'filters' => $filters,
        ]);
    }

    public function createExpense(Request $request): View
    {
        Gate::authorize('finance.post');

        return view('erp.expense-form', [
            'types' => Accounting::EXPENSE_TYPES,
            'statuses' => Accounting::EXPENSE_STATUSES,
            'people' => DB::table('users')->where('active', true)->orderBy('name')->pluck('name'),
            'accounts' => DB::table('accounts')->where(['is_cash' => true, 'active' => true])->orderBy('name')->pluck('name', 'id'),
            'spender' => $request->user()->name,
        ]);
    }

    public function recordExpense(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'expense_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'description' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:100'],
            'spent_by' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in(array_keys(Accounting::EXPENSE_STATUSES))],
            'paid_from' => ['nullable', 'required_if:status,paid', 'integer',
                Rule::exists('accounts', 'id')->where('is_cash', true)->where('active', true)],
            'amount' => ['required', 'integer', 'between:1,1000000000000'],
        ], [
            'paid_from.required_if' => 'Pilih kas atau bank yang dipakai untuk membayar.',
        ]);
        $status = $data['status'];
        $paidFrom = $data['paid_from'] ?? null;
        unset($data['status'], $data['paid_from']);
        $data['description'] = trim($data['description']);
        $data['category'] = trim($data['category']);
        $data['spent_by'] = trim($data['spent_by']);
        $this->accounting->recordExpense($data, $status, $paidFrom, $request->user()->id);

        return redirect()->route('purchase-orders.index')->with('status', 'Pengeluaran "'.$data['description'].'" tersimpan.');
    }

    public function expense(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'category' => ['required', 'string', 'max:100'], 'description' => ['required', 'string', 'max:255'],
            'expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'spent_by' => ['nullable', 'string', 'max:120'],
            'vendor_id' => ['nullable', 'exists:vendors,id'], 'expense_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'amount' => ['required', 'integer', 'between:1,1000000000000'],
            'proof' => ['nullable', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192'],
        ]);
        $path = $request->file('proof')?->store('expenses', 'local');
        abort_if($path === false, 500, 'Bukti biaya tidak dapat disimpan.');
        unset($data['proof']);
        try {
            $this->accounting->expense($data + ['proof_path' => $path], $request->user()->id);
        } catch (Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return back()->with('status', 'Draft biaya disimpan.');
    }

    public function destroyExpense(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $path = $this->accounting->deleteDraftExpense($id, $request->user()->id);
        if ($path) {
            Storage::disk('local')->delete($path);
        }

        return back()->with('status', 'Draft biaya dihapus.');
    }

    public function updateExpense(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'category' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:255'],
            'expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'spent_by' => ['nullable', 'string', 'max:120'],
            'vendor_id' => ['nullable', 'exists:vendors,id'],
            'expense_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'amount' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $this->accounting->updateDraftExpense($id, $data, $request->user()->id);

        return back()->with('status', 'Draft biaya diperbarui.');
    }

    public function approveExpense(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $this->accounting->approveExpense($id, $request->user()->id);

        return back()->with('status', 'Biaya diposting sebagai utang.');
    }

    public function payExpense(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
        ]);
        $this->accounting->payExpense($id, $data['account_id'], $data['paid_on'], $request->user()->id);

        return back()->with('status', 'Pembayaran biaya diposting.');
    }

    public function proof(int $id): StreamedResponse
    {
        Gate::authorize('finance.post');
        $path = DB::table('expenses')->where('id', $id)->value('proof_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function uploadProof(Request $request, int $id, Audit $audit): RedirectResponse
    {
        Gate::authorize('finance.post');
        $request->validate(['proof' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192']]);
        $expense = DB::table('expenses')->find($id);
        abort_unless($expense, 404);
        $path = $request->file('proof')->store('expenses', 'local');
        abort_if($path === false, 500, 'Bukti pengeluaran tidak dapat disimpan.');
        try {
            DB::transaction(function () use ($request, $id, $path, $audit): void {
                abort_unless(DB::table('expenses')->where('id', $id)->update(['proof_path' => $path, 'updated_at' => now()]), 404);
                $audit->record($request->user()->id, 'expense.proof', 'expenses', $id);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        if ($expense->proof_path) {
            Storage::disk('local')->delete($expense->proof_path);
        }

        return back()->with('status', 'Bukti pengeluaran disimpan.');
    }

    public function transfer(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'], 'amount' => ['required', 'integer', 'between:1,1000000000000'],
            'from_account_id' => ['required', 'exists:accounts,id'], 'to_account_id' => ['required', 'different:from_account_id', 'exists:accounts,id'],
            'transfer_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
        ]);
        $this->accounting->transfer($data, $request->user()->id);

        return back()->with('status', 'Transfer internal diposting.');
    }

    public function reverse(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.reverse');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()], 'reason' => ['required', 'string', 'max:2000'],
        ]);
        $this->accounting->reverseTransfer($id, $data['date'], $data['reason'], $request->user()->id);

        return back()->with('status', 'Reversal transfer diposting.');
    }

    public function statement(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'], 'external_reference' => ['required', 'string', 'max:128'],
            'statement_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()], 'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'between:-1000000000000,1000000000000', 'not_in:0'],
        ]);
        $this->accounting->statement($data, $request->user()->id);

        return back()->with('status', 'Mutasi statement disimpan untuk rekonsiliasi.');
    }

    public function importStatement(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'],
            'statement' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);
        $file = $request->file('statement')->openFile();
        $headers = $file->fgetcsv(',', '"', '');
        $expected = ['external_reference', 'statement_on', 'description', 'amount'];
        if (is_array($headers)) {
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        }
        if ($headers !== $expected) {
            throw ValidationException::withMessages(['statement' => 'Header CSV harus external_reference,statement_on,description,amount.']);
        }
        $rows = [];
        $line = 1;
        while (! $file->eof()) {
            $line++;
            $values = $file->fgetcsv(',', '"', '');
            if ($values === [null] || $values === false) {
                continue;
            }
            if (count($values) !== count($expected) || count($rows) >= 2000) {
                throw ValidationException::withMessages(['statement' => 'Format baris '.$line.' tidak cocok atau file melebihi 2.000 mutasi.']);
            }
            $validator = Validator::make(array_combine($expected, $values), [
                'external_reference' => ['required', 'string', 'max:128'],
                'statement_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
                'description' => ['required', 'string', 'max:255'],
                'amount' => ['required', 'integer', 'between:-1000000000000,1000000000000', 'not_in:0'],
            ]);
            if ($validator->fails()) {
                throw ValidationException::withMessages(['statement' => 'Baris '.$line.': '.$validator->errors()->first()]);
            }
            $rows[] = $validator->validated() + ['account_id' => $data['account_id']];
        }

        DB::transaction(function () use ($rows, $request): void {
            foreach ($rows as $row) {
                $this->accounting->statement($row, $request->user()->id);
            }
        }, 5);

        return back()->with('status', count($rows).' baris mutasi diperiksa dan dimasukkan untuk rekonsiliasi.');
    }

    public function matchLine(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'journal_line_id' => ['required', 'exists:journal_lines,id'], 'amount' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $this->accounting->matchLine($id, $data['journal_line_id'], $data['amount'], $request->user()->id);

        return back()->with('status', 'Kecocokan bank tersimpan.');
    }

    public function matchPayment(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'payment_id' => ['required', 'integer', 'exists:payments,id'],
            'amount' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $this->accounting->matchOutstandingPayment($id, $data['payment_id'], $data['amount'], $request->user()->id);

        return back()->with('status', 'Pembayaran dicocokkan dan mutasi bank diposting.');
    }

    public function reversePaymentMatch(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.reverse');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $this->accounting->reverseOutstandingMatch($id, $data['date'], $data['reason'], $request->user()->id);

        return back()->with('status', 'Kecocokan bank dibatalkan dengan jurnal pembalik.');
    }

    public function destroyStatement(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $this->accounting->deleteUnmatchedStatement($id, $request->user()->id);

        return back()->with('status', 'Mutasi bank yang belum dicocokkan dihapus.');
    }

    public function updateStatement(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'], 'external_reference' => ['required', 'string', 'max:128'],
            'statement_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'between:-1000000000000,1000000000000', 'not_in:0'],
        ]);
        $this->accounting->updateUnmatchedStatement($id, $data, $request->user()->id);

        return back()->with('status', 'Mutasi bank diperbarui.');
    }
}
