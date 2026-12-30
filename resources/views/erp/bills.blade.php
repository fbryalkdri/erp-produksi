@extends('erp.layout')
@section('title', 'Tagihan | CONTOH PRODUKSI')
@section('content')
<header class="page-head">
    <div><h1>Tagihan</h1><p class="muted tabular" data-live-search-count>{{ number_format($bills->total(), 0, ',', '.') }} tagihan @if($outstanding > 0)· belum dibayar Rp{{ number_format($outstanding, 0, ',', '.') }}@endif</p></div>
    <div class="page-actions"><a class="button" href="{{ route('general-bills.create') }}">Catat tagihan</a></div>
</header>
<form data-live-search method="get" class="panel filters">
    <label>Cari nomor, pemasok, atau keterangan <input type="search" name="q" maxlength="120" value="{{ $search }}" autocomplete="off"></label>
    <label>Status <select name="stage"><option value="">Semua status</option>
        @foreach(\App\Http\Controllers\GeneralBillController::STAGES as $key => $label)<option value="{{ $key }}" @selected(request('stage') === $key)>{{ $label }}</option>@endforeach
    </select></label>
    @include('erp.month-filter', ['from' => request('from')])
</form>
<section class="panel flush" data-live-search-results="{{ $bills->total() }}">
    @if($bills->isEmpty())<p class="empty">{{ $search !== '' || request()->hasAny(['stage', 'from', 'to', 'bulan']) ? 'Tidak ada tagihan untuk filter ini.' : 'Belum ada tagihan. Klik “Catat tagihan” untuk listrik, sewa, ongkir, dan pengeluaran lain.' }}</p>
    @else
        <form method="post" action="{{ route('general-bills.bulk') }}" id="bill-bulk" data-bulk-form>@csrf
            <div class="bulk-bar" data-bulk-bar hidden>
                <strong><span data-bulk-count>0</span> tagihan dipilih</strong>
                <button type="submit" name="action" value="repeat" class="secondary">@include('erp.icon', ['name' => 'repeat'])Repeat order</button>
            </div>
        </form>
        <div class="table-scroll" role="region" aria-label="Tagihan" tabindex="0" data-stack>
            <table><thead><tr><th scope="col" class="select-col"><span class="sr-only">Pilih</span></th><th scope="col">Nomor</th><th scope="col">Tanggal</th><th scope="col">Pemasok</th><th scope="col" class="money">Total</th><th scope="col">Status</th></tr></thead>
                <tbody>@foreach($bills as $bill)
                    <tr>
                        <td class="select-col">@if($bill->id)<input type="checkbox" name="ids[]" value="{{ $bill->id }}" form="bill-bulk" data-bulk-select aria-label="Pilih {{ $bill->number }}">@endif</td>
                        <td>@if($bill->link)<a href="{{ $bill->link }}">{{ $bill->number }}</a>@else{{ $bill->number }}@endif @if($bill->spending)<span class="muted small-text">· {{ $bill->spending }}</span>@endif</td>
                        <td>{{ $bill->issue_date ? \Carbon\CarbonImmutable::parse($bill->issue_date)->format('d/m/Y') : '—' }}</td>
                        <td>{{ $bill->vendor }}</td>
                        <td class="money">Rp{{ number_format($bill->total, 0, ',', '.') }}</td>
                        <td>@include('erp.status', ['status' => $bill->stage])</td>
                    </tr>
                @endforeach</tbody>
            </table>
        </div>
        {{ $bills->links() }}
    @endif
</section>
@endsection
