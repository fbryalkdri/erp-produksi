@extends('erp.layout')
@section('title', 'Persediaan | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Persediaan bahan</h1><p class="muted">{{ $canManage ? 'Stok siap pakai di gudang bahan baku. Barang yang sudah dipesan ke vendor tampil di kolom Akan masuk.' : 'Stok tersedia setelah dikurangi reservasi.' }}</p></div>
    <div class="page-actions">@include('erp.page-guide', ['page' => 'stock'])
    @if($canManage)<a class="button secondary" href="{{ route('inventory.movements') }}">Riwayat mutasi</a>
    <a class="button secondary" href="{{ route('stock-counts.index') }}">Opname bahan</a>
    @endif
    </div>
</header>
@include('erp.list-search', ['label' => 'Cari nama barang atau SKU'])
<section class="panel flush" data-live-search-results="{{ $rows->total() }}" data-live-refresh>
    <p class="live-stamp muted small-text">Angka diperbarui otomatis, terakhir pukul <time data-live-time>{{ now('Asia/Pontianak')->format('H.i') }}</time></p>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Saldo stok bahan"><table>
        <thead><tr><th scope="col" class="col-product">Produk</th>@if($canManage)<th scope="col" class="num">Fisik</th><th scope="col" class="num">Reservasi</th>@endif<th scope="col" class="num">Tersedia</th>@if($canManage)<th scope="col" class="num">Akan masuk</th><th scope="col" class="num">Minimum</th>@endif @if($canCost)<th scope="col" class="money">Harga modal / pcs</th><th scope="col" class="money">Valuasi</th>@endif</tr></thead>
        <tbody>@forelse($rows as $row)
            <tr><td><span class="cell-stack"><span>{{ $row->name }}</span><span class="muted small-text">{{ $row->sku }}</span></span></td>
                @if($canManage)
                    <td class="num">{{ number_format($row->on_hand ?? 0, 0, ',', '.') }}</td><td class="num">{{ number_format($row->reserved ?? 0, 0, ',', '.') }}</td>
                @endif
                <td class="num">@if($canManage && $row->available < $row->minimum_stock)<span class="status warn">Di bawah minimum</span> @endif{{ number_format($row->available, 0, ',', '.') }}</td>
                @if($canManage)
                    <td class="num">{{ number_format($row->incoming ?? 0, 0, ',', '.') }}</td><td class="num">{{ number_format($row->minimum_stock, 0, ',', '.') }}</td>
                @endif
                @if($canCost)
                    <td class="money">{{ $row->on_hand > 0 ? 'Rp'.number_format($row->stock_value / $row->on_hand, 2, ',', '.') : '—' }}</td>
                    <td class="money">Rp{{ number_format($row->stock_value ?? 0, 0, ',', '.') }}</td>
                @endif
            </tr>
        @empty<tr><td colspan="{{ 2 + ($canManage ? 4 : 0) + ($canCost ? 2 : 0) }}">{{ request('q') ? 'Tidak ada bahan yang cocok dengan pencarian.' : 'Belum ada bahan untuk ditampilkan.' }}</td></tr>@endforelse</tbody>
    </table></div>
    {{ $rows->links() }}
</section>
@if($canManage && $importCandidates->isNotEmpty())
    @php($readyImports = $importCandidates->where('status', 'ready'))
    <section class="panel flush form-actions" aria-labelledby="opening-stock">
        <div class="panel-heading opening-head">
            <div><h2 id="opening-stock">Stok awal</h2><p class="muted">Stok dari data lama belum bisa dipakai untuk order dan produksi sampai diaktifkan sebagai saldo awal. Aktivasi juga mencatat nilai persediaan ke jurnal.</p></div>
            @if($canActivateOpening && $readyImports->isNotEmpty())
                <form class="opening-form" method="post" action="{{ route('inventory.opening-import') }}" data-confirm="Aktifkan {{ $readyImports->count() }} produk sebagai stok awal dan catat nilai persediaan ke jurnal?">@csrf
                    <label>Tanggal saldo awal <input type="date" name="opening_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                    <button>Aktifkan {{ $readyImports->count() }} stok siap</button>
                </form>
            @endif
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Stok awal"><table>
            <thead><tr><th scope="col" class="col-product">Produk</th><th scope="col" class="num">Stok fisik</th><th scope="col" class="num">Tersedia</th>@if($canCost)<th scope="col" class="money">Nilai stok</th>@endif<th scope="col">Status</th></tr></thead>
            <tbody>@foreach($importCandidates as $candidate)
                <tr><td><span class="cell-stack"><a href="{{ route('master.edit', ['products', $candidate['product_id']]) }}">{{ $candidate['name'] }}</a><span class="muted small-text">{{ $candidate['sku'] }}</span></span></td>
                    <td class="num">{{ $candidate['quantity'] === null ? '—' : number_format($candidate['quantity'], 0, ',', '.') }}</td>
                    <td class="num">{{ $candidate['free'] === null ? '—' : number_format($candidate['free'], 0, ',', '.') }}</td>
                    @if($canCost)<td class="money">{{ $candidate['value'] === null ? '—' : 'Rp'.number_format($candidate['value'], 0, ',', '.') }}</td>@endif
                    <td class="status-cell">@if($candidate['status'] === 'ready')<span class="status info">Siap diaktifkan</span>
                        @elseif($candidate['status'] === 'zero')<span class="status neutral">Stok nol</span>
                        @else<span class="cell-stack"><span class="status warn">Perlu dicocokkan</span>@if($candidate['reason'])<span class="muted small-text">{{ $candidate['reason'] }}</span>@endif</span>@endif
                        @if($canCorrectOpening)
                            <a href="{{ route('master.edit', ['products', $candidate['product_id'], 'stock_import' => 1]) }}">Koreksi data impor</a>
                        @endif
                        @if($canActivateOpening && $candidate['status'] === 'reserved')
                            @php($matchingItems = $reservationItems->get($candidate['product_id'], collect()))
                            @if($matchingItems->isNotEmpty())
                                <details class="form-actions">
                                    <summary>Cocokkan {{ number_format($candidate['quantity'] - $candidate['free'], 0, ',', '.') }} pcs reservasi</summary>
                                    <form class="form-grid form-actions" method="post" action="{{ route('inventory.opening-import') }}" data-confirm="Posting saldo awal dan reservasi ke order yang dipilih?">
                                        @csrf
                                        <input type="hidden" name="product_id" value="{{ $candidate['product_id'] }}">
                                        <label class="wide">Tanggal saldo awal <input type="date" name="opening_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                                        @foreach($matchingItems as $item)
                                            <label class="wide">{{ $item->number }} @if($item->reference) (order lama {{ $item->reference }}) @endif · {{ $item->customer }} · Sisa {{ number_format($item->remaining, 0, ',', '.') }} pcs
                                                <input name="reservations[{{ $item->id }}]" type="number" min="0" max="{{ $item->remaining }}" placeholder="Jumlah pcs yang direservasi">
                                            </label>
                                        @endforeach
                                        <div class="wide"><button>Posting stok awal dengan reservasi</button></div>
                                    </form>
                                </details>
                            @else
                                <p class="muted small-text">Belum ada item order aktif untuk SKU ini.</p>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach</tbody>
        </table></div>
    </section>
@endif
@endsection
