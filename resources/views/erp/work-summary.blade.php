@extends('erp.layout')
@section('title', $work->number.' | CONTOH PRODUKSI')
@section('content')
    {{-- Read-only work order for production and sales: the order's details, the design to follow, and the two stage taps. --}}
    @php($requiresDesign = (bool) ($work->requires_design ?? true))
    <header class="page-head">
        <div>
            @include('erp.back-link', ['fallback' => route('work-orders.index'), 'label' => 'Produksi'])
            <h1>{{ $work->number }}</h1>
            <p>{{ $work->name }}</p>
        </div>
        <div class="page-actions">@include('erp.page-guide', ['page' => 'work'])@include('erp.status', ['status' => \App\Domain\Erp\WorkStage::status($work)])</div>
    </header>
    @include('erp.work-stage')
    <section class="panel">
        <h2>Detail order</h2>
        <dl class="facts">
            <div><dt>Order</dt><dd><a href="{{ route('sales-orders.show', $work->order_id) }}">{{ $work->order_number }}</a></dd></div>
            <div><dt>Customer</dt><dd>{{ $work->customer_name }}</dd></div>
            <div><dt>Produk</dt><dd>{{ $work->name }}<span class="muted small-text"> {{ $work->sku }}</span></dd></div>
            <div><dt>Jumlah dikerjakan</dt><dd>{{ number_format($work->target_quantity, 0, ',', '.') }} pcs</dd></div>
            <div><dt>Target selesai</dt><dd>{{ $work->target_on ? \Carbon\CarbonImmutable::parse($work->target_on)->locale('id')->translatedFormat('d F Y') : 'Belum ada' }}</dd></div>
            @if($work->good > 0 || $work->rejected > 0)
                <div><dt>Hasil baik</dt><dd>{{ number_format($work->good, 0, ',', '.') }} pcs</dd></div>
                <div><dt>Reject</dt><dd>{{ number_format($work->rejected, 0, ',', '.') }} pcs</dd></div>
            @endif
        </dl>
        @if(filled($work->description))<p class="form-actions"><strong>Spesifikasi:</strong> {{ $work->description }}</p>@endif
        @if(filled($work->order_notes))<p class="form-actions"><strong>Catatan order:</strong> {{ $work->order_notes }}</p>@endif
        @if(filled($work->notes))<p class="form-actions"><strong>Catatan produksi:</strong> {{ $work->notes }}</p>@endif
    </section>
    @if($requiresDesign || $designs->isNotEmpty())
        <section class="panel">
            <h2>Desain</h2>
            <ul class="record-list">@forelse($designs as $design)
                <li><a href="{{ route('work-orders.designs.show', [$work->id, $design->id]) }}">Lihat desain versi {{ $design->version }}</a> @include('erp.status', ['status' => $design->status])</li>
            @empty<li class="muted">{{ $canUploadDesign ? 'Belum ada desain. Unggah desain dari customer di bawah ini.' : 'Desain belum diunggah oleh admin atau sales.' }}</li>@endforelse</ul>
            @if($canUploadDesign)
                <form class="inline-form form-actions" method="post" enctype="multipart/form-data" action="{{ route('work-orders.designs.store', $work->id) }}">@csrf
                    <label>File desain <input type="file" name="design" accept="application/pdf,image/png,image/jpeg" required></label><button>Unggah desain</button>
                </form>
            @endif
        </section>
    @endif
@endsection
