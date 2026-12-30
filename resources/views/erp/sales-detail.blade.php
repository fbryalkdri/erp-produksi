@extends('erp.layout')
@section('title', $document->number.' | CONTOH PRODUKSI')
@section('content')
    @if($quote)@include('erp.company-print')@endif
    @php($canManageSales = auth()->user()->can('sales.manage'))
    <header class="page-head">
        <div>
            <a class="breadcrumb no-print" href="{{ route('sales-orders.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Order</span></a>
            <h1>{{ $document->number }}@if(!$quote && ($document->urgent ?? false)) @include('erp.status', ['status' => 'urgent'])@endif</h1>
            <p>{{ $customer?->name ?? $lead?->name }}</p>
        </div>
        <div class="page-actions">
            @unless($quote)@include('erp.order-primary-action')@endunless
            @if(!$quote && $canManageSales && $document->status !== 'cancelled')
                @include('erp.order-stage-menu')
            @else
                @include('erp.status', ['status' => $expired ? 'expired' : ($quote ? $document->status : (($summary->stage ?? $document->status) === 'cancelled' ? 'ditolak' : ($summary->stage ?? $document->status)))])
            @endif
            @if($quote && $canEditDocument)<a class="button secondary no-print" href="{{ route('quotations.edit', $document->id) }}">Ubah dokumen</a>@endif
            @if($quote)<form method="post" class="no-print" action="{{ route('quotations.pdf', $document->id) }}">@csrf<button class="secondary">Unduh PDF</button></form>@endif
            @if(!$quote && $canManageSales && $deleteBlocker === null)
                <form method="post" class="no-print" action="{{ route('sales-orders.destroy', $document->id) }}" data-confirm="Hapus order {{ $document->number }}? Order dan itemnya dihapus permanen.">@csrf @method('DELETE')<button class="danger">@include('erp.icon', ['name' => 'trash'])Hapus order</button></form>
            @endif
            @if(!$quote && $canManageSales && $document->status !== 'cancelled' && (! \App\Domain\Erp\Sales::rejectNeedsControl($document->id) || auth()->user()->can('sales.control')))
                @php($finishedForOrder = (int) \Illuminate\Support\Facades\DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
                    ->join('sales_order_items as item', 'item.id', '=', 'balance.lot_key')->where('location.code', 'finished')
                    ->where('item.sales_order_id', $document->id)->sum('balance.on_hand'))
                <details class="filter-menu action-menu cancel-menu no-print" @if($errors->has('reject')) open @endif>
                    <summary class="button secondary menu-trigger">Tolak order<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <div class="panel">
                        <form method="post" class="menu-cancel" action="{{ route('sales-orders.cancel', $document->id) }}" data-confirm="Tolak order {{ $document->number }}? Order tetap tersimpan dengan status Ditolak.">@csrf
                            <p class="muted small-text">Surat jalan draft dihapus, produksi yang belum jalan dihentikan, invoice yang belum dibayar ikut ditolak, dan stok yang ditahan dilepas.</p>
                            <label>Alasan <textarea name="reason" rows="2" required maxlength="2000" placeholder="Contoh: customer membatalkan pesanan"></textarea></label>
                            @if($finishedForOrder > 0)
                                <label>Hasil produksi ({{ number_format($finishedForOrder, 0, ',', '.') }} pcs)
                                    <select name="finished_goods"><option value="stock">Masuk stok gudang</option><option value="reject">Dicatat rusak / reject</option></select>
                                </label>
                            @endif
                            <button class="danger">Tolak order</button>
                        </form>
                    </div>
                </details>
            @endif
            @if($quote && $canManageSales && $document->status === 'draft')
                <form method="post" class="no-print" action="{{ route('quotations.destroy', $document->id) }}" data-confirm="Hapus penawaran {{ $document->number }}? Draft ini dihapus permanen.">@csrf @method('DELETE')<button class="danger">@include('erp.icon', ['name' => 'trash'])Hapus draft</button></form>
            @endif
        </div>
    </header>
    @if(!$quote)@include('erp.order-smart-buttons')@include('erp.order-progress')@endif
    @if(!$quote && $document->status === 'draft' && \App\Domain\Erp\Documents::supportsOffers())@include('erp.order-offer')@endif
    @if(!$quote && $canEditDocument && $canManageSales)
        @include('erp.order-details-form')
    @else
        <section class="panel">
            <dl class="facts">
                <div><dt>{{ $quote ? 'Tanggal penawaran' : 'Tanggal order' }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($quote ? $document->issue_date : $document->order_date)->format('d/m/Y') }}</dd></div>
                @if($quote)
                    <div><dt>Berlaku sampai</dt><dd>{{ \Carbon\CarbonImmutable::parse($document->valid_until)->format('d/m/Y') }}</dd></div>
                    <div><dt>Termin pembayaran</dt><dd>{{ $document->terms ?? '—' }}</dd></div>
                    <div><dt>Nilai</dt><dd class="tabular">Rp{{ number_format($document->total, 0, ',', '.') }}</dd></div>
                @else
                    <div><dt>Alamat pengiriman</dt><dd>{{ $document->address }}</dd></div>
                    @include('erp.order-payment-facts')
                @endif
            </dl>
            @if($document->notes)<p class="form-actions muted">{{ $document->notes }}</p>@endif
        </section>
    @endif
    @include('erp.order-items')
    @if(!$quote && $document->status !== 'cancelled' && auth()->user()->can('finance.view_cost') && \App\Domain\Erp\OrderMargin::supported())@include('erp.order-margin')@endif
    @if($quote)
        <section class="panel no-print">
            <h2>Tindakan penawaran</h2>
            @if(!$expired && $document->status === 'draft')
                <form method="post" action="{{ route('quotations.action', [$document->id, 'send']) }}">@csrf<button>Tandai terkirim</button></form>
            @elseif(!$expired && $document->status === 'sent')
                <form class="inline-form" method="post" action="{{ route('quotations.action', [$document->id, 'accept']) }}">@csrf<label>Bukti penerimaan <input name="evidence" value="{{ old('evidence') }}" required></label><button>Catat penerimaan</button></form>
                <form class="form-actions" method="post" action="{{ route('quotations.action', [$document->id, 'reject']) }}">@csrf<button class="secondary">Tandai ditolak</button></form>
            @elseif($document->status === 'accepted')
                <p>Bukti penerimaan {{ $document->acceptance }}</p>
                @if($converted)<a href="{{ route('sales-orders.show', $converted->id) }}">{{ $converted->number }}</a>
                @else<form method="post" class="inline-form" action="{{ route('quotations.convert', $document->id) }}">@csrf
                    <label>Alamat pengiriman <input name="address" placeholder="Gunakan alamat customer" value="{{ old('address') }}"></label><button>Buat order dari penawaran</button>
                </form>@endif
            @endif
            <form method="post" class="inline-form form-actions" action="{{ route('quotations.revise', $document->id) }}">@csrf
                <label>Masa berlaku penawaran revisi <input type="date" name="valid_until" required></label><button class="secondary">Buat revisi</button>
            </form>
        </section>
    @else
        @include('erp.order-documents')
    @endif
    @if($quote)<details class="panel no-print">
        <summary>Riwayat {{ $quote ? 'penawaran' : 'order' }}</summary>
        <ul class="record-list form-actions">@foreach($timeline as $record)<li><strong>{{ ['create'=>'Draft dibuat','order.confirm'=>'Order dikonfirmasi','quotation.send'=>'Penawaran ditandai terkirim','quotation.accept'=>'Penerimaan dicatat','quotation.reject'=>'Penawaran ditolak'][$record->action] ?? app(\App\Domain\Erp\Audit::class)->activity($record, null) }}</strong> <span class="muted">{{ $record->actor }} · {{ \Carbon\CarbonImmutable::parse($record->created_at, 'UTC')->setTimezone('Asia/Pontianak')->format('d/m/Y H:i') }}</span></li>@endforeach</ul>
    </details>@endif
@include('erp.history', ['history' => $history ?? collect()])
@endsection
