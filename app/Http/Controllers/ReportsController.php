<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Domain\Erp\MonthlyFinance;
use App\Domain\Erp\OrderMargin;
use App\Domain\Erp\Sales;
use App\Domain\Erp\SalesDocumentList;
use App\Domain\Erp\Spreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController extends Controller
{
    private const SENSITIVE_BOOKS = ['finance.view_ledger', 'finance.view_cost', 'finance.view_margin', 'finance.view_profit'];

    /**
     * Report slug => [title, permissions, column headers]. The first four are the tabs on the page; the rest stay
     * reachable by address only. Tabs that list a business page's data open to anyone who can open that page.
     *
     * @var array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    private const REPORTS = [
        'orders' => ['Penjualan', ['sales.manage'], ['Nomor', 'Pelanggan', 'Tanggal', 'Tahap', 'Nilai (Rp)']],
        'ar' => ['Piutang', ['invoice.draft', 'finance.view_ledger'], ['Invoice', 'Pelanggan', 'Jatuh tempo', 'Total (Rp)', 'Belum dibayar (Rp)']],
        'spending' => ['Pengeluaran', ['purchasing.manage', 'finance.view_ledger'], ['Nomor', 'Tanggal', 'Jenis', 'Vendor', 'Status', 'Total (Rp)']],
        'income' => ['Laba rugi', ['finance.view_profit'], ['Akun', 'Jenis', 'Jumlah (Rp)']],
        'cash' => ['Arus kas eksternal', ['finance.view_ledger'], ['Jurnal', 'Tanggal', 'Sumber', 'ID sumber', 'Kas masuk (Rp)', 'Kas keluar (Rp)']],
        'ap' => ['Aging utang vendor', ['finance.view_ledger'], ['Tagihan', 'Vendor', 'Jatuh tempo', 'Total (Rp)', 'Saldo (Rp)']],
        'trial' => ['Neraca saldo', self::SENSITIVE_BOOKS, ['Kode', 'Akun', 'Debit (Rp)', 'Kredit (Rp)', 'Saldo debit net (Rp)']],
        'balance' => ['Neraca', self::SENSITIVE_BOOKS, ['Akun', 'Jenis', 'Saldo (Rp)']],
        'ledger' => ['Buku besar', self::SENSITIVE_BOOKS, ['Jurnal', 'Tanggal', 'Akun', 'Sumber', 'ID sumber', 'Debit (Rp)', 'Kredit (Rp)']],
    ];

    /** @var list<string> */
    private const TABS = ['orders', 'ar', 'spending', 'income'];

    /** Reports open to a user holding any one of their permissions, not all of them. */
    private const ANY_PERMISSION = ['ar', 'spending'];

    /** Metrics that count documents rather than sum rupiah. */
    public const COUNT_METRICS = ['Jumlah order', 'Order selesai', 'Invoice belum lunas'];

    /** @var array<string, string> */
    private const SPENDING_KINDS = ['operasional' => 'Biaya operasional', 'tagihan' => 'Tagihan', 'biaya' => 'Biaya lain'];

    /** @var array<string, string> */
    private const SPENDING_STATUSES = ['lunas' => 'Lunas', 'bayar_sebagian' => 'Dibayar sebagian', 'belum_bayar' => 'Belum dibayar', 'dipesan' => 'Dipesan', 'dikirim' => 'Dikirim'];

    public function __construct(private SalesDocumentList $salesDocuments, private MonthlyFinance $finance) {}

    /** Keuangan: the month's money in, money out, modal and profit, with the transactions behind each figure. */
    public function dashboard(Request $request): View
    {
        Gate::authorize('finance.dashboard');
        $filters = $this->period($request);
        $tab = in_array($request->query('tab'), ['income', 'expenses', 'hpp'], true) ? $request->query('tab') : 'income';
        $summary = $this->finance->summary($filters['from'], $filters['to']);
        $lists = [
            'income' => $this->finance->income($filters['from'], $filters['to']),
            'expenses' => $this->finance->spendingRows($filters['from'], $filters['to'], false),
            'hpp' => $this->finance->spendingRows($filters['from'], $filters['to'], true),
        ];
        $counts = array_map(fn ($rows): int => $rows->count(), $lists);
        $page = max(1, (int) $request->query('page', 1));
        $rows = new LengthAwarePaginator($lists[$tab]->forPage($page, 25)->values(), $counts[$tab], 25, $page,
            ['path' => $request->url(), 'query' => $request->query()]);
        $tabTotal = $lists[$tab]->sum($tab === 'income' ? 'amount' : 'total');

        $margin = Gate::allows('finance.view_cost') && OrderMargin::supported()
            ? app(OrderMargin::class)->forPeriod($filters['from'], $filters['to']) : null;

        return view('erp.financial-dashboard', compact('filters', 'summary', 'tab', 'rows', 'counts', 'tabTotal', 'margin'));
    }

    public function show(Request $request, string $report = 'orders'): View
    {
        [$title, $filters, $headers, $query] = $this->report($request, $report);
        $metrics = $this->metrics($report, $filters, clone $query);
        $rows = $query->paginate(30)->withQueryString();
        $rows->through(fn (stdClass $row): array => $this->row($report, $row, false));
        $links = [];
        foreach (in_array($report, self::TABS, true) ? self::TABS : array_keys(self::REPORTS) as $slug) {
            if ($this->allowed($slug)) {
                $links[$slug] = self::REPORTS[$slug][0];
            }
        }
        $refreshedAt = now('Asia/Pontianak')->format('H:i');

        return view('erp.report', compact('title', 'filters', 'headers', 'rows', 'report', 'links', 'metrics', 'refreshedAt'));
    }

    public function export(Request $request, string $report, Audit $audit, Spreadsheet $spreadsheet): StreamedResponse|BinaryFileResponse
    {
        [, $filters, $headers, $query] = $this->report($request, $report);
        $data = $request->validate(['format' => ['nullable', Rule::in(['csv', 'xlsx'])]]);
        $format = $data['format'] ?? 'csv';
        $audit->record($request->user()->id, 'report.export', 'reports', after: ['report' => $report, 'format' => $format, ...$filters]);
        $rows = $query->lazy(500)->map(fn (stdClass $row): array => $this->row($report, $row, true));
        if ($format === 'xlsx') {
            $file = $spreadsheet->report($headers, $rows);

            return response()->download($file, $report.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                ->deleteFileAfterSend();
        }

        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $headers, escape: '');
            foreach ($rows as $row) {
                fputcsv($output, array_map($this->csvCell(...), (array) $row), escape: '');
            }
            fclose($output);
        }, $report.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function report(Request $request, string $report): array
    {
        abort_unless(array_key_exists($report, self::REPORTS), 404);
        [$title, $permissions, $headers] = self::REPORTS[$report];
        abort_unless($this->allowed($report), 403);
        $filters = $this->period($request);
        ['from' => $from, 'to' => $to] = $filters;
        $query = match ($report) {
            'orders' => $this->salesDocuments->query(false, ['from' => $from, 'to' => $to]),
            'cash' => $this->cash($from, $to),
            'ar' => $this->receivables(),
            'spending' => $this->finance->spending($from, $to),
            'ap' => $this->aging($report, $to),
            'ledger' => $this->journal($from, $to),
            default => $this->balances($report, $from, $to),
        };

        return [$title, $filters, $headers, $query];
    }

    /** @return array{from: string, to: string} */
    private function period(Request $request): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
        ]);
        $to = $filters['to'] ?? Documents::today();

        return ['from' => $filters['from'] ?? CarbonImmutable::parse($to)->startOfMonth()->toDateString(), 'to' => $to];
    }

    private function allowed(string $report): bool
    {
        $permissions = self::REPORTS[$report][1];

        return in_array($report, self::ANY_PERMISSION, true) ? Gate::any($permissions) : Gate::check($permissions);
    }

    /**
     * One table row in header order. On screen, status columns keep their key for the status badge; in a download
     * they become the label people read.
     *
     * @return list<mixed>
     */
    private function row(string $report, stdClass $row, bool $export): array
    {
        if ($report === 'orders') {
            $document = $this->salesDocuments->display($row);
            $stage = $document->imported ? null : $document->stage;
            if ($export) {
                $stage = $stage === null ? 'Order lama' : ($stage === 'cancelled' ? 'Ditolak' : Sales::ORDER_STAGES[$stage] ?? $stage);
            }

            return [$document->number, $document->customer, $document->document_date, $stage, $document->total];
        }
        if ($report === 'spending') {
            return [$row->number, $row->spent_on, self::SPENDING_KINDS[$row->kind], $row->vendor,
                $export ? self::SPENDING_STATUSES[$row->status] : $row->status, $row->total];
        }
        if ($report === 'income') {
            return [$row->name, $row->type === 'revenue' ? 'Pendapatan' : 'Beban', $row->signed];
        }
        if ($report === 'balance') {
            return [$row->name, ['asset' => 'Harta', 'liability' => 'Utang', 'equity' => 'Modal'][$row->type] ?? $row->type, $row->signed];
        }

        return array_values((array) $row);
    }

    /**
     * Posted customer invoices with money still owed, as of this moment. Payments and credit notes update
     * paid_amount and credited_amount on the invoice itself, so the balance is always current.
     */
    private function receivables(): Builder
    {
        $owed = 'invoice.total - invoice.paid_amount - COALESCE(invoice.credited_amount, 0)';

        return DB::table('invoices as invoice')->join('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->where('invoice.status', 'posted')->whereRaw($owed.' > 0')
            ->orderBy('invoice.due_date')->orderBy('invoice.number')
            ->select('invoice.number', 'customer.name', 'invoice.due_date', 'invoice.total')->selectRaw($owed.' as outstanding');
    }

    private function cash(string $from, string $to): Builder
    {
        return DB::table('journal_entries as entry')->join('journal_lines as line', 'line.journal_entry_id', '=', 'entry.id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')->where('account.is_cash', true)
            ->whereBetween('entry.entry_date', [$from, $to])->where('entry.source_type', '!=', 'cash_transfers')->latest('entry.entry_date')->latest('entry.id')
            ->select('entry.number', 'entry.entry_date', 'entry.source_type', 'entry.source_id')
            ->selectRaw('line.debit as cash_in, line.credit as cash_out');
    }

    private function aging(string $report, string $date): Builder
    {
        $ar = $report === 'ar';
        $table = $ar ? 'invoices' : 'supplier_bills';
        $counterparty = $ar ? 'customers' : 'vendors';
        $allocationKey = $ar ? 'invoice_id' : 'supplier_bill_id';
        $partyKey = $ar ? 'customer_id' : 'vendor_id';
        $allocations = DB::table('payment_allocations as allocation')->whereNotNull($allocationKey)
            ->where('allocation.effective_on', '<=', $date)
            ->whereNotExists(fn ($query) => $query->from('journal_entries as reversal')->selectRaw('1')
                ->whereColumn('reversal.source_id', 'allocation.payment_id')->where('reversal.source_type', 'payments')->where('reversal.event', 'reverse')
                ->where('reversal.entry_date', '<=', $date))
            ->groupBy('allocation.'.$allocationKey)->selectRaw('allocation.'.$allocationKey.' as target, SUM(allocation.amount) as paid');

        $documents = DB::table($table.' as document')->join($counterparty.' as party', 'party.id', '=', 'document.'.$partyKey)
            ->leftJoinSub($allocations, 'applied', 'applied.target', '=', 'document.id')
            ->whereIn('document.status', $ar ? ['posted', 'voided_by_reversal'] : ['posted'])->where('document.issue_date', '<=', $date)
            ->select('document.number', 'party.name', 'document.due_date', 'document.total');
        $balance = 'document.total - COALESCE(applied.paid, 0)';
        $credit = $ar
            ? DB::table('credit_notes')->where('credit_on', '<=', $date)->groupBy('invoice_id')->selectRaw('invoice_id as target, SUM(amount) as amount')
            : DB::table('supplier_credit_allocations')->where('allocated_on', '<=', $date)->groupBy('supplier_bill_id')->selectRaw('supplier_bill_id as target, SUM(amount) as amount');
        $documents->leftJoinSub($credit, 'credited', 'credited.target', '=', 'document.id');
        $balance .= ' - COALESCE(credited.amount, 0)';
        $documents->whereRaw($balance.' > 0')->selectRaw($balance.' as outstanding');
        if (! $ar) {
            $expenses = DB::table('expenses as expense')->leftJoin('vendors as vendor', 'vendor.id', '=', 'expense.vendor_id')
                ->whereIn('expense.status', ['payable', 'paid'])->where('expense.expense_on', '<=', $date)
                ->where(fn ($query) => $query->whereNull('expense.paid_on')->orWhere('expense.paid_on', '>', $date))
                ->selectRaw('expense.number, COALESCE(vendor.name, ?) as name, expense.expense_on as due_date, expense.amount as total, expense.amount as outstanding', ['Biaya internal']);
            $documents->unionAll($expenses);
        }

        return DB::query()->fromSub($documents, 'aging')->orderBy('due_date')->orderBy('number');
    }

    private function journal(string $from, string $to): Builder
    {
        return DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')->whereBetween('entry.entry_date', [$from, $to])
            ->orderBy('entry.entry_date')->orderBy('line.id')->select('entry.number', 'entry.entry_date', 'account.name', 'entry.source_type', 'entry.source_id', 'line.debit', 'line.credit');
    }

    private function balances(string $report, string $from, string $to): Builder
    {
        $lines = DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->where('entry.entry_date', '<=', $to)->groupBy('line.account_id')
            ->selectRaw('line.account_id, SUM(line.debit) as debit, SUM(line.credit) as credit');
        if ($report === 'income') {
            $lines->where('entry.entry_date', '>=', $from);
        }
        $rows = DB::table('accounts as account')->joinSub($lines, 'balance', 'balance.account_id', '=', 'account.id')
            ->orderBy('account.code')->select('account.code', 'account.name');

        if ($report === 'trial') {
            return $rows->selectRaw('balance.debit, balance.credit, balance.debit - balance.credit as signed');
        }
        if ($report === 'income') {
            return $rows->whereIn('account.type', ['revenue', 'expense'])->addSelect('account.type')
                ->selectRaw('CASE WHEN account.type = ? THEN balance.credit - balance.debit ELSE balance.debit - balance.credit END as signed', ['revenue']);
        }

        return $rows->whereIn('account.type', ['asset', 'liability', 'equity'])->addSelect('account.type')
            ->selectRaw('CASE WHEN account.type = ? THEN balance.debit - balance.credit ELSE balance.credit - balance.debit END as signed', ['asset']);
    }

    private function metrics(string $report, array $filters, Builder $query): array
    {
        if ($report === 'orders') {
            $metrics = ['Jumlah order' => 0, 'Nilai order' => 0, 'Order selesai' => 0];
            foreach ($query->lazy(500) as $row) {
                $document = $this->salesDocuments->display($row);
                if (! $document->imported && $document->stage === 'cancelled') {
                    continue;
                }
                $metrics['Jumlah order']++;
                $metrics['Nilai order'] += (int) $document->total;
                $metrics['Order selesai'] += ! $document->imported && $document->stage === 'selesai' ? 1 : 0;
            }

            return $metrics;
        }
        if ($report === 'ar') {
            $totals = DB::query()->fromSub($query->reorder(), 'open_invoices')
                ->selectRaw('COUNT(*) as invoices, COALESCE(SUM(outstanding), 0) as owed')
                ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN outstanding ELSE 0 END), 0) as late', [Documents::today()])->first();

            return ['Invoice belum lunas' => $totals->invoices, 'Total piutang' => $totals->owed, 'Lewat jatuh tempo' => $totals->late];
        }
        if ($report === 'spending') {
            $totals = DB::query()->fromSub($query->reorder(), 'spending_rows')
                ->selectRaw('COALESCE(SUM(total), 0) as total, COALESCE(SUM(unpaid), 0) as unpaid')->first();

            return ['Total pengeluaran' => $totals->total, 'Sudah dibayar' => $totals->total - $totals->unpaid, 'Belum dibayar' => $totals->unpaid];
        }
        if ($report === 'ap') {
            $rows = DB::query()->fromSub($query->reorder(), 'open_items');
            $metrics = [];
            foreach (['Belum lewat jatuh tempo' => [null, 0], 'Terlambat 1–30 hari' => [1, 30], 'Terlambat 31–60 hari' => [31, 60], 'Terlambat lebih dari 60 hari' => [61, null]] as $name => [$first, $last]) {
                $age = clone $rows;
                $date = CarbonImmutable::parse($filters['to']);
                if ($first !== null) {
                    $age->where('due_date', '<=', $date->subDays($first)->toDateString());
                }
                if ($last !== null) {
                    $age->where('due_date', '>=', $date->subDays($last)->toDateString());
                }
                $metrics[$name] = $age->sum('outstanding');
            }

            return $metrics;
        }
        if ($report === 'cash') {
            $totals = DB::query()->fromSub($query->reorder(), 'cash_movements')->selectRaw('SUM(cash_in) as incoming, SUM(cash_out) as outgoing')->first();
            $cash = DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
                ->join('accounts as account', 'account.id', '=', 'line.account_id')->where('account.is_cash', true)->where('entry.entry_date', '<=', $filters['to'])
                ->selectRaw('COALESCE(SUM(line.debit - line.credit), 0) as total')->value('total');

            return ['Kas masuk' => $totals->incoming ?? 0, 'Kas keluar' => $totals->outgoing ?? 0, 'Saldo kas sampai tanggal akhir' => $cash];
        }
        if ($report === 'income') {
            $totals = DB::query()->fromSub($query->reorder(), 'performance')
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'revenue' THEN signed ELSE 0 END), 0) as revenue")
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'expense' THEN signed ELSE 0 END), 0) as expense")->first();

            return ['Pendapatan' => $totals->revenue, 'Beban' => $totals->expense, 'Laba bersih periode' => $totals->revenue - $totals->expense];
        }
        if ($report === 'balance') {
            $scope = $this->balances('income', '0001-01-01', $filters['to']);
            $net = DB::query()->fromSub($scope->reorder(), 'performance')->selectRaw("SUM(CASE WHEN type = 'revenue' THEN signed ELSE -signed END) as net")->value('net');

            return ['Laba terakumulasi dalam ekuitas' => $net ?? 0];
        }

        return [];
    }

    private function csvCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^[\s\x00-\x1F]*[=+@-]/', $value) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
