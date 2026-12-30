@if(!in_array($document->status, ['draft', 'cancelled'], true))
    @php($user = auth()->user())
    @php($smart = array_filter([
        $user->canAny(['production.manage', 'production.view']) ? ['order-production', 'factory', 'Produksi', $jobs->count()] : null,
        $user->canAny(['delivery.manage', 'delivery.view']) ? ['order-delivery', 'truck', 'Surat jalan', $shipments->count()] : null,
        $user->can('invoice.draft') ? ['order-invoice', 'receipt', 'Invoice', $invoices->count()] : null,
        $user->can('finance.post') && (in_array($summary->stage ?? null, ['pengantaran', 'selesai'], true) || $payableInvoices->isNotEmpty() || $orderPayments->isNotEmpty()) ? ['order-payment', 'wallet', 'Pembayaran', $orderPayments->count()] : null,
    ]))
    @if($smart)
        <nav class="smart-buttons no-print" aria-label="Dokumen order">
            @foreach($smart as [$dialog, $icon, $label, $count])
                <button type="button" class="smart-button" data-open-dialog="{{ $dialog }}">@include('erp.icon', ['name' => $icon])<span><strong class="tabular">{{ $count }}</strong> {{ $label }}</span></button>
            @endforeach
        </nav>
    @endif
@endif
