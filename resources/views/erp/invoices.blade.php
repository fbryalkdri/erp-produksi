@extends('erp.layout')
@section('title', 'Invoice | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Invoice</h1><p class="muted tabular" data-live-search-count>{{ number_format($invoices->total(), 0, ',', '.') }} invoice @if($unpaidTotal > 0)· belum dibayar Rp{{ number_format($unpaidTotal, 0, ',', '.') }}@endif</p></div><div class="page-actions">@include('erp.page-guide', ['page' => 'invoices'])</div></header>
<form data-live-search class="panel filters" method="get">
    <label>Cari nomor, customer, atau order <input name="q" type="search" maxlength="120" value="{{ request('q') }}" autocomplete="off"></label>
    <label>Status <select name="paid"><option value="">Semua status</option><option value="belum" @selected(request('paid') === 'belum')>Belum dibayar</option><option value="lunas" @selected(request('paid') === 'lunas')>Dibayar</option><option value="ditolak" @selected(request('paid') === 'ditolak')>Ditolak</option></select></label>
    @include('erp.month-filter', ['from' => request('from')])
</form>
<section class="panel flush" data-live-search-results="{{ $invoices->total() }}"><div class="table-scroll" tabindex="0" role="region" aria-label="Invoice" data-stack><table>
    <thead><tr><th scope="col">Nomor</th><th scope="col">Tanggal</th><th scope="col">Customer</th><th scope="col">Order</th><th scope="col">Jatuh tempo</th><th scope="col" class="money">Total</th><th scope="col" class="money">Sisa</th><th scope="col">Status</th></tr></thead>
    <tbody>@forelse($invoices as $invoice)
        @php($state = \App\Http\Controllers\BillingController::paymentState($invoice))
        <tr><td><a href="{{ route('invoices.show', $invoice->id) }}">{{ $invoice->number }}</a></td>
            <td>{{ \Carbon\CarbonImmutable::parse($invoice->issue_date)->format('d/m/Y') }}</td>
            <td>{{ $invoice->customer }}</td>
            <td>@if($invoice->order_number)<a href="{{ route('sales-orders.show', $invoice->sales_order_id) }}">{{ $invoice->order_number }}</a>@else — @endif</td>
            <td>{{ \Carbon\CarbonImmutable::parse($invoice->due_date)->format('d/m/Y') }}</td>
            <td class="money">Rp{{ number_format($invoice->total, 0, ',', '.') }}</td>
            <td class="money is-detail" data-label="Sisa">@if($invoice->status === 'posted') Rp{{ number_format(max(0, $invoice->total - $invoice->credited_amount - $invoice->paid_amount), 0, ',', '.') }} @else — @endif</td>
            <td>@include('erp.status', ['status' => $state])</td></tr>
    @empty<tr><td colspan="8">Belum ada invoice yang cocok. Invoice terbit otomatis saat barang diterima customer.</td></tr>@endforelse</tbody>
</table></div>{{ $invoices->links() }}</section>
    @include('erp.list-export')
@endsection
