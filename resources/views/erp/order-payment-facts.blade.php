<div><dt>Invoice</dt><dd>@include('erp.status', ['status' => $summary->billing_status ?? 'belum_invoice'])</dd></div>
@php($dueOn = ($summary->payment_status ?? null) === 'lunas' ? null : \App\Domain\Erp\Sales::paymentDueOn($summary->shipped_on ?? null))
<div><dt>Pembayaran</dt><dd>@include('erp.status', ['status' => $summary->payment_status ?? 'belum_bayar'])
    @if($dueOn)<br><small @class(['tabular', 'muted' => $dueOn >= \App\Domain\Erp\Documents::today(), 'status bad' => $dueOn < \App\Domain\Erp\Documents::today()])>Tempo {{ \Carbon\CarbonImmutable::parse($dueOn)->format('d/m/Y') }}{{ $dueOn < \App\Domain\Erp\Documents::today() ? ' · lewat tempo' : '' }}</small>@endif
</dd></div>
<div><dt>Nilai</dt><dd class="tabular">Rp{{ number_format($document->total, 0, ',', '.') }}</dd></div>
