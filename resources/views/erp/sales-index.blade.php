@extends('erp.layout')
@php($route = $quote ? 'quotations' : 'sales-orders')
@php($title = $quote ? 'Penawaran lama' : 'Order')
@section('title', $title.' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head">
        <div><h1>{{ $title }}</h1><p class="muted tabular" data-live-search-count>{{ number_format($documents->total(), 0, ',', '.') }} {{ $quote ? 'penawaran' : ($canManage ? 'order' : 'order dalam tugas Anda') }}</p></div>
        <div class="page-actions">
            @unless($quote)@include('erp.page-guide', ['page' => 'orders'])@endunless
            @if($canManage)<a class="button" href="{{ route($route.'.create') }}">{{ $quote ? 'Buat penawaran' : 'Buat order' }}</a>@endif
        </div>
    </header>
    @if(($openQuotes ?? 0) > 0)
        <p class="muted small-text"><a href="{{ route('quotations.index') }}">{{ $openQuotes }} penawaran lama masih terbuka</a>. Penawaran baru cukup dibuat sebagai order draft.</p>
    @endif
    <form data-live-search method="get" class="panel filters">
        <label>Cari nomor atau pelanggan <input type="search" name="q" maxlength="120" value="{{ request('q') }}" autocomplete="off"></label>
        @if($quote)
            <label>Status <select name="status"><option value="">Semua</option>
                @foreach(['draft'=>'Draft','sent'=>'Terkirim','accepted'=>'Diterima','rejected'=>'Ditolak','expired'=>'Kedaluwarsa','quotation'=>'Penawaran'] as $key=>$label)
                    <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
        @else
            <label>Tahap <select name="stage"><option value="">Semua tahap</option>
                @foreach(\App\Domain\Erp\Sales::ORDER_STAGES + ['cancelled' => 'Ditolak'] as $key=>$label)<option value="{{ $key }}" @selected(request('stage') === $key)>{{ $label }}</option>@endforeach
            </select></label>
        @endif
        @include('erp.month-filter', ['from' => request('from')])
    </form>
    <section class="panel flush" data-live-search-results="{{ $documents->total() }}">
        @if($documents->isEmpty())<p class="empty">Tidak ada {{ strtolower($title) }} untuk filter ini.</p>
        @else
            @php($selectable = !$quote && $canManage)
            @if($selectable)
                <form method="post" action="{{ route('sales-orders.bulk') }}" id="order-bulk" data-bulk-form>@csrf
                    <div class="bulk-bar" data-bulk-bar hidden>
                        <strong><span data-bulk-count>0</span> order dipilih</strong>
                        <button type="submit" name="action" value="activate" class="secondary" data-bulk-confirm="Aktifkan order lama yang dipilih? Setiap order menjadi order aktif berisi satu baris total, lalu bisa langsung dibuatkan invoice.">@include('erp.icon', ['name' => 'check'])Aktifkan order lama</button>
                        <button type="submit" name="action" value="repeat" class="secondary">@include('erp.icon', ['name' => 'repeat'])Repeat order</button>
                        @can('sales.manage')<button type="submit" name="action" value="delete" class="danger" data-bulk-confirm="Hapus order yang dipilih? Order yang sudah punya produksi, surat jalan, atau invoice tidak ikut dihapus.">@include('erp.icon', ['name' => 'trash'])Hapus</button>@endcan
                    </div>
                </form>
            @endif
            <div class="table-scroll" role="region" aria-label="{{ $title }}" tabindex="0" data-stack>
                <table><thead><tr>@if($selectable)<th scope="col" class="select-col"><span class="sr-only">Pilih</span></th>@endif<th scope="col">Nomor</th><th scope="col">Pelanggan</th><th scope="col">Tanggal</th><th scope="col">{{ $quote ? 'Status' : 'Tahap' }}</th>@if($canManage)<th scope="col" class="money">Nilai</th>@endif</tr></thead>
                    <tbody>@foreach($documents as $row)
                        <tr>
                            @if($selectable)<td class="select-col">@if($row->imported)<input type="checkbox" name="legacy[]" value="{{ $row->id }}" form="order-bulk" data-bulk-select aria-label="Pilih order lama {{ $row->number }}">@else<input type="checkbox" name="ids[]" value="{{ $row->id }}" form="order-bulk" data-bulk-select aria-label="Pilih {{ $row->number }}">@endif</td>@endif
                            <td><a href="{{ route($route.($row->imported ? '.document' : '.show'), $row->id) }}">{{ $row->number }}</a>@if(!$quote && $row->urgent) @include('erp.status', ['status' => 'urgent'])@endif</td>
                            <td>{{ $row->customer ?? '—' }}</td>
                            <td>{{ \Carbon\CarbonImmutable::parse($row->document_date)->format('d/m/Y') }}</td>
                            <td>
                                @if($quote)@include('erp.status', ['status' => $row->status])
                                @elseif($row->offer ?? null)@include('erp.status', ['status' => $row->offer])
                                @elseif($row->stage)@include('erp.status', ['status' => $row->stage === 'cancelled' ? 'ditolak' : $row->stage])
                                @else<span class="muted">Order lama</span>@endif
                            </td>
                            @if($canManage)<td class="money">{{ $row->display_total }}</td>@endif
                        </tr>
                    @endforeach</tbody>
                </table>
            </div>
            {{ $documents->links() }}
        @endif
    </section>
    @include('erp.list-export')
@endsection
