@extends('erp.layout')
@section('title', ($bill ? 'Ubah tagihan '.$bill->number : 'Catat tagihan').' | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ $bill ? route('general-bills.show', $bill->id) : route('general-bills.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Tagihan</span></a><h1>{{ $bill ? 'Ubah tagihan '.$bill->number : 'Catat tagihan' }}</h1><p class="muted">Untuk listrik, sewa, ongkir, gaji, dan pengeluaran lain. Pembelian cup dan lid dicatat di Biaya Operasional.</p></div></header>
<form method="post" action="{{ $bill ? route('general-bills.update', $bill->id) : route('general-bills.store') }}" @unless($bill) data-draft-key="bill-new" @endunless>
    @csrf @if($bill) @method('PUT') @endif
    @include('erp.general-bill-fields')
    <div class="form-actions"><button type="submit">Simpan tagihan</button></div>
</form>
@endsection
