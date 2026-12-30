{{-- The month at a glance: needs $summary and $filters; $hppLink overrides where "Lihat rincian" goes. --}}
@php($money = fn (int $value): string => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.'))
@php($monthName = \Carbon\CarbonImmutable::parse($filters['from'])->locale('id')->translatedFormat('F Y'))
<section class="money-summary" aria-label="Ringkasan {{ $monthName }}">
    <div><h2>Pemasukan bersih</h2><p class="amount">{{ $money($summary['income']) }}</p><p class="note">{{ $monthName }}@if($summary['refunds'] > 0) · setelah refund {{ $money($summary['refunds']) }}@endif</p></div>
    <div><h2>Pengeluaran</h2><p class="amount">{{ $money($summary['spending']) }}</p><p class="note">Tagihan dan biaya lain</p></div>
    <div><h2>HPP / modal</h2><p class="amount">{{ $money($summary['modal']) }}</p><p class="note">Belanja cup &amp; lid · <a href="{{ ($hppLink ?? route('purchase-orders.index', ['bulan' => substr($filters['from'], 0, 7)])) }}">Lihat rincian</a></p></div>
    <div><h2>Laba bersih operasional</h2><p class="amount {{ $summary['net'] < 0 ? 'is-negative' : '' }}">{{ $money($summary['net']) }}</p><p class="note">Pemasukan − HPP − pengeluaran</p></div>
</section>
@unless($basisLater ?? false)@include('erp.money-basis')@endunless
