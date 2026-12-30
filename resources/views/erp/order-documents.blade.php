@if(!in_array($document->status, ['draft', 'cancelled'], true))
    @php($canStartWork = auth()->user()->can('production.manage') && $document->status !== 'selesai' && $workTargets->isNotEmpty())
    @php($workFailed = $errors->hasAny(['sales_order_item_id', 'target_quantity', 'assigned_to', 'requires_design', 'design']))
    @php($invoiceFailed = $errors->hasAny(['issue_date', 'due_date', 'terms', 'total', 'description', 'copy_order_items']))
    <div class="order-documents no-print">
        @if(auth()->user()->canAny(['production.manage', 'production.view']))
        <dialog class="doc-dialog" id="order-production" aria-labelledby="order-production-title" @if($workFailed) data-autoopen @endif>
            <div class="panel-heading">
                <h2 id="order-production-title">Produksi</h2>
                <div class="dialog-actions">@if($canStartWork)<button type="button" class="secondary" data-toggle-panel="new-work-order" aria-controls="new-work-order" aria-expanded="false">@include('erp.icon', ['name' => 'plus'])Buat work order</button>@endif<button type="button" class="icon-button neutral" data-close-dialog title="Tutup"><span class="sr-only">Tutup</span>@include('erp.icon', ['name' => 'x'])</button></div>
            </div>
            @if($canStartWork)<div class="add-items" id="new-work-order" @unless($workFailed) hidden @endunless>@include('erp.work-order-form', ['inline' => true])</div>@endif
            <ul class="doc-list">@forelse($jobs as $job)
                <li><a href="{{ route('sales-orders.linked', [$document->id, 'work-order', $job->id]) }}">{{ $job->number }}</a><span class="muted">{{ $job->item_name }} · Target {{ number_format($job->target_quantity, 0, ',', '.') }} pcs</span>@include('erp.status', ['status' => \App\Domain\Erp\WorkStage::status($job)])</li>
            @empty<li class="muted">Belum ada work order.</li>@endforelse</ul>
        </dialog>
        @endif
        @if(auth()->user()->canAny(['delivery.manage', 'delivery.view']))
        <dialog class="doc-dialog" id="order-delivery" aria-labelledby="order-delivery-title" @if($errors->hasAny(['items', 'courier', 'dispatch_on', 'delivery_cost']) && ! old('edit_line')) data-autoopen @endif>
            @include('erp.delivery-draft', ['inline' => true, 'closeButton' => true])
            <ul class="doc-list">@forelse($shipments as $shipment)
                <li><a href="{{ route('sales-orders.delivery', [$document->id, $shipment->id]) }}">{{ $shipment->number }}</a><span class="muted">{{ $shipment->courier ?? '' }}</span>@include('erp.status', ['status' => $shipment->status])</li>
            @empty<li class="muted">Belum ada surat jalan.</li>@endforelse</ul>
        </dialog>
        @endif
        @can('invoice.draft')
            <dialog class="doc-dialog" id="order-invoice" aria-labelledby="order-invoice-title" @if($invoiceFailed) data-autoopen @endif>
                <div class="panel-heading">
                    <h2 id="order-invoice-title">Invoice</h2>
                    <div class="dialog-actions"><button type="button" class="secondary" data-toggle-panel="new-invoice" aria-controls="new-invoice" aria-expanded="false">@include('erp.icon', ['name' => 'plus'])Buat invoice</button><button type="button" class="icon-button neutral" data-close-dialog title="Tutup"><span class="sr-only">Tutup</span>@include('erp.icon', ['name' => 'x'])</button></div>
                </div>
                <div class="add-items" id="new-invoice" @unless($invoiceFailed) hidden @endunless>
                    <form class="doc-form" method="post" action="{{ route('invoices.store', $document->id) }}" data-full-invoice-form>@csrf<input type="hidden" name="return_to" value="order">
                        <label>Tanggal invoice <input name="issue_date" type="date" value="{{ old('issue_date', \App\Domain\Erp\Documents::today()) }}" required></label>
                        <label>Jatuh tempo <input name="due_date" type="date" value="{{ old('due_date', \App\Domain\Erp\Sales::paymentDueOn($summary->shipped_on ?? null) ?? \Carbon\CarbonImmutable::parse(\App\Domain\Erp\Documents::today())->addDays(\App\Domain\Erp\Sales::PAYMENT_TERM_DAYS)->toDateString()) }}" required></label>
                        <input type="hidden" name="terms" value="{{ old('terms', $document->terms ?: \App\Domain\Erp\Sales::PAYMENT_TERM_DAYS.' hari setelah pengantaran') }}">
                        <label class="check doc-check"><input type="checkbox" name="copy_order_items" value="1" @checked($invoiceFailed ? old('copy_order_items') : true)> Tagih seluruh item order (Rp{{ number_format($document->total, 0, ',', '.') }})</label>
                        <label data-partial-invoice>Nominal (Rp) <input name="total" type="number" min="1" value="{{ old('total') }}" data-invoice-total></label>
                        <label data-partial-invoice class="doc-wide">Deskripsi <input name="description" value="{{ old('description') }}" maxlength="255" data-invoice-description placeholder="Contoh: DP 50% order"></label>
                        <p class="muted small-text doc-wide" data-full-invoice-hint hidden>Nominal dan deskripsi diisi otomatis dari item order.</p>
                        <div class="doc-actions"><button type="button" class="secondary" data-toggle-panel="new-invoice">Batal</button><button>{{ auth()->user()->can('invoice.post') ? 'Terbitkan invoice' : 'Simpan draft invoice' }}</button></div>
                    </form>
                </div>
                <ul class="doc-list">@forelse($invoices as $invoice)
                    <li><a href="{{ route('sales-orders.linked', [$document->id, 'invoice', $invoice->id]) }}">{{ $invoice->number }}</a><span class="muted tabular">Rp{{ number_format($invoice->total, 0, ',', '.') }}</span>@include('erp.status', ['status' => $invoice->status === 'cancelled' ? 'ditolak' : $invoice->status])</li>
                @empty<li class="muted">Belum ada invoice. Invoice terbit otomatis saat barang diterima customer; buat manual untuk DP.</li>@endforelse</ul>
            </dialog>
        @endcan
        @if(auth()->user()->can('finance.post') && (in_array($summary->stage ?? null, ['pengantaran', 'selesai'], true) || $payableInvoices->isNotEmpty() || $orderPayments->isNotEmpty()))
            @php($payNow = (int) request('bayar'))
            @php($paymentFailed = $errors->hasAny(['invoice_id', 'account_id', 'actual_paid_on', 'method', 'amount', 'proof']) || ($payNow > 0 && $payableInvoices->contains('id', $payNow)))
            <dialog class="doc-dialog" id="order-payment" aria-labelledby="order-payment-title" @if($paymentFailed) data-autoopen @endif>
                <div class="panel-heading">
                    <h2 id="order-payment-title">Pembayaran</h2>
                    <div class="dialog-actions">@if($payableInvoices->isNotEmpty())<button type="button" class="secondary" data-toggle-panel="new-payment" aria-controls="new-payment" aria-expanded="false">@include('erp.icon', ['name' => 'plus'])Terima pembayaran</button>@endif<button type="button" class="icon-button neutral" data-close-dialog title="Tutup"><span class="sr-only">Tutup</span>@include('erp.icon', ['name' => 'x'])</button></div>
                </div>
                @if($payableInvoices->isNotEmpty())
                    <div class="add-items" id="new-payment" @unless($paymentFailed) hidden @endunless>
                        <form class="doc-form" method="post" enctype="multipart/form-data" action="{{ route('sales-orders.payments.store', $document->id) }}">@csrf
                            <input type="hidden" name="request_key" value="{{ old('request_key', $paymentKey) }}">
                            <label>Invoice <select name="invoice_id" required data-payment-invoice>@foreach($payableInvoices as $payable)<option value="{{ $payable->id }}" data-outstanding="{{ $payable->outstanding }}" @selected((string) old('invoice_id', $payNow ?: null) === (string) $payable->id)>{{ $payable->number }} · sisa Rp{{ number_format($payable->outstanding, 0, ',', '.') }}</option>@endforeach</select></label>
                            <label>Nominal diterima (Rp) <input type="number" name="amount" min="1" required value="{{ old('amount', ($payableInvoices->firstWhere('id', $payNow) ?? $payableInvoices->first())->outstanding) }}" data-payment-amount></label>
                            <label>Tanggal bayar <input type="date" name="actual_paid_on" required max="{{ \App\Domain\Erp\Documents::today() }}" value="{{ old('actual_paid_on', \App\Domain\Erp\Documents::today()) }}"></label>
                            <label>Metode <select name="method">@foreach(['transfer' => 'Transfer', 'cash' => 'Tunai', 'other' => 'Lainnya'] as $value => $label)<option value="{{ $value }}" @selected(old('method', 'transfer') === $value)>{{ $label }}</option>@endforeach</select></label>
                            <label>Masuk ke rekening <select name="account_id" required>@foreach($cashAccounts as $accountId => $accountName)<option value="{{ $accountId }}" @selected((string) old('account_id') === (string) $accountId)>{{ $accountName }}</option>@endforeach</select></label>
                            <label class="doc-rest">Bukti pembayaran <input type="file" name="proof" required accept="application/pdf,image/png,image/jpeg"></label>
                            <p class="muted small-text doc-wide">Foto atau PDF bukti transfer/kwitansi dari customer. Pembayaran langsung mengurangi sisa tagihan.</p>
                            <div class="doc-actions"><button type="button" class="secondary" data-toggle-panel="new-payment">Batal</button><button>Catat pembayaran</button></div>
                        </form>
                    </div>
                @endif
                <ul class="doc-list">@forelse($orderPayments as $paid)
                    <li><a href="{{ route('sales-orders.linked', [$document->id, 'payment', $paid->id]) }}">{{ $paid->number }}</a>
                        <span class="muted tabular">Rp{{ number_format($paid->amount, 0, ',', '.') }} · {{ \Carbon\CarbonImmutable::parse($paid->actual_paid_on)->format('d/m/Y') }} · {{ $paid->invoice_number }}</span>
                        @if($paid->proof_path)<a class="small-text" href="{{ route('payments.proof', $paid->id) }}">Lihat bukti</a>@endif
                        @include('erp.status', ['status' => $paid->status])
                        @if(in_array($paid->status, ['draft', 'verified'], true))
                            <form method="post" action="{{ route('payments.action', [$paid->id, $paid->status === 'draft' ? 'verify' : 'post']) }}" data-confirm="{{ $paid->status === 'draft' ? 'Verifikasi pembayaran '.$paid->number.'? Pastikan dana sudah masuk.' : 'Posting pembayaran '.$paid->number.' ke invoice?' }}">@csrf<input type="hidden" name="return_to" value="order"><input type="hidden" name="order_id" value="{{ $document->id }}"><button class="secondary">{{ $paid->status === 'draft' ? 'Verifikasi' : 'Posting' }}</button></form>
                        @endif
                    </li>
                @empty<li class="muted">{{ $payableInvoices->isEmpty() ? ($invoices->isEmpty() ? 'Buat dan posting invoice dulu untuk mencatat pembayaran customer.' : 'Posting invoice dulu untuk mencatat pembayaran customer.') : 'Belum ada pembayaran.' }}</li>@endforelse</ul>
            </dialog>
        @endif
    </div>
@endif
