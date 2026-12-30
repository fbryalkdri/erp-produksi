@extends('erp.layout')
@section('title', $document->number.' | CONTOH PRODUKSI')
@section('content')
    {{-- The order as production reads it: what to make, for whom, by when. Nothing here can be changed. --}}
    <header class="page-head">
        <div>
            <a class="breadcrumb" href="{{ route('sales-orders.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span>Order</span></a>
            <h1>{{ $document->number }}</h1>
            <p class="muted">{{ $document->customer }}</p>
        </div>
        <div class="page-actions">@include('erp.page-guide', ['page' => 'orders'])@include('erp.status', ['status' => $document->status])</div>
    </header>
    <section class="panel">
        <dl class="facts">
            <div><dt>Tanggal order</dt><dd>{{ \Carbon\CarbonImmutable::parse($document->order_date)->locale('id')->translatedFormat('d F Y') }}</dd></div>
            <div><dt>Target selesai</dt><dd>{{ $document->target_on ? \Carbon\CarbonImmutable::parse($document->target_on)->locale('id')->translatedFormat('d F Y') : 'Belum ada' }}</dd></div>
        </dl>
        @if(filled($document->notes))<p class="form-actions"><strong>Catatan order:</strong> {{ $document->notes }}</p>@endif
    </section>
    <section class="panel">
        <h2>Item order</h2>
        <div class="table-scroll" role="region" aria-label="Item order" tabindex="0" data-stack>
            <table>
                <thead><tr><th scope="col">Produk</th><th scope="col">Spesifikasi</th><th scope="col" class="num">Jumlah (pcs)</th><th scope="col">Work order</th></tr></thead>
                <tbody>@foreach($items as $item)
                    <tr>
                        <td><span class="cell-stack"><span>{{ $item->name }}</span><span class="muted small-text">{{ $item->sku }}</span></span></td>
                        <td>{{ $item->description ?: '—' }}</td>
                        <td class="num">{{ number_format($item->quantity, 0, ',', '.') }}</td>
                        <td>@forelse($works->get($item->id, collect()) as $work)
                            <span class="cell-stack"><a href="{{ route('work-orders.show', $work->id) }}">{{ $work->number }}</a>@include('erp.status', ['status' => \App\Domain\Erp\WorkStage::status($work)])</span>
                        @empty<span class="muted">Tanpa work order</span>@endforelse</td>
                    </tr>
                @endforeach</tbody>
            </table>
        </div>
    </section>
    <section class="panel" aria-labelledby="order-designs">
        <h2 id="order-designs">Desain</h2>
        @forelse($designs as $design)
            @php($designUrl = route('work-orders.designs.show', [$design->work_order_id, $design->id]))
            @php($extension = strtolower(pathinfo($design->file_path, PATHINFO_EXTENSION)))
            <figure class="order-design">
                <figcaption>
                    <span class="cell-stack"><strong>{{ $design->product }}</strong><span class="muted small-text">{{ $design->work_number }}, versi {{ $design->version }}</span></span>
                    @include('erp.status', ['status' => $design->status])
                </figcaption>
                @if($extension === 'pdf')
                    <div class="order-design-sheet" data-pdf-preview data-src="{{ $designUrl }}" data-label="Desain {{ $design->product }}">
                        <p class="muted" data-pdf-status>Memuat desain…</p>
                        <div class="order-design-pages" data-pdf-pages></div>
                        <p class="muted" data-pdf-fallback hidden><span data-pdf-message></span> <a href="{{ $designUrl }}" target="_blank" rel="noopener">Buka file desain</a></p>
                    </div>
                @else
                    <a class="order-design-sheet" href="{{ $designUrl }}" target="_blank" rel="noopener" aria-label="Perbesar desain {{ $design->product }}"><img src="{{ $designUrl }}" alt="Desain {{ $design->product }}, versi {{ $design->version }}"></a>
                @endif
            </figure>
        @empty
            <p class="muted">Belum ada desain yang disetujui atau ditambahkan admin dan owner.</p>
        @endforelse
    </section>
    @if($designs->contains(fn ($design) => strtolower(pathinfo($design->file_path, PATHINFO_EXTENSION)) === 'pdf'))
        <div hidden data-pdf-assets data-worker="{{ asset('vendor/pdfjs/pdf.worker.min.js') }}" data-fonts="{{ asset('vendor/pdfjs/standard_fonts') }}/"></div>
        @push('scripts')
            <script src="{{ asset('vendor/pdfjs/pdf.min.js') }}?v={{ filemtime(public_path('vendor/pdfjs/pdf.min.js')) }}" defer></script>
            <script src="{{ asset('erp-pdf.js') }}?v={{ filemtime(public_path('erp-pdf.js')) }}" defer></script>
        @endpush
    @endif
@endsection
