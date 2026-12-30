@extends('erp.layout')
@section('title', 'Biaya Operasional | CONTOH PRODUKSI')
@section('content')
<header class="page-head">
    <div><h1>Biaya Operasional</h1><p class="muted tabular" data-live-search-count>{{ number_format($orders->total(), 0, ',', '.') }} biaya bahan baku (cup &amp; lid)</p></div>
    <div class="page-actions">@include('erp.page-guide', ['page' => 'purchases'])<a class="button" href="{{ route('purchase-orders.create') }}">Catat pengeluaran</a></div>
</header>
<form data-live-search method="get" class="panel filters">
    <label>Cari nomor, vendor, pembeli, atau barang <input type="search" name="q" maxlength="120" value="{{ $search }}" autocomplete="off"></label>
    <label>Tahap <select name="stage"><option value="">Semua tahap</option>
        @foreach(\App\Domain\Erp\Purchasing::STAGES as $key => $label)<option value="{{ $key }}" @selected(request('stage') === $key)>{{ $label }}</option>@endforeach
    </select></label>
    @include('erp.month-filter', ['from' => request('from')])
</form>
<section class="panel flush" data-live-search-results="{{ $orders->total() }}">
    @if($orders->isEmpty())<p class="empty">{{ $search !== '' || request()->hasAny(['stage', 'from', 'to', 'bulan']) ? 'Tidak ada biaya operasional untuk filter ini.' : 'Belum ada biaya operasional. Klik “Catat pengeluaran” saat membeli cup atau lid.' }}</p>
    @else
        <form method="post" action="{{ route('purchase-orders.bulk') }}" id="spending-bulk" data-bulk-form>@csrf
            <div class="bulk-bar" data-bulk-bar hidden>
                <strong><span data-bulk-count>0</span> biaya dipilih</strong>
                <button type="submit" name="action" value="repeat" class="secondary">@include('erp.icon', ['name' => 'repeat'])Repeat order</button>
            </div>
        </form>
        <div class="table-scroll" role="region" aria-label="Biaya operasional" tabindex="0" data-stack>
            <table><thead><tr><th scope="col" class="select-col"><span class="sr-only">Pilih</span></th><th scope="col">Nomor</th><th scope="col">Tanggal</th><th scope="col">Vendor</th><th scope="col">Pembeli</th><th scope="col" class="money">Total biaya</th><th scope="col">Tahap</th></tr></thead>
                <tbody>@foreach($orders as $order)
                    <tr>
                        <td class="select-col"><input type="checkbox" name="ids[]" value="{{ $order->id }}" form="spending-bulk" data-bulk-select aria-label="Pilih {{ $order->number }}"></td>
                        <td><a href="{{ route('purchase-orders.show', $order->id) }}">{{ $order->number }}</a></td>
                        <td>{{ \Carbon\CarbonImmutable::parse($order->order_date)->format('d/m/Y') }}</td>
                        <td>{{ $order->vendor }}</td>
                        <td>{{ $order->buyer ?? '—' }}</td>
                        <td class="money">Rp{{ number_format($order->total, 0, ',', '.') }}</td>
                        <td>@include('erp.status', ['status' => \App\Domain\Erp\Purchasing::stage($order->status)])@if(\App\Domain\Erp\Purchasing::isLate($order)) @include('erp.status', ['status' => 'terlambat'])@endif
                            @if($order->expected_on && in_array($order->status, ['ordered', 'shipped', 'partial_received'], true))<small class="muted expected-on">Datang {{ \Carbon\CarbonImmutable::parse($order->expected_on)->format('d/m/Y') }}</small>@endif</td>
                    </tr>
                @endforeach</tbody>
            </table>
        </div>
        {{ $orders->links() }}
    @endif
</section>
    @include('erp.list-export')
@endsection
