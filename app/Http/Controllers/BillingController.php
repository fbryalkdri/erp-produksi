<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Billing;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooManualImports;
use App\Http\Controllers\Concerns\ExportsList;
use App\Http\Controllers\Concerns\ReturnsToOrder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class BillingController extends Controller
{
    use ExportsList;
    use ReturnsToOrder;

    public function __construct(private Billing $billing, private Documents $documents, private Audit $audit) {}

    /** Newest number first. Numbers run on across years (INV/2026/00180, then INV/2027/00181), so the running part decides. */
    private const NUMBER_ORDER = "CAST(REPLACE(invoice.number, RTRIM(invoice.number, '0123456789'), '') AS INTEGER) DESC";

    public function invoices(Request $request, OdooManualImports $imports): View|BinaryFileResponse
    {
        Gate::authorize('invoice.draft');
        if ($imports->hasPendingLegacyInvoices()) {
            $imports->recordLegacyInvoices($request->user()->id);
        }
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'paid' => ['nullable', Rule::in(['belum', 'lunas', 'ditolak'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $invoices = DB::table('invoices as invoice')->join('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('sales_orders as orders', 'orders.id', '=', 'invoice.sales_order_id')
            ->select('invoice.*', 'customer.name as customer', 'orders.number as order_number');
        if (filled($filters['q'] ?? null)) {
            $search = '%'.$filters['q'].'%';
            $invoices->where(fn ($query) => $query->whereLike('invoice.number', $search)->orWhereLike('customer.name', $search)->orWhereLike('orders.number', $search));
        }
        $outstanding = 'invoice.total - invoice.credited_amount - invoice.paid_amount';
        match ($filters['paid'] ?? null) {
            'belum' => $invoices->where('invoice.status', 'posted')->whereRaw($outstanding.' > 0'),
            'lunas' => $invoices->where('invoice.status', 'posted')->whereRaw($outstanding.' <= 0'),
            'ditolak' => $invoices->where('invoice.status', 'cancelled'),
            default => null,
        };
        $invoices->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('invoice.issue_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('invoice.issue_date', '<=', $to));

        if ($this->wantsExport($request)) {
            return $this->exportList($request, 'invoice', ['Nomor', 'Customer', 'Order', 'Tanggal', 'Jatuh tempo', 'Status', 'Total (Rp)', 'Belum dibayar (Rp)'],
                $invoices->orderByRaw(self::NUMBER_ORDER)->orderByDesc('invoice.id')->lazy(500)->map(function ($row): array {
                    $left = max(0, (int) $row->total - (int) $row->credited_amount - (int) $row->paid_amount);
                    $state = $row->status !== 'posted' ? (['draft' => 'Draf', 'cancelled' => 'Ditolak'][$row->status] ?? $row->status) : ($left > 0 ? 'Belum lunas' : 'Lunas');

                    return [$row->number, $row->customer, $row->order_number, $this->exportDate($row->issue_date), $this->exportDate($row->due_date), $state, (int) $row->total, $row->status === 'posted' ? $left : 0];
                }));
        }

        return view('erp.invoices', [
            'invoices' => $invoices->orderByRaw(self::NUMBER_ORDER)->orderByDesc('invoice.id')->paginate(25)->withQueryString(),
            'unpaidTotal' => (int) DB::table('invoices as invoice')->where('status', 'posted')->sum(DB::raw($outstanding)),
        ]);
    }

    /**
     * Payment state of an invoice as the invoice list shows it.
     */
    public static function paymentState(object $invoice): string
    {
        if ($invoice->status !== 'posted') {
            return $invoice->status === 'cancelled' ? 'ditolak' : $invoice->status;
        }
        $outstanding = $invoice->total - $invoice->credited_amount - $invoice->paid_amount;

        return match (true) {
            $outstanding <= 0 => 'dibayar',
            $invoice->paid_amount > 0 => 'bayar_sebagian',
            default => 'belum_bayar',
        };
    }

    public function invoice(int $id): View
    {
        Gate::authorize('invoice.draft');
        $invoice = DB::table('invoices as invoice')->join('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('sales_orders as orders', 'orders.id', '=', 'invoice.sales_order_id')
            ->where('invoice.id', $id)->select('invoice.*', 'customer.name as customer', 'orders.number as order_number')
            ->selectRaw('COALESCE(orders.address, customer.address) as address')->first();
        abort_unless($invoice, 404);

        return view('erp.invoice-detail', [
            'invoice' => $invoice, 'history' => DB::table('payment_status_history')->where('invoice_id', $id)->latest('id')->get(),
            'items' => DB::table('invoice_items')->where('invoice_id', $id)->orderBy('id')->get(),
            'creditNotes' => DB::table('credit_notes')->where('invoice_id', $id)->latest('id')->get(),
            'creditKey' => (string) Str::uuid(),
            'periodOpen' => ! DB::table('fiscal_periods')->where('starts_on', '<=', $invoice->issue_date)
                ->where('ends_on', '>=', $invoice->issue_date)->where('locked', true)->exists(),
        ]);
    }

    public function uploadInvoiceAttachment(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.draft');
        $request->validate(['attachment' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192']]);
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        $path = $request->file('attachment')->store('invoices', 'local');
        abort_if($path === false, 500, 'Lampiran invoice tidak dapat disimpan.');
        try {
            DB::transaction(function () use ($request, $id, $path): void {
                abort_unless(DB::table('invoices')->where('id', $id)->update(['attachment_path' => $path, 'updated_at' => now()]), 404);
                $this->audit->record($request->user()->id, 'invoice.attachment', 'invoices', $id);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        if ($invoice->attachment_path) {
            Storage::disk('local')->delete($invoice->attachment_path);
        }

        return back()->with('status', 'Lampiran invoice disimpan.');
    }

    public function invoiceAttachment(int $id): StreamedResponse
    {
        Gate::authorize('invoice.draft');
        $path = DB::table('invoices')->where('id', $id)->value('attachment_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function createInvoice(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.draft');
        $copyOrderItems = $request->boolean('copy_order_items');
        $data = $request->validate([
            'issue_date' => ['required', 'date_format:Y-m-d'], 'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'terms' => ['nullable', 'string', 'max:255'], 'description' => [$copyOrderItems ? 'nullable' : 'required', 'string', 'max:255'],
            'total' => ['exclude_if:copy_order_items,1', 'required', 'integer', 'between:1,1000000000000000'],
            'copy_order_items' => ['sometimes', 'boolean'],
            'items' => ['nullable', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:description,quantity,unit_price,discount'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'between:1,1000000'],
            'items.*.unit_price' => ['required', 'integer', 'between:0,1000000000'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
        ]);
        $invoice = $this->billing->createInvoice($data + ['sales_order_id' => $id], $request->user()->id);
        $number = DB::table('invoices')->where('id', $invoice)->value('number');
        $status = 'Draft invoice '.$number.' disimpan.';
        if (Gate::allows('invoice.post')) {
            // Like confirming an invoice right away: it is issued at once, and stays a draft only when it cannot be booked.
            try {
                $this->billing->postInvoice($invoice, $request->user()->id);
                $status = 'Invoice '.$number.' diterbitkan.';
            } catch (Throwable $error) {
                $status .= ' Belum bisa diterbitkan: '.self::reason($error);
            }
        }

        if ($request->input('return_to') === 'order') {
            return redirect()->to(route('sales-orders.show', $id).'#order-invoice')->with('status', $status);
        }

        return redirect()->route('invoices.show', $invoice)->with('status', $status);
    }

    public function updateInvoice(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.draft');
        $data = $request->validate([
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'terms' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:255'],
            'total' => ['required', 'integer', 'between:1,1000000000000000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:description,quantity,unit_price,discount'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'between:1,1000000'],
            'items.*.unit_price' => ['required', 'integer', 'between:0,1000000000'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
        ]);
        $this->billing->updateDraftInvoice($id, $data, $request->user()->id);

        if ($response = $this->returnToOrder($request, 'Draft invoice diperbarui.', true)) {
            return $response;
        }

        return redirect()->route('invoices.index')->with('status', 'Draft invoice diperbarui.');
    }

    /** A short reason for the user when an automatic step could not finish; unexpected errors are still reported. */
    public static function reason(Throwable $error): string
    {
        if ($error instanceof ValidationException) {
            return (string) collect($error->errors())->flatten()->first();
        }
        if ($error instanceof HttpExceptionInterface) {
            return $error->getMessage();
        }
        report($error);

        return 'periksa pengaturan akuntansi.';
    }

    public function postInvoice(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.post');
        $this->billing->postInvoice($id, $request->user()->id);

        return $this->returnToOrder($request, 'Invoice diposting.', false, '#order-invoice')
            ?? back()->with('status', 'Invoice diposting.');
    }

    public function rejectInvoice(Request $request, int $id): RedirectResponse
    {
        $invoice = DB::table('invoices')->find($id);
        abort_unless($invoice, 404);
        Gate::authorize($invoice->status === 'draft' ? 'invoice.draft' : 'finance.reverse');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']], ['reason.required' => 'Tulis alasan invoice ditolak.']);
        $this->billing->rejectInvoice($id, $data['reason'], $request->user()->id);

        return $this->returnToOrder($request, 'Invoice ditolak.', false, '#order-invoice')
            ?? back()->with('status', 'Invoice ditolak dan tetap tersimpan di daftar Invoice.');
    }

    public function cancelInvoice(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.draft');
        $this->billing->cancelInvoice($id, $request->user()->id);

        return $this->returnToOrder($request, 'Draft invoice dibatalkan.', false, '#order-invoice')
            ?? back()->with('status', 'Draft invoice dibatalkan.');
    }

    public function destroyInvoice(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('invoice.draft');
        $path = $this->billing->deleteDraftInvoice($id, $request->user()->id);
        if ($path) {
            Storage::disk('local')->delete($path);
        }

        if ($response = $this->returnToOrder($request, 'Draft invoice dihapus.', false, '#order-invoice')) {
            return $response;
        }

        return redirect()->route('invoices.index')->with('status', 'Draft invoice dihapus.');
    }

    public function payments(Request $request): View
    {
        Gate::authorize('finance.post');
        $search = $request->validate(['q' => ['nullable', 'string', 'max:120']])['q'] ?? null;
        $prefill = DB::table('invoices')->where('id', (int) $request->query('invoice'))->where('status', 'posted')
            ->whereRaw('total > paid_amount + credited_amount')
            ->first(['id', 'number', 'customer_id', DB::raw('total - paid_amount - credited_amount as outstanding')]);

        return view('erp.payments', [
            'prefill' => $prefill,
            'payments' => DB::table('payments as payment')->leftJoin('customers as customer', 'customer.id', '=', 'payment.customer_id')
                ->leftJoin('vendors as vendor', 'vendor.id', '=', 'payment.vendor_id')
                ->when(filled($search), function ($query) use ($search): void {
                    $term = '%'.$search.'%';
                    $query->where(fn ($match) => $match->where('payment.number', 'like', $term)
                        ->orWhere('customer.name', 'like', $term)->orWhere('vendor.name', 'like', $term));
                })->latest('payment.id')
                ->paginate(25, ['payment.*', 'customer.name as customer', 'vendor.name as vendor'])->withQueryString(),
            'accounts' => DB::table('accounts')->where(['active' => true, 'is_cash' => true])->orderBy('name')->pluck('name', 'id'),
            'customers' => DB::table('customers')->orderBy('name')->pluck('name', 'id'),
            'vendors' => DB::table('vendors')->orderBy('name')->pluck('name', 'id'),
            'invoices' => DB::table('invoices')->where('status', 'posted')->whereRaw('total > paid_amount + credited_amount')->orderBy('number')->pluck('number', 'id'),
            'bills' => DB::table('supplier_bills')->where('status', 'posted')->whereRaw('total > paid_amount + credited_amount')->orderBy('number')->pluck('number', 'id'),
            'key' => (string) Str::uuid(),
        ]);
    }

    public function payment(int $id): View
    {
        Gate::authorize('finance.post');
        $payment = DB::table('payments')->find($id);
        abort_unless($payment, 404);

        return view('erp.payment-detail', [
            'payment' => $payment,
            'history' => app(Audit::class)->history(['payments' => [$id]]),
            'bankMatched' => DB::table('bank_payment_matches')->where('payment_id', $id)->whereNull('reversed_at')->sum('amount'),
            'editAccounts' => $payment->status === 'draft' ? DB::table('accounts')->where(['active' => true, 'is_cash' => true])
                ->orderBy('name')->pluck('name', 'id') : collect(),
            'refunds' => DB::table('customer_refunds')->where('payment_id', $id)->orderBy('id')->get(),
            'refundAccounts' => Gate::allows('finance.reverse') ? DB::table('accounts')->where(['active' => true, 'is_cash' => true])->orderBy('name')->pluck('name', 'id') : collect(),
            'refundKey' => (string) Str::uuid(),
            'allocations' => DB::table('payment_allocations')->where('payment_id', $id)
                ->leftJoin('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
                ->leftJoin('supplier_bills', 'supplier_bills.id', '=', 'payment_allocations.supplier_bill_id')
                ->get(['payment_allocations.*', 'invoices.number as invoice_number', 'supplier_bills.number as bill_number']),
            'targets' => $payment->customer_id
                ? DB::table('invoices')->where(['customer_id' => $payment->customer_id, 'status' => 'posted'])->whereRaw('total > paid_amount + credited_amount')->pluck('number', 'id')
                : DB::table('supplier_bills')->where(['vendor_id' => $payment->vendor_id, 'status' => 'posted'])->whereRaw('total > paid_amount + credited_amount')->pluck('number', 'id'),
            'key' => (string) Str::uuid(),
        ]);
    }

    public function createPayment(Request $request): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'customer_id' => ['required_without:vendor_id', 'nullable', 'exists:customers,id'],
            'vendor_id' => ['required_without:customer_id', 'nullable', 'exists:vendors,id'],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('is_cash', true)->where('active', true)],
            'actual_paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'method' => ['required', Rule::in(['cash', 'transfer', 'other'])],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
            'proof' => ['nullable', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192'],
            'allocations' => ['nullable', 'array', 'max:50'],
            'allocations.*' => ['array:invoice_id,supplier_bill_id,amount'],
            'allocations.*.invoice_id' => ['nullable', 'distinct', 'exists:invoices,id'],
            'allocations.*.supplier_bill_id' => ['nullable', 'distinct', 'exists:supplier_bills,id'],
            'allocations.*.amount' => ['required_with:allocations.*.invoice_id,allocations.*.supplier_bill_id', 'nullable', 'integer', 'between:1,1000000000000000'],
        ]);
        abort_if(! empty($data['customer_id']) && ! empty($data['vendor_id']), 422, 'Pilih customer atau vendor.');

        $allocations = array_filter($data['allocations'] ?? [], fn (array $row): bool => ! empty($row['invoice_id']) || ! empty($row['supplier_bill_id']));
        $path = $request->file('proof')?->store('payments', 'local');
        abort_if($path === false, 500, 'Bukti pembayaran tidak dapat disimpan.');
        try {
            $id = $this->billing->createPayment(Arr::except($data, ['allocations', 'proof']) + ['proof_path' => $path], $allocations, $request->user()->id);
        } catch (Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
        if ($path && DB::table('payments')->where('id', $id)->value('proof_path') !== $path) {
            Storage::disk('local')->delete($path);
        }

        return redirect()->route('payments.show', $id);
    }

    /**
     * Record a customer payment with its proof from the sales order page, allocated to one posted invoice of the order.
     */
    public function receiveOrderPayment(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'invoice_id' => ['required', 'integer', Rule::exists('invoices', 'id')->where('sales_order_id', $id)->where('status', 'posted')],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('is_cash', true)->where('active', true)],
            'actual_paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'method' => ['required', Rule::in(['cash', 'transfer', 'other'])],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
            'proof' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192'],
        ], ['proof.required' => 'Unggah bukti pembayaran dari customer.']);
        $invoice = DB::table('invoices')->find($data['invoice_id'], ['id', 'customer_id', 'total', 'paid_amount', 'credited_amount']);
        $outstanding = $invoice->total - $invoice->paid_amount - $invoice->credited_amount;
        if ($outstanding <= 0) {
            throw ValidationException::withMessages(['amount' => 'Invoice ini sudah lunas.']);
        }

        $path = $request->file('proof')->store('payments', 'local');
        abort_if($path === false, 500, 'Bukti pembayaran tidak dapat disimpan.');
        try {
            $this->billing->receivePayment(Arr::except($data, ['invoice_id', 'proof']) + ['customer_id' => $invoice->customer_id, 'proof_path' => $path],
                [['invoice_id' => $invoice->id, 'amount' => min($data['amount'], $outstanding)]], $request->user()->id);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return redirect()->to(route('sales-orders.show', $id).'#order-payment')
            ->with('status', 'Pembayaran Rp'.number_format($data['amount'], 0, ',', '.').' dicatat.');
    }

    public function updatePayment(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('is_cash', true)->where('active', true)],
            'actual_paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'method' => ['required', Rule::in(['cash', 'transfer', 'other'])],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
        ]);
        $this->billing->updateDraftPayment($id, $data, $request->user()->id);

        if ($response = $this->returnToOrder($request, 'Draft pembayaran diperbarui.', true)) {
            return $response;
        }

        return redirect()->route('payments.index')->with('status', 'Draft pembayaran diperbarui.');
    }

    public function allocate(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'invoice_id' => ['required_without:supplier_bill_id', 'nullable', 'exists:invoices,id'],
            'supplier_bill_id' => ['required_without:invoice_id', 'nullable', 'exists:supplier_bills,id'],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
            'effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
        ]);
        $this->billing->allocate($id, $data, $request->user()->id);

        return $this->returnToOrder($request, 'Saldo pembayaran dialokasikan.', false, '#order-payment')
            ?? back()->with('status', 'Saldo pembayaran dialokasikan.');
    }

    public function paymentAction(Request $request, int $id, string $action): RedirectResponse
    {
        Gate::authorize($action === 'reverse' ? 'finance.reverse' : 'finance.post');
        $actor = $request->user()->id;
        if ($action === 'verify') {
            $this->billing->verifyPayment($id, $actor);
        } elseif ($action === 'post') {
            $this->billing->postPayment($id, $actor);
        } else {
            $data = $request->validate([
                'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
                'reason' => ['required', 'string', 'max:2000'],
            ]);
            $this->billing->reversePayment($id, $data['date'], $data['reason'], $actor);
        }

        return $this->returnToOrder($request, 'Status pembayaran diperbarui.', false, '#order-payment')
            ?? back()->with('status', 'Status pembayaran diperbarui.');
    }

    public function credit(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.reverse');
        $data = $request->validate([
            'credit_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
            'reason' => ['required', 'string', 'max:2000'], 'request_key' => ['required', 'uuid'],
        ]);
        $this->billing->creditInvoice($id, $data, $request->user()->id);

        return $this->returnToOrder($request, 'Credit note diposting.', false, '#order-invoice')
            ?? back()->with('status', 'Credit note diposting.');
    }

    public function refund(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.reverse');
        $data = $request->validate([
            'refund_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()],
            'amount' => ['required', 'integer', 'between:1,1000000000000000'],
            'account_id' => ['required', 'exists:accounts,id'],
            'reason' => ['required', 'string', 'max:2000'], 'request_key' => ['required', 'uuid'],
        ]);
        $this->billing->refundAdvance($id, $data, $request->user()->id);

        return $this->returnToOrder($request, 'Refund uang muka diposting.', false, '#order-payment')
            ?? back()->with('status', 'Refund uang muka diposting.');
    }

    public function proof(int $id): StreamedResponse
    {
        Gate::authorize('finance.post');
        $path = DB::table('payments')->where('id', $id)->value('proof_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function uploadPaymentProof(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.post');
        $request->validate(['proof' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:8192']]);
        $payment = DB::table('payments')->find($id);
        abort_unless($payment, 404);
        $path = $request->file('proof')->store('payments', 'local');
        abort_if($path === false, 500, 'Bukti pembayaran tidak dapat disimpan.');
        try {
            DB::transaction(function () use ($request, $id, $path): void {
                abort_unless(DB::table('payments')->where('id', $id)->update(['proof_path' => $path, 'updated_at' => now()]), 404);
                $this->audit->record($request->user()->id, 'payment.proof', 'payments', $id);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        if ($payment->proof_path) {
            Storage::disk('local')->delete($payment->proof_path);
        }

        return back()->with('status', 'Bukti pembayaran disimpan.');
    }

    public function deletePayment(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.reverse');

        $proofPath = DB::transaction(function () use ($request, $id): ?string {
            $payment = DB::table('payments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($payment, 404);
            abort_unless(in_array($payment->status, ['draft', 'verified'], true), 409, 'Pembayaran yang sudah diposting tidak dapat dihapus.');
            abort_if(
                DB::table('payment_allocations')->where('payment_id', $id)->exists()
                || DB::table('payment_status_history')->where('payment_id', $id)->exists()
                || DB::table('customer_refunds')->where('payment_id', $id)->exists()
                || DB::table('journal_entries')->where('source_type', 'payments')->where('source_id', $id)->exists(),
                409,
                'Pembayaran yang sudah terkait dokumen atau jurnal tidak dapat dihapus.'
            );

            DB::table('payments')->where('id', $id)->delete();
            $this->audit->record($request->user()->id, 'payment.delete', 'payments', $id, before: [
                'number' => $payment->number,
                'status' => $payment->status,
                'amount' => $payment->amount,
            ]);

            return $payment->proof_path;
        }, 5);

        if ($proofPath) {
            Storage::disk('local')->delete($proofPath);
        }

        if ($response = $this->returnToOrder($request, 'Pembayaran dihapus.', false, '#order-payment')) {
            return $response;
        }

        return redirect()->route('payments.index')->with('status', 'Pembayaran dihapus.');
    }

    public function accounting(): View
    {
        Gate::authorize('finance.manage_accounts');

        return view('erp.accounting', [
            'accounts' => DB::table('accounts')->orderBy('code')->paginate(30),
            'periods' => DB::table('fiscal_periods')->orderByDesc('starts_on')->limit(24)->get(),
            'paymentMode' => DB::table('accounting_policies')->where('id', 1)->value('payment_mode') ?? 'direct',
        ]);
    }

    public function updatePaymentMode(Request $request): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        $data = $request->validate(['payment_mode' => ['required', Rule::in(['direct', 'outstanding'])]]);
        DB::transaction(function () use ($data, $request): void {
            $policy = DB::table('accounting_policies')->where('id', 1)->lockForUpdate()->first();
            abort_unless($policy, 409, 'Pengaturan akuntansi belum tersedia.');
            DB::table('accounting_policies')->where('id', 1)->update([
                'payment_mode' => $data['payment_mode'], 'updated_at' => now(),
            ]);
            $this->audit->record($request->user()->id, 'accounting.payment_mode', 'accounting_policies', 1,
                before: ['payment_mode' => $policy->payment_mode], after: $data);
        }, 5);

        return back()->with('status', 'Alur pembayaran transfer untuk transaksi baru diperbarui.');
    }

    public function cashAccount(Request $request): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:40', 'unique:accounts'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($data, $request): void {
            $id = $this->documents->create('accounts', $data + ['type' => 'asset', 'is_cash' => true]);
            $this->audit->record($request->user()->id, 'account.create', 'accounts', $id, after: $data);
        });

        return back()->with('status', 'Rekening kas atau bank dibuat.');
    }

    public function updateCashAccount(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        DB::transaction(function () use ($request, $id, $data): void {
            $account = $this->documents->lock('accounts', $id);
            abort_unless($account->is_cash && $account->type === 'asset', 409, 'Hanya rekening kas atau bank yang dapat diubah.');
            $this->documents->update('accounts', $id, $data);
            $this->audit->record($request->user()->id, 'account.update', 'accounts', $id,
                before: ['name' => $account->name], after: $data);
        }, 5);

        return back()->with('status', 'Nama rekening diperbarui.');
    }

    public function destroyCashAccount(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        try {
            DB::transaction(function () use ($request, $id): void {
                $account = $this->documents->lock('accounts', $id);
                abort_unless($account->is_cash && $account->type === 'asset', 409, 'Hanya rekening kas atau bank yang dapat dihapus.');
                DB::table('accounts')->where('id', $id)->delete();
                $this->audit->record($request->user()->id, 'account.delete', 'accounts', $id,
                    before: ['code' => $account->code, 'name' => $account->name]);
            }, 5);
        } catch (QueryException) {
            return back()->withErrors(['delete' => 'Rekening sudah digunakan dalam transaksi atau jurnal dan tidak bisa dihapus.']);
        }

        return back()->with('status', 'Rekening dihapus.');
    }

    public function fiscalPeriod(Request $request): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        $data = $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
        DB::transaction(function () use ($data, $request): void {
            DB::table('document_sequences')->insertOrIgnore(['scope' => 'fiscal-period', 'value' => 0]);
            DB::table('document_sequences')->where('scope', 'fiscal-period')->increment('value');
            abort_if(DB::table('fiscal_periods')->where('starts_on', '<=', $data['ends_on'])->where('ends_on', '>=', $data['starts_on'])->exists(),
                409, 'Periode bertumpang tindih.');
            $id = $this->documents->create('fiscal_periods', $data);
            $this->audit->record($request->user()->id, 'period.open', 'fiscal_periods', $id, after: $data);
        }, 5);

        return back()->with('status', 'Periode dibuka.');
    }

    public function lockPeriod(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('finance.manage_accounts');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($id, $request, $data): void {
            $period = $this->documents->lock('fiscal_periods', $id);
            if (! $period->locked) {
                $this->documents->update('fiscal_periods', $id, ['locked' => true]);
                $this->audit->record($request->user()->id, 'period.lock', 'fiscal_periods', $id, reason: $data['reason']);
            }
        }, 5);

        return back()->with('status', 'Periode dikunci.');
    }
}
