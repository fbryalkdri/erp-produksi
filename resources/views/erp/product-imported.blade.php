@extends('erp.layout')
@section('title', $record->reference.' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head">
        <div>
            <a class="breadcrumb" href="{{ route('master.index', ['module' => 'products'] + $listIndexParams) }}">@include('erp.icon', ['name' => 'arrow-left'])Produk</a>
            <h1>{{ $record->reference }}</h1>
        </div>
        @can('catalog.manage')
            <div class="page-actions">
                @include('erp.product-variant-archive', [
                    'variantId' => $record->id,
                    'variantName' => $record->reference,
                    'archived' => $record->archived_at !== null,
                    'compact' => false,
                ])
                @unless($record->archived_at)
                    <a class="button" href="{{ route('master.create', ['module' => 'products', 'variant' => $record->id] + $listContext) }}">Lengkapi produk</a>
                @endunless
            </div>
        @endcan
    </header>
    <section class="panel">
        <h2>Data produk</h2>
        @if($record->archived_at)
            <p class="muted">Varian diarsipkan. Pulihkan untuk menampilkannya kembali di katalog.</p>
        @else
            <p class="muted">SKU, tipe produk, dan harga jual perlu diisi sebelum produk bisa dipakai dalam transaksi.</p>
        @endif
    </section>
    @include('erp.product-stock-snapshot')
@endsection
