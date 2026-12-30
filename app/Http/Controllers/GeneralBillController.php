<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Billing;
use App\Domain\Erp\Documents;
use App\Domain\Erp\GeneralBills;
use App\Domain\Erp\Ledger;
use App\Domain\Erp\OdooManualImports;
use App\Domain\Erp\Purchasing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class GeneralBillController extends Controller
{
    /**
     * Stages of a bill as the user sees them.
     *
     * @var array<string, string>
     */
    public const STAGES = ['baru' => 'Baru', 'selesai' => 'Selesai'];

    public function __construct(private GeneralBills $bills, private Purchasing $purchasing) {}

    public static function stage(object $bill): string
    {
        if ($bill->status !== 'posted') {
            return $bill->status;
        }

        return $bill->total - $bill->paid_amount - ($bill->credited_amount ?? 0) > 0 ? 'baru' : 'selesai';
    }

    public function index(Request $request, OdooManualImports $imports): View
    {
        Gate::authorize('purchasing.manage');
        if ($imports->hasPendingLegacyBills()) {
            $imports->recordLegacyBills($request->user()->id);
        }
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', Rule::in(array_keys(self::STAGES))],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $search = trim((string) ($filters['q'] ?? ''));
        $rows = DB::table('supplier_bills as bill')->join('vendors as vendor', 'vendor.id', '=', 'bill.vendor_id')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'bill.purchase_order_id')
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn ($match) => $match->where('bill.number', 'like', $term)->orWhere('vendor.name', 'like', $term)
                    ->orWhere('po.number', 'like', $term)
                    ->orWhereExists(fn ($lines) => $lines->from('supplier_bill_account_lines as line')
                        ->whereColumn('line.supplier_bill_id', 'bill.id')->where('line.description', 'like', $term)));
            })
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('bill.issue_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('bill.issue_date', '<=', $to))
            ->get(['bill.id', 'bill.number', 'bill.issue_date', 'bill.total', 'bill.paid_amount', 'bill.credited_amount', 'bill.status',
                'bill.purchase_order_id', 'po.number as spending', 'vendor.name as vendor'])
            ->map(function (object $bill): object {
                $bill->stage = self::stage($bill);
                $bill->link = route('general-bills.show', $bill->id);

                return $bill;
            });
        if ($filters['stage'] ?? null) {
            $rows = $rows->where('stage', $filters['stage']);
        }
        $rows = $rows->sortByDesc(fn (object $row): string => $row->issue_date.'|'.$row->number)->values();
        $page = max(1, (int) $request->query('page', 1));

        return view('erp.bills', [
            'bills' => new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page,
                ['path' => $request->url(), 'query' => $request->query()]),
            'search' => $search,
            'outstanding' => (int) $rows->where('stage', 'baru')->sum(fn (object $row): int => $row->total - $row->paid_amount - ($row->credited_amount ?? 0)),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('purchasing.manage');

        return $this->form(null, [[]]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $id = $this->bills->create($this->validated($request), $request->user()->id);

        return $this->issue($id, $request->user()->id);
    }

    public function repeat(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $bill = DB::table('supplier_bills')->find($id);
        abort_unless($bill, 404);
        if ($bill->purchase_order_id !== null) {
            $order = $this->purchasing->repeatSpending($bill->purchase_order_id, $request->user()->id);

            return redirect()->route('purchase-orders.show', $order)->with('status', 'Tagihan ini dari biaya operasional, jadi biaya '
                .DB::table('purchase_orders')->where('id', $order)->value('number').' dibuat ulang dengan tahap Dipesan.');
        }

        if (! DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->exists()) {
            return back()->withErrors(['repeat' => 'Tagihan '.$bill->number.' belum punya rincian. Isi rinciannya di halaman detail dulu, lalu repeat lagi.']);
        }

        return $this->issue($this->bills->repeat($id, $request->user()->id), $request->user()->id, 'Repeat tagihan');
    }

    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $data = $request->validate([
            'action' => ['required', Rule::in(['repeat'])],
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'distinct', Rule::exists('supplier_bills', 'id')],
        ], ['ids.required' => 'Centang minimal satu tagihan.']);
        $actor = $request->user()->id;
        $created = [];
        $skipped = [];
        foreach ($data['ids'] as $id) {
            $bill = DB::table('supplier_bills')->find($id, ['id', 'number', 'purchase_order_id']);
            if ($bill->purchase_order_id === null && ! DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->exists()) {
                $skipped[] = $bill->number;

                continue;
            }
            if ($bill->purchase_order_id !== null) {
                $order = $this->purchasing->repeatSpending($bill->purchase_order_id, $actor);
                $created[] = DB::table('purchase_orders')->where('id', $order)->value('number');

                continue;
            }
            $copy = $this->bills->repeat($id, $actor);
            if (Gate::allows('finance.post')) {
                try {
                    $this->bills->post($copy, $actor);
                } catch (Throwable) {
                    // The copy stays a draft; its page explains why it could not be issued.
                }
            }
            $created[] = DB::table('supplier_bills')->where('id', $copy)->value('number');
        }

        $redirect = redirect()->route('general-bills.index');
        if ($skipped !== []) {
            $redirect->withErrors(['repeat' => 'Tidak di-repeat karena belum ada rincian: '.implode(', ', $skipped).'. Isi rinciannya di halaman detail dulu.']);
        }

        return $redirect->with('status', $created === [] ? null : count($created).' repeat order dibuat: '.implode(', ', $created).'.');
    }

    public function pay(Request $request, int $id, Billing $billing): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('is_cash', true)->where('active', true)],
            'actual_paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'method' => ['required', Rule::in(['cash', 'transfer', 'other'])],
        ]);
        try {
            $billing->payBill($id, $data, $request->user()->id);
        } catch (Throwable $error) {
            return back()->withErrors(['pay' => 'Tagihan belum bisa dibayar: '.BillingController::reason($error)]);
        }

        $purchase = DB::table('supplier_bills')->where('id', $id)->value('purchase_order_id');
        if ($purchase && $request->input('return_to') === 'purchase') {
            return redirect()->to(route('purchase-orders.show', $purchase).'#tagihan')->with('status', 'Vendor dibayar. Biaya ini masuk ke Keuangan pada tanggal bayar.');
        }

        return back()->with('status', 'Tagihan dibayar dan ditandai Selesai.');
    }

    public function show(int $id): View
    {
        Gate::authorize('purchasing.manage');
        $bill = DB::table('supplier_bills as bill')->join('vendors as vendor', 'vendor.id', '=', 'bill.vendor_id')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'bill.purchase_order_id')
            ->where('bill.id', $id)->first(['bill.*', 'vendor.name as vendor_name', 'po.number as spending']);
        abort_unless($bill, 404);
        $lines = $bill->purchase_order_id === null
            ? DB::table('supplier_bill_account_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
                ->where('line.supplier_bill_id', $id)->orderBy('line.id')
                ->get(['line.description', 'line.amount', 'account.name as account'])
            : DB::table('supplier_bill_items as line')->join('purchase_order_items as item', 'item.id', '=', 'line.purchase_order_item_id')
                ->where('line.supplier_bill_id', $id)->orderBy('item.id')
                ->get(['item.name', 'line.quantity', 'item.quantity as ordered', 'item.total as ordered_total'])
                ->map(fn (object $line): object => (object) [
                    'description' => $line->name.' · '.number_format($line->quantity, 0, ',', '.').' pcs', 'account' => 'Persediaan',
                    'amount' => Ledger::portion($line->ordered_total, $line->quantity, $line->ordered),
                ]);

        $editable = GeneralBills::editable($bill);

        return view('erp.general-bill-detail', [
            'history' => app(Audit::class)->history([
                'supplier_bills' => [$id],
                'payments' => DB::table('payment_allocations')->where('supplier_bill_id', $id)->pluck('payment_id'),
            ]),
            'bill' => $bill, 'stage' => self::stage($bill), 'lines' => $lines, 'editable' => $editable,
            'formLines' => $editable ? DB::table('supplier_bill_account_lines')->where('supplier_bill_id', $id)->orderBy('id')
                ->get(['account_id', 'description', 'amount'])->map(fn (object $line): array => (array) $line)->all() : [],
            'vendors' => DB::table('vendors')->where('active', true)->orWhere('id', $bill->vendor_id)->orderBy('name')->pluck('name', 'id'),
            'accounts' => $this->accounts(),
            'outstanding' => $bill->total - $bill->paid_amount - ($bill->credited_amount ?? 0),
            'payments' => DB::table('payment_allocations as allocation')->join('payments as payment', 'payment.id', '=', 'allocation.payment_id')
                ->leftJoin('accounts as account', 'account.id', '=', 'payment.account_id')
                ->where('allocation.supplier_bill_id', $id)
                ->get(['payment.id', 'payment.number', 'payment.status', 'payment.actual_paid_on', 'allocation.amount', 'account.name as account']),
            'cashAccounts' => DB::table('accounts')->where(['is_cash' => true, 'active' => true])->orderBy('name')->pluck('name', 'id'),
        ]);
    }

    /**
     * Bills are changed on their detail page; the old edit address leads there.
     */
    public function edit(int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        abort_unless(DB::table('supplier_bills')->where('id', $id)->exists(), 404);

        return redirect()->route('general-bills.show', $id);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $bill = DB::table('supplier_bills')->find($id);
        abort_unless($bill, 404);
        if ($bill->odoo_import_row_id !== null) {
            $data = $request->validate([
                'vendor_id' => ['required', 'integer', Rule::exists('vendors', 'id')],
                'issue_date' => ['required', 'date_format:Y-m-d'],
                'due_date' => ['nullable', 'date_format:Y-m-d'],
                'total' => ['required_without:lines', 'nullable', 'integer', 'between:1,1000000000000000'],
                'lines' => ['nullable', 'array', 'max:30'],
                'lines.*' => ['array:account_id,description,amount'],
                'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
                'lines.*.description' => ['required', 'string', 'max:500'],
                'lines.*.amount' => ['required', 'integer', 'between:1,1000000000000000'],
            ]);
            $this->bills->updateHistory($id, $data, $request->user()->id);

            return redirect()->route('general-bills.show', $id)->with('status', 'Tagihan '.$bill->number.' diperbarui.');
        }
        $data = $this->validated($request);
        $data['vendor_reference'] = filled($data['vendor_reference'] ?? null)
            ? $data['vendor_reference'] : DB::table('supplier_bills')->where('id', $id)->value('vendor_reference');
        $data['due_date'] ??= $data['issue_date'];
        $this->bills->updateDraft($id, $data, $request->user()->id);

        return $this->issue($id, $request->user()->id, 'Tagihan');
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('purchasing.manage');
        $bill = DB::table('supplier_bills')->find($id);
        abort_unless($bill, 404);
        try {
            $number = $this->bills->delete($id, $request->user()->id);
        } catch (HttpException $error) {
            return back()->withErrors(['delete' => $error->getMessage()]);
        }

        return redirect()->route('general-bills.index')->with('status', 'Tagihan '.$number.' dihapus.');
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        try {
            $number = $this->bills->cancel($id, $request->user()->id, $data['reason']);
        } catch (HttpException $error) {
            return back()->withErrors(['cancel' => $error->getMessage()]);
        }

        return redirect()->route('general-bills.show', $id)->with('status', 'Tagihan '.$number.' dibatalkan. Pembukuannya sudah dibalik; dokumennya tetap tersimpan.');
    }

    public function post(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $this->bills->post($id, $request->user()->id);

        return redirect()->route('general-bills.show', $id)->with('status', 'Tagihan diterbitkan dengan tahap Baru.');
    }

    /**
     * Issue a saved bill right away when the user may post it, so it starts at "Baru"; otherwise keep it as a draft and say why.
     */
    private function issue(int $id, int $actor, string $label = 'Tagihan'): RedirectResponse
    {
        $number = DB::table('supplier_bills')->where('id', $id)->value('number');
        $redirect = redirect()->route('general-bills.show', $id);
        if (! Gate::allows('finance.post')) {
            return $redirect->with('status', $label.' '.$number.' disimpan sebagai draft. Owner perlu menerbitkannya.');
        }
        try {
            $this->bills->post($id, $actor);
        } catch (Throwable $error) {
            return $redirect->with('status', $label.' '.$number.' disimpan sebagai draft. Belum bisa diterbitkan: '.BillingController::reason($error));
        }

        return $redirect->with('status', $label.' '.$number.' dicatat dengan tahap Baru.');
    }

    private function form(?object $bill, array $lines): View
    {
        return view('erp.general-bill-form', [
            'bill' => $bill, 'lines' => $lines,
            'vendors' => DB::table('vendors')->where('active', true)->orWhere('id', $bill?->vendor_id)
                ->orderBy('name')->pluck('name', 'id'),
            'accounts' => $this->accounts(),
        ]);
    }

    private function accounts(): Collection
    {
        return DB::table('accounts')->where('active', true)->where('is_cash', false)
            ->where(fn ($query) => $query->whereIn('type', ['expense', 'equity'])->orWhere('code', 'fixed_assets'))
            ->whereNotIn('code', ['cogs', 'reject', 'opening_balance'])->orderBy('name')
            ->get(['id', 'code', 'name']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'vendor_id' => ['required', 'integer', Rule::exists('vendors', 'id')->where('active', true)],
            'vendor_reference' => ['nullable', 'string', 'max:128'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*' => ['array:account_id,description,amount'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.amount' => ['required', 'integer', 'between:1,1000000000000000'],
        ]);
    }
}
