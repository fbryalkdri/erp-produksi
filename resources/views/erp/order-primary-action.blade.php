@php
    $user = auth()->user();
    $stage = $summary->stage ?? 'dibuat';
    $primary = null;
    if ($document->status === 'draft') {
        $primary = $user->can('sales.manage') && ($document->offer_status ?? null) !== 'rejected' ? 'confirm' : null;
    } elseif ($document->status !== 'cancelled') {
        $primary = match (true) {
            $stage === 'dibuat' && $user->can('production.manage') && $workTargets->isNotEmpty() => ['order-production', 'new-work-order', 'Buat work order'],
            $stage === 'produksi' && $user->can('delivery.manage') => ['order-delivery', 'new-delivery', 'Buat surat jalan'],
            in_array($stage, ['pengantaran', 'selesai'], true) && ($summary->billing_status ?? null) === 'belum_invoice' && $user->can('invoice.draft') => ['order-invoice', 'new-invoice', 'Buat invoice'],
            in_array($stage, ['pengantaran', 'selesai'], true) && $payableInvoices->isNotEmpty() && $user->can('finance.post') => ['order-payment', 'new-payment', 'Terima pembayaran'],
            in_array($stage, ['pengantaran', 'selesai'], true) && ($summary->billing_status ?? null) === 'invoice_draft' && $user->can('invoice.draft') => ['order-invoice', null, 'Posting invoice'],
            default => null,
        };
    }
@endphp
@if($primary === 'confirm')
    <form method="post" class="no-print" action="{{ route('sales-orders.confirm', $document->id) }}" data-confirm="Konfirmasi order ini?">@csrf<button>Konfirmasi order</button></form>
@elseif($primary)
    <button type="button" class="no-print" data-open-dialog="{{ $primary[0] }}" @if($primary[1]) data-open-panel="{{ $primary[1] }}" @endif>{{ $primary[2] }}</button>
@endif
