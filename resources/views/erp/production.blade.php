@extends('erp.layout')
@section('title', 'Produksi | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Antrian produksi</h1><p class="muted tabular" data-live-search-count>{{ number_format($workOrders->total(), 0, ',', '.') }} work order</p></div><div class="page-actions">@include('erp.page-guide', ['page' => 'production'])</div></header>
@if($document)
    <section class="panel">
        <h2>Produksi untuk <a href="{{ route('sales-orders.show', $document->id) }}">{{ $document->number }}</a></h2>
        @if($workForm)
            @include('erp.work-order-form', $workForm)
        @elseif($document->status === 'draft')
            <p class="muted">Konfirmasi order sebelum membuat work order.</p>
        @elseif(in_array($document->status, ['cancelled', 'selesai'], true))
            <p class="muted">Order ini sudah ditutup untuk produksi.</p>
        @elseif(Gate::allows('production.manage'))
            <p class="muted">Tidak ada item dengan sisa target produksi.</p>
        @else
            <p class="muted">Work order dibuat otomatis saat order dikonfirmasi.</p>
        @endif
        <a href="{{ route('work-orders.index') }}">Lihat semua work order</a>
    </section>
@endif
@include('erp.list-search', ['label' => 'Cari work order, produk, nomor order, atau customer', 'keep' => $document ? ['order' => $document->id] : []])
<section class="panel flush" data-live-search-results="{{ $workOrders->total() }}" data-live-refresh><div class="table-scroll" tabindex="0" role="region" aria-label="Work order" data-stack><table>
    <thead><tr><th scope="col">Work order</th><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">SKU</th><th scope="col">Target</th><th scope="col">Status</th></tr></thead>
    <tbody>@forelse($workOrders as $work)<tr><td><a href="{{ route('work-orders.show', $work->id) }}">{{ $work->number }}</a></td><td>{{ $work->order_number }}</td><td>{{ $work->customer_name }}</td><td>{{ $work->sku }}</td><td>{{ $work->target_quantity }} pcs</td><td>
        @include('erp.status', ['status' => \App\Domain\Erp\WorkStage::status($work)])
        @if($work->status === 'ready' && $work->good > 0 && Gate::any(['delivery.manage', 'delivery.view']))
            <div><a href="{{ route('deliveries.index', ['order' => $work->order_id]) }}">Lanjut ke Pengiriman</a></div>
        @endif
    </td></tr>
    @empty<tr><td colspan="6">{{ request('q') ? 'Tidak ada work order yang cocok dengan pencarian.' : 'Belum ada work order.' }}</td></tr>@endforelse</tbody>
</table></div>{{ $workOrders->links() }}</section>
@endsection
