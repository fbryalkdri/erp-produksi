@extends('erp.layout')
@section('title', ($legacy ? 'Lengkapi PO lama '.$legacy->reference : ($order ? 'Ubah '.$order->number : 'Catat pengeluaran')).' | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ $legacy ? route('purchase-orders.index') : ($order ? route('purchase-orders.show', $order->id) : route('purchase-orders.index')) }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Biaya Operasional</span></a><h1>{{ $legacy ? 'Lengkapi PO lama '.$legacy->reference : ($order ? 'Ubah '.$order->number : 'Catat pengeluaran') }}</h1>@unless($legacy || $order)<p class="muted">@if($source ?? null)Repeat dari {{ $source->number }}. @endif Pembelian cup dan lid. Nomor dibuat otomatis, dan stok bertambah saat tahap Selesai.</p>@endunless</div></header>
@if($legacy)<section class="panel"><p>Vendor di file sumber: <strong>{{ $legacy->name }}</strong>. Total PO lama: <strong>Rp{{ number_format($legacy->total, 0, ',', '.') }}</strong>. {{ $legacy->has_source_lines ? 'Rincian dari workbook sudah diisikan. Periksa produk, jumlah, harga, dan total sebelum mengaktifkan.' : 'Rincian belum ada; lengkapi item hingga totalnya sama sebelum PO diaktifkan.' }}</p></section>@endif
<form method="post" action="{{ $legacy ? route('odoo-import.purchase.store', $legacy->id) : ($order ? route('purchase-orders.update', $order->id) : route('purchase-orders.store')) }}" @unless($legacy || $order || ($source ?? null)) data-draft-key="spending-new" @endunless>
    @csrf @if($order) @method('PUT') @endif
    @include('erp.purchase-fields')
    @if($legacy)<section class="panel"><label><input type="checkbox" name="reviewed_history" value="1" required @checked(old('reviewed_history'))> Saya sudah memastikan PO lama ini belum dicatat ulang sebagai penerimaan atau tagihan di ERP.</label></section>@endif
    <button>{{ $legacy ? 'Aktifkan PO lama' : ($order ? 'Simpan perubahan' : 'Simpan pengeluaran') }}</button>
</form>
@endsection
