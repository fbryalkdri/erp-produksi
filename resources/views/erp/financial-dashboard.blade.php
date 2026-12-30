@extends('erp.layout')
@section('title', 'Keuangan | CONTOH PRODUKSI')
@section('content')
@php
    $month = substr($filters['from'], 0, 7);
    $monthName = \Carbon\CarbonImmutable::parse($filters['from'])->locale('id')->translatedFormat('F Y');
    $rupiah = fn (int $value): string => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
    $tabs = ['income' => 'Pemasukan', 'expenses' => 'Pengeluaran', 'hpp' => 'HPP'];
    $statuses = ['lunas' => 'Lunas', 'bayar_sebagian' => 'Dibayar sebagian', 'belum_bayar' => 'Belum dibayar', 'dipesan' => 'Dipesan', 'dikirim' => 'Dikirim'];
    $kinds = ['operasional' => 'Biaya operasional', 'tagihan' => 'Tagihan', 'biaya' => 'Biaya lain'];
    $link = fn (object $row): ?string => match ($row->kind) {
        'operasional' => route('purchase-orders.show', $row->id),
        'tagihan' => route('general-bills.show', $row->id),
        default => null,
    };
@endphp
<header class="page-head finance-head">
    <div>
        <h1>Keuangan</h1>
        <p class="muted">Periode {{ \Carbon\CarbonImmutable::parse($filters['from'])->format('j').'–'.\Carbon\CarbonImmutable::parse($filters['to'])->locale('id')->translatedFormat('j F Y') }}</p>
    </div>
    <div class="page-actions">
        <form data-auto-submit method="get" action="{{ route('finance.dashboard') }}" class="month-switch">
            <input type="hidden" name="tab" value="{{ $tab }}">
            @include('erp.month-filter', ['from' => $filters['from'], 'all' => false, 'monthLabel' => 'Bulan'])
        </form>
        @can('purchasing.manage')
            <a class="button secondary" href="{{ route('purchase-orders.create') }}">Catat belanja stok</a>
            <a class="button" href="{{ route('general-bills.create') }}">Catat pengeluaran</a>
        @endcan
    </div>
</header>

@include('erp.money-summary', ['basisLater' => true, 'hppLink' => route('finance.dashboard', ['bulan' => $month, 'tab' => 'hpp'])])
@if($margin && ($margin['orders'] + $margin['missing']) > 0)
    @php($marginNote = 'dari '.$margin['orders'].' order dikonfirmasi'.($margin['missing'] > 0 ? ', '.$margin['missing'].' order belum punya data modal' : ''))
    <p class="finance-margin">
        <strong>Margin order bulan ini</strong>
        <span class="tabular">{{ ($margin['margin'] < 0 ? '−' : '').'Rp'.number_format(abs($margin['margin']), 0, ',', '.') }}{{ $margin['percent'] !== null ? ' ('.number_format($margin['percent'], 1, ',', '.').'%)' : '' }}</span>
        <span class="muted">{{ $marginNote }}</span>
    </p>
@endif

<section class="panel flush finance-transactions">
    <div class="finance-bar">
    <h2 class="finance-title">Transaksi {{ $monthName }}</h2>
    <nav class="tabs" aria-label="Jenis transaksi">
        @foreach($tabs as $slug => $label)
            <a class="tab" @if($tab === $slug) aria-current="page" @endif href="{{ route('finance.dashboard', ['bulan' => $month, 'tab' => $slug]) }}">{{ $label }} <span class="tab-count">{{ $counts[$slug] }}</span></a>
        @endforeach
    </nav>
    </div>

    @if($rows->isEmpty())
        <div class="empty">
            @if($tab === 'income')
                <strong>Belum ada penerimaan pada bulan ini</strong><p>Pembayaran customer yang dicatat di order atau invoice akan muncul di sini.</p>
            @elseif($tab === 'expenses')
                <strong>Belum ada pengeluaran pada bulan ini</strong><p>Catat listrik, sewa, ongkir, gaji, dan biaya lain lewat “Catat pengeluaran”.</p>
            @else
                <strong>Belum ada belanja cup &amp; lid pada bulan ini</strong><p>Pembelian stok di Biaya Operasional masuk HPP / modal setelah vendor dibayar.</p>
            @endif
        </div>
    @else
        @if($tab === 'hpp')
            <p class="muted finance-hint">HPP / modal adalah belanja cup dan lid di Biaya Operasional yang sudah dibayar, menurut tanggal bayar. Data produk dari sistem lama tidak menyimpan harga modal, jadi HPP tidak dihitung per order.</p>
        @endif
        <div class="table-scroll" role="region" aria-label="{{ $tabs[$tab] }} {{ $monthName }}" tabindex="0" data-stack>
            <table>
                <thead><tr>
                    <th scope="col">Tanggal</th>
                    @if($tab === 'income')
                        <th scope="col">Customer / nomor</th><th scope="col">Jenis</th>
                    @else
                        <th scope="col">Vendor / nomor</th><th scope="col">Jenis</th><th scope="col">Status</th>
                    @endif
                    <th scope="col" class="money">Nominal</th>
                </tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        @php($url = $tab === 'income' ? $row->url : $link($row))
                        <tr>
                            <td>{{ \Carbon\CarbonImmutable::parse($tab === 'income' ? $row->date : $row->spent_on)->format('d/m/Y') }}</td>
                            <td>
                                <strong>{{ ($tab === 'income' ? $row->customer : $row->vendor) ?: '—' }}</strong>
                                <span class="subline">@if($url)<a href="{{ $url }}">{{ $row->number }}</a>@else{{ $row->number }}@endif</span>
                            </td>
                            @if($tab === 'income')
                                <td>{{ $row->kind }}</td>
                                <td class="money {{ $row->amount < 0 ? 'warn-text' : '' }}">{{ $rupiah($row->amount) }}</td>
                            @else
                                <td>{{ $kinds[$row->kind] ?? $row->kind }}</td>
                                <td>{{ $statuses[$row->status] ?? $row->status }}</td>
                                <td class="money">{{ $rupiah((int) $row->total) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr>
                    <th scope="row" colspan="{{ $tab === 'income' ? 3 : 4 }}">Total {{ mb_strtolower($tabs[$tab]) }} {{ $monthName }}</th>
                    <td class="money"><strong>{{ $rupiah((int) $tabTotal) }}</strong></td>
                </tr></tfoot>
            </table>
        </div>
        @if($rows->hasPages())<div class="finance-pages">{{ $rows->links() }}</div>@endif
    @endif
</section>
@include('erp.money-basis')
@endsection
