{{-- A draft order is the quotation: how long it holds, whether the customer has it, and its PDF. --}}
@php
    $offer = \App\Domain\Erp\Sales::offerStatus($document);
    $validUntil = $document->valid_until ? \Carbon\CarbonImmutable::parse($document->valid_until)->format('d/m/Y') : null;
    $canManageOffer = auth()->user()->can('sales.manage');
@endphp
<section class="panel order-offer no-print" aria-labelledby="order-offer-title">
    <div class="order-offer-head">
        <h2 id="order-offer-title">Penawaran</h2>
        @include('erp.status', ['status' => $offer])
        @if($validUntil && in_array($offer, ['draft', 'sent'], true))<span class="muted">berlaku sampai {{ $validUntil }}</span>@endif
    </div>
    @if($offer === 'rejected')
        <p class="order-offer-note">Customer menolak penawaran ini. Buka lagi bila customer berubah pikiran.</p>
    @elseif($offer === 'expired')
        <p class="order-offer-note">Masa berlaku sudah lewat ({{ $validUntil }}). Ubah tanggal "Berlaku sampai" lalu kirim ulang.</p>
    @endif
    @if($canManageOffer)
        <div class="order-offer-actions">
            <form method="post" action="{{ route('sales-orders.pdf', $document->id) }}">@csrf<button class="secondary">@include('erp.icon', ['name' => 'download'])Unduh PDF</button></form>
            @if($offer === 'rejected')
                <form method="post" action="{{ route('sales-orders.offer', [$document->id, 'reopen']) }}">@csrf<button class="secondary">Buka lagi penawaran</button></form>
            @else
                @if($offer !== 'sent')
                    <form method="post" action="{{ route('sales-orders.offer', [$document->id, 'sent']) }}">@csrf<button class="secondary">Tandai terkirim</button></form>
                @endif
                <form method="post" action="{{ route('sales-orders.offer', [$document->id, 'rejected']) }}" data-confirm="Tandai penawaran {{ $document->number }} ditolak customer?">@csrf<button class="link-button danger-text">Ditolak customer</button></form>
            @endif
        </div>
    @endif
</section>
