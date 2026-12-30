@extends('erp.layout')
@section('title', 'Mutasi persediaan | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ route('inventory.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Persediaan</span></a><h1>Mutasi persediaan</h1></div></header>
<form data-live-search class="panel filters" method="get">
    <label>Cari nama barang atau SKU <input type="search" name="q" maxlength="120" value="{{ request('q', request('sku')) }}"></label>
    @include('erp.month-filter', ['from' => request('from')])
</form>
<section class="panel flush" data-live-search-results="{{ $movements->total() }}"><div class="table-scroll" tabindex="0" role="region" aria-label="Mutasi stok"><table>
    <thead><tr><th scope="col">Tanggal</th><th scope="col">Produk</th><th scope="col">Lokasi</th><th scope="col">Aksi</th><th scope="col">Dokumen sumber</th><th scope="col">Pengguna</th><th scope="col">Perubahan pcs</th>@if($canCost)<th scope="col" class="money">Perubahan nilai</th>@endif</tr></thead>
    <tbody>@forelse($movements as $movement)
        <tr><td class="nowrap">{{ $movement->effective_on }}</td><td>{{ $movement->sku }} · {{ $movement->name }}</td>
            <td>{{ ['raw'=>'Bahan','wip'=>'WIP','finished'=>'Barang jadi','transit'=>'Transit','quarantine'=>'Karantina'][$movement->location] ?? $movement->location }}</td>
            <td>{{ ['receipt'=>'Penerimaan','quarantine'=>'Karantina','material_out'=>'Issue bahan','wip_in'=>'WIP masuk','wip_out'=>'WIP keluar','finished_in'=>'Hasil QC','reject'=>'Reject QC','dispatch_out'=>'Barang keluar','dispatch_transit'=>'Masuk transit','delivered'=>'Diterima','failed_transit'=>'Kembali dari transit','failed_raw'=>'Kembali ke persediaan','failed_finished'=>'Kembali ke barang jadi','returned'=>'Retur','adjust'=>'Opname','consumable_used'=>'Pemakaian bahan penolong','material_return_out'=>'Bahan dikembalikan','material_return_in'=>'Bahan kembali ke gudang','purchase_returned'=>'Retur ke vendor'][$movement->event] ?? $movement->event }}</td>
            <td>
                @if($movement->source_type === 'work_orders' && auth()->user()->can('production.manage')) <a href="{{ route('work-orders.show', $movement->source_id) }}">Work order {{ $movement->source_id }}</a>
                @elseif($movement->source_type === 'deliveries' && auth()->user()->can('delivery.manage')) <a href="{{ route('deliveries.show', $movement->source_id) }}">Surat jalan {{ $movement->source_id }}</a>
                @else {{ ['goods_receipts'=>'Penerimaan','material_issues'=>'Issue bahan','work_orders'=>'Work order','deliveries'=>'Surat jalan','delivery_returns'=>'Retur','stock_counts'=>'Opname','material_returns'=>'Pengembalian bahan','purchase_returns'=>'Retur ke vendor'][$movement->source_type] ?? $movement->source_type }} {{ $movement->source_id }} @endif
            </td>
            <td>{{ $movement->actor }}</td><td>{{ $movement->quantity }}</td>@if($canCost)<td class="money">{{ $movement->value < 0 ? '-' : '' }}Rp{{ number_format(abs($movement->value), 0, ',', '.') }}</td>@endif
        </tr>
    @empty<tr><td colspan="{{ $canCost ? 8 : 7 }}">Tidak ada mutasi pada filter ini.</td></tr>@endforelse</tbody>
</table></div>{{ $movements->links() }}</section>
@endsection
