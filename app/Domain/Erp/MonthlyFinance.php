<?php

namespace App\Domain\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Month-by-month money figures shared by the Keuangan page and the Laporan summary.
 */
class MonthlyFinance
{
    public function __construct(private OdooHistory $history) {}

    /**
     * The month at a glance, cash based: money received from customers (after refunds), what was spent buying
     * cup and lid stock (Biaya Operasional, the modal), every other bill and cost, and what is left.
     * Old invoices from the previous system only carry their paid part, counted on the invoice date.
     *
     * @return array{income: int, refunds: int, old_income: int, modal: int, spending: int, gross: int, net: int}
     */
    public function summary(string $from, string $to): array
    {
        $received = (int) DB::table('payments')->whereNotNull('customer_id')->where('status', 'posted')
            ->whereBetween('actual_paid_on', [$from, $to])->sum('amount');
        $refunds = (int) DB::table('customer_refunds')->whereBetween('refund_on', [$from, $to])->sum('amount');
        $oldIncome = $this->oldInvoices($from, $to)->get()->sum(fn (object $row): int => $this->oldPaid($row->encrypted_payload));
        $spent = DB::query()->fromSub($this->spending($from, $to)->reorder(), 'spending_rows')
            ->selectRaw("COALESCE(SUM(CASE WHEN kind = 'operasional' THEN total ELSE 0 END), 0) as modal")
            ->selectRaw("COALESCE(SUM(CASE WHEN kind = 'operasional' THEN 0 ELSE total END), 0) as other")->first();
        $income = $received + $oldIncome - $refunds;
        $gross = $income - (int) $spent->modal;

        return ['income' => $income, 'refunds' => $refunds, 'old_income' => $oldIncome, 'modal' => (int) $spent->modal,
            'spending' => (int) $spent->other, 'gross' => $gross, 'net' => $gross - (int) $spent->other];
    }

    /**
     * Every rupiah behind "Pemasukan bersih", newest first: customer payments, refunds (negative), and the paid
     * part of old invoices from the previous system.
     *
     * @return Collection<int, object{date: string, number: string, customer: ?string, kind: string, amount: int, url: ?string}>
     */
    public function income(string $from, string $to): Collection
    {
        $payments = DB::table('payments as payment')->leftJoin('customers as customer', 'customer.id', '=', 'payment.customer_id')
            ->whereNotNull('payment.customer_id')->where('payment.status', 'posted')->whereBetween('payment.actual_paid_on', [$from, $to])
            ->get(['payment.id', 'payment.number', 'payment.actual_paid_on as date', 'payment.amount', 'payment.method', 'customer.name as customer'])
            ->map(fn (object $row): object => (object) ['date' => $row->date, 'number' => $row->number, 'customer' => $row->customer,
                'kind' => 'Pembayaran'.($row->method ? ' · '.$row->method : ''), 'amount' => (int) $row->amount, 'url' => route('payments.show', $row->id)]);
        $refunds = DB::table('customer_refunds as refund')->leftJoin('payments as payment', 'payment.id', '=', 'refund.payment_id')
            ->leftJoin('customers as customer', 'customer.id', '=', 'payment.customer_id')->whereBetween('refund.refund_on', [$from, $to])
            ->get(['refund.number', 'refund.refund_on as date', 'refund.amount', 'refund.payment_id', 'customer.name as customer'])
            ->map(fn (object $row): object => (object) ['date' => $row->date, 'number' => $row->number, 'customer' => $row->customer,
                'kind' => 'Refund', 'amount' => -(int) $row->amount, 'url' => $row->payment_id ? route('payments.show', $row->payment_id) : null]);
        $old = $this->oldInvoices($from, $to)->addSelect('imported.reference', 'imported.name', 'imported.recorded_at')->get()
            ->map(function (object $row): object {
                return (object) ['date' => substr((string) $row->recorded_at, 0, 10), 'number' => $row->reference, 'customer' => $row->name,
                    'kind' => 'Invoice sistem lama', 'amount' => $this->oldPaid($row->encrypted_payload), 'url' => null];
            })->filter(fn (object $row): bool => $row->amount > 0);

        return $payments->concat($refunds)->concat($old)->sortBy([['date', 'desc'], ['number', 'desc']])->values();
    }

    /** @return Collection<int, object> spending rows of one side: the cup and lid purchases (modal) or everything else */
    public function spendingRows(string $from, string $to, bool $modal): Collection
    {
        return $this->spending($from, $to)->where('kind', $modal ? '=' : '!=', 'operasional')->get();
    }

    /**
     * Money going out in the period, counted when it is paid: Biaya Operasional (cup and lid purchases) on the day
     * their bill is paid, bills not tied to a purchase, and other recorded costs. A purchase is counted once, through
     * itself, never again through the bill it created; one still unpaid is not spending yet. Old purchases carried
     * over from the previous system were paid there, on their order date.
     */
    public function spending(string $from, string $to): Builder
    {
        $bills = DB::table('supplier_bills')->where('status', 'posted')->whereNotNull('purchase_order_id')->groupBy('purchase_order_id')
            ->selectRaw('purchase_order_id, SUM(paid_amount + COALESCE(credited_amount, 0)) as settled');
        $paid = DB::table('payment_allocations as allocation')->join('payments as payment', 'payment.id', '=', 'allocation.payment_id')
            ->join('supplier_bills as paid_bill', 'paid_bill.id', '=', 'allocation.supplier_bill_id')
            ->whereNotNull('paid_bill.purchase_order_id')->where('payment.status', 'posted')
            ->whereBetween('payment.actual_paid_on', [$from, $to])->groupBy('paid_bill.purchase_order_id')
            ->selectRaw('paid_bill.purchase_order_id, SUM(allocation.amount) as amount, MAX(payment.actual_paid_on) as paid_on');
        $hasHistory = Schema::hasColumn('purchase_orders', 'is_history');
        $history = $hasHistory ? 'purchase.is_history = 1' : '1 = 0';
        $purchases = DB::table('purchase_orders as purchase')->leftJoin('vendors as vendor', 'vendor.id', '=', 'purchase.vendor_id')
            ->leftJoinSub($bills, 'bill', 'bill.purchase_order_id', '=', 'purchase.id')
            ->leftJoinSub($paid, 'paid', 'paid.purchase_order_id', '=', 'purchase.id')
            ->whereNotIn('purchase.status', ['draft', 'cancelled'])
            ->where(fn (Builder $query) => $query->whereNotNull('paid.purchase_order_id')
                ->when($hasHistory, fn (Builder $old) => $old->orWhere(fn (Builder $carried) => $carried
                    ->where('purchase.is_history', true)->whereBetween('purchase.order_date', [$from, $to]))))
            ->select('purchase.id', 'purchase.number')
            ->selectRaw("CASE WHEN {$history} THEN purchase.order_date ELSE paid.paid_on END as spent_on")
            ->selectRaw("'operasional' as kind")->addSelect('vendor.name as vendor')
            ->selectRaw("CASE WHEN {$history} OR COALESCE(bill.settled, 0) >= purchase.total THEN 'lunas' ELSE 'bayar_sebagian' END as status")
            ->selectRaw("CASE WHEN {$history} THEN purchase.total ELSE paid.amount END as total")
            ->selectRaw("CASE WHEN {$history} OR COALESCE(bill.settled, 0) >= purchase.total THEN 0 ELSE purchase.total - COALESCE(bill.settled, 0) END as unpaid");
        $settled = 'bill.paid_amount + COALESCE(bill.credited_amount, 0)';
        $otherBills = DB::table('supplier_bills as bill')->leftJoin('vendors as vendor', 'vendor.id', '=', 'bill.vendor_id')
            ->where('bill.status', 'posted')->whereNull('bill.purchase_order_id')->whereBetween('bill.issue_date', [$from, $to])
            ->select('bill.id', 'bill.number', 'bill.issue_date as spent_on')->selectRaw("'tagihan' as kind")->addSelect('vendor.name as vendor')
            ->selectRaw("CASE WHEN {$settled} >= bill.total THEN 'lunas' WHEN {$settled} > 0 THEN 'bayar_sebagian' ELSE 'belum_bayar' END as status")
            ->addSelect('bill.total')->selectRaw("CASE WHEN {$settled} >= bill.total THEN 0 ELSE bill.total - {$settled} END as unpaid");
        $costs = DB::table('expenses as expense')->leftJoin('vendors as vendor', 'vendor.id', '=', 'expense.vendor_id')
            ->whereIn('expense.status', ['payable', 'paid'])->whereBetween('expense.expense_on', [$from, $to])
            ->select('expense.id', 'expense.number', 'expense.expense_on as spent_on')->selectRaw("'biaya' as kind")->addSelect('vendor.name as vendor')
            ->selectRaw("CASE WHEN expense.paid_on IS NULL THEN 'belum_bayar' ELSE 'lunas' END as status")
            ->selectRaw('expense.amount as total, CASE WHEN expense.paid_on IS NULL THEN expense.amount ELSE 0 END as unpaid');

        return DB::query()->fromSub($purchases->unionAll($otherBills)->unionAll($costs), 'spending')
            ->orderByDesc('spent_on')->orderByDesc('number');
    }

    private function oldInvoices(string $from, string $to): Builder
    {
        return $this->history->records('account.move')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->where('imported.reference', 'like', 'INV/%')
            ->where(fn (Builder $query) => $query->whereNull('imported.source_status')->orWhere('imported.source_status', '!=', 'Reversed'))
            ->whereBetween(DB::raw('DATE(imported.recorded_at)'), [$from, $to])->select('source.encrypted_payload');
    }

    private function oldPaid(string $payload): int
    {
        $fields = $this->history->decode($payload);
        $total = (float) ($fields[OdooHistory::MOVE_AMOUNTS['total']] ?? 0);
        $open = (float) ($fields[OdooHistory::MOVE_AMOUNTS['outstanding']] ?? 0);

        return (int) round(max(0, $total - $open));
    }
}
