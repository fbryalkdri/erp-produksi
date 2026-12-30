@extends('erp.layout')
@section('title', 'Pengiriman | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Surat jalan</h1><p class="muted tabular" data-live-search-count>{{ number_format($deliveries->total(), 0, ',', '.') }} surat jalan</p></div><div class="page-actions">@include('erp.page-guide', ['page' => 'deliveries'])</div></header>
@if($document)
    <section class="panel">
        <h2>Pengiriman untuk <a href="{{ route('sales-orders.show', $document->id) }}">{{ $document->number }}</a></h2>
        @if($draftForm)
            @include('erp.delivery-draft', $draftForm + ['openDraftForm' => true])
        @elseif($document->status === 'draft')
            <p class="muted">Konfirmasi order sebelum membuat surat jalan.</p>
        @elseif(in_array($document->status, ['cancelled', 'selesai'], true))
            <p class="muted">Order ini sudah ditutup untuk pengiriman.</p>
        @endif
        <div class="form-actions"><a href="{{ route('deliveries.index') }}">Lihat semua surat jalan</a></div>
    </section>
@endif
@include('erp.list-search', ['label' => 'Cari surat jalan, customer, atau barang', 'keep' => $document ? ['order' => $document->id] : []])
<section class="panel flush" data-live-search-results="{{ $deliveries->total() }}"><div class="table-scroll" tabindex="0" role="region" aria-label="Surat jalan"><table>
    <thead><tr><th scope="col">Nomor</th><th scope="col">Customer</th><th scope="col">Tanggal berangkat</th><th scope="col">Status</th></tr></thead>
    <tbody>@forelse($deliveries as $delivery)<tr><td><a href="{{ route('deliveries.show', $delivery->id) }}">{{ $delivery->number }}</a></td><td>{{ $delivery->customer }}</td><td>{{ $delivery->dispatch_on }}</td><td>@include('erp.status', ['status'=>$delivery->status])</td></tr>
    @empty<tr><td colspan="4">{{ request('q') ? 'Tidak ada surat jalan yang cocok dengan pencarian.' : 'Belum ada surat jalan.' }}</td></tr>@endforelse</tbody>
</table></div>{{ $deliveries->links() }}</section>
@endsection
