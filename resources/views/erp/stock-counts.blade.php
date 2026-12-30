@extends('erp.layout')
@section('title', 'Opname stok | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ route('inventory.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Persediaan</span></a><h1>Opname bahan</h1></div></header>
<form class="panel inline-form" method="post" action="{{ route('stock-counts.store') }}">@csrf
    <label>Bahan <select name="product_id" required><option value="">Pilih bahan</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->sku }} · {{ $product->name }}</option>@endforeach</select></label>
    <button>Ambil snapshot stok</button>
</form>
<section class="panel"><h2>Snapshot dan hasil hitung</h2>
    <ul class="record-list">@forelse($counts as $count)
        <li><strong>{{ $count->sku }} · {{ $count->name }}</strong> · Snapshot {{ $count->snapshot_on_hand }} pcs
            @if($count->actual !== null) · Aktual {{ $count->actual }} pcs · Selisih {{ $count->actual - $count->snapshot_on_hand }} pcs @endif
            @include('erp.status', ['status' => $count->status])
            @if($count->status === 'draft')
                <form class="inline-form form-actions" method="post" action="{{ route('stock-counts.submit', $count->id) }}">@csrf
                    <label>Hitung aktual (pcs) <input type="number" min="0" name="actual" required></label><label>Alasan atau catatan <input name="reason" required></label><button>Ajukan hasil opname</button>
                </form>
                <form class="form-actions" method="post" action="{{ route('stock-counts.destroy', $count->id) }}" data-confirm="Hapus snapshot opname yang belum diajukan?">@csrf @method('DELETE')<button class="danger">Hapus snapshot</button></form>
            @elseif($count->status === 'submitted')
                @can('inventory.approve_count')
                    <form class="inline-form form-actions" method="post" action="{{ route('stock-counts.post', $count->id) }}" data-confirm="Setujui hasil opname dan posting koreksi stok?">@csrf
                        <label>Tanggal posting <input type="date" name="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label><button>Posting koreksi</button>
                    </form>
                @endcan
            @endif
        </li>
    @empty<li class="muted">Belum ada snapshot opname.</li>@endforelse</ul>{{ $counts->links() }}
</section>
@endsection
