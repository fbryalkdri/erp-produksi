@extends('erp.layout')
@section('title', $title.' | CONTOH PRODUKSI')
@section('content')
    @php($canDelete = $canManage && in_array($module, ['customers', 'vendors', 'products', 'leads'], true))
    @php($showStock = $module === 'products' && \Illuminate\Support\Facades\Gate::allows('inventory.view'))
    @php($listContext = array_filter(['list_q' => request('q'), 'list_status' => $module === 'products' ? request('product_status') : null, 'list_page' => request('page')], fn ($value) => filled($value)))
    <header class="page-head">
        <div><h1>{{ $module === 'products' && $showStock ? 'Produk & stok' : $title }}</h1><p class="muted tabular" data-live-search-count>{{ number_format($rows->total(), 0, ',', '.') }} {{ strtolower($title) }}</p></div>
        <div class="page-actions">
            @if($module === 'products')@include('erp.page-guide', ['page' => 'products'])@endif
            @if($module === 'products' && \Illuminate\Support\Facades\Gate::allows('inventory.manage'))
                <a class="button secondary" href="{{ route('inventory.movements') }}">Riwayat stok</a>
                <a class="button secondary" href="{{ route('stock-counts.index') }}">Opname</a>
            @endif
            @if($canManage)<a class="button" href="{{ route('master.create', ['module' => $module] + $listContext) }}">Tambah {{ strtolower($title) }}</a>@endif
            @if($module === 'vendors' && \Illuminate\Support\Facades\Gate::allows('odoo.upload'))<a class="button secondary" href="{{ route('odoo-import.index') }}#unggah-vendor">Unggah vendor XLSX</a>@endif
        </div>
    </header>
    @include('erp.pending-receipts')
    <form data-live-search class="panel filters" method="get">
        <label>Cari {{ strtolower($title) }}
            <input type="search" maxlength="120" name="q" value="{{ request('q') }}" placeholder="{{ $module === 'products' ? 'Nama, jenis, atau ukuran' : 'Nama, email, atau telepon' }}">
        </label>
        @if($module === 'products')
            <label>Status
                <select name="product_status">
                    <option value="">Semua produk</option>
                    @foreach(['active' => 'Aktif', 'inactive' => 'Nonaktif'] as $key => $label)
                        <option value="{{ $key }}" @selected(request('product_status') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Stok
                <select name="stok">
                    <option value="">Semua stok</option>
                    <option value="minimum" @selected(request('stok') === 'minimum')>Di bawah minimum</option>
                </select>
            </label>
        @endif
    </form>
    <section class="panel flush" data-live-search-results="{{ $rows->total() }}" aria-label="Daftar {{ strtolower($title) }}">
        @if($rows->isEmpty())
            <p class="empty">{{ request('q') ? 'Tidak ada hasil yang cocok dengan pencarian.' : 'Belum ada data '.strtolower($title).'.' }}</p>
        @else
            <div class="table-scroll" tabindex="0" role="region" aria-label="Daftar {{ strtolower($title) }}" data-stack>
                <table>
                    <thead><tr><th scope="col">Nama</th>@if($module === 'products')<th scope="col" class="money">Harga jual / pcs</th>@if($showStock)<th scope="col" class="num">Stok keseluruhan</th><th scope="col" class="num">Stok bisa dipakai</th><th scope="col" class="num">Dipesan ke vendor</th>@endif @else<th scope="col">Kontak</th><th scope="col">Email</th>@endif<th scope="col">Status</th>@if($canDelete)<th scope="col" class="actions-col"><span class="sr-only">Aksi</span></th>@endif</tr></thead>
                    <tbody>@foreach($rows as $row)
                        <tr><td class="name-cell">@if($row->imported ?? false)<a href="{{ route('products.variant', ['id' => $row->id] + $listContext) }}">{{ $row->name }}</a>
                            @elseif($canManage || $module === 'products')<a href="{{ route('master.edit', ['module' => $module, 'id' => $row->id] + $listContext) }}">{{ $row->name }}</a>@else{{ $row->name }}@endif</td>
                            @if($module === 'products')<td class="money">@if((int) $row->sale_price === 0 && ! preg_match('/\b(lid|tutup)\b/i', $row->name))<span class="status warn">Isi harga</span>@else Rp{{ number_format($row->sale_price, 0, ',', '.') }}@endif</td>
                                @if($showStock)<td class="num" data-label="Stok">{{ number_format($row->on_hand, 0, ',', '.') }} pcs</td><td class="num" data-label="Bisa dipakai">{{ number_format($row->available, 0, ',', '.') }} pcs @if(($row->minimum_stock ?? 0) > 0 && $row->available < $row->minimum_stock)<span class="status warn">Di bawah minimum</span>@endif</td><td class="num" data-label="Dipesan ke vendor">{{ number_format($row->on_order, 0, ',', '.') }} pcs @if($row->waiting > 0)<span class="status warn">{{ number_format($row->waiting, 0, ',', '.') }} menunggu konfirmasi</span>@endif</td>@endif
                            @else<td>{{ $row->phone ?: ($row->contact ?: '—') }}</td><td>{{ $row->email ?: '—' }}</td>@endif
                            <td>@include('erp.status', ['status' => $row->catalog_status ?? $row->status ?? ($row->active ? 'active' : 'inactive')])</td>
                            @if($canDelete)
                                <td class="actions-col">
                                    @if($row->imported ?? false)
                                        @include('erp.product-variant-archive', [
                                            'variantId' => $row->id,
                                            'variantName' => $row->name,
                                            'archived' => $row->catalog_status === 'archived',
                                            'compact' => true,
                                        ])
                                    @else
                                        <details class="row-menu">
                                            <summary class="icon-button neutral" title="Aksi" aria-label="Aksi untuk {{ $row->name }}">@include('erp.icon', ['name' => 'more'])</summary>
                                            <div class="row-menu-panel" role="menu">
                                                @if($module === 'products')
                                                    @php($isActive = ($row->catalog_status ?? 'active') === 'active')
                                                    @if($isActive)
                                                        <form method="post" action="{{ route('products.status', $row->id) }}" data-confirm="Nonaktifkan {{ $row->name }}? Produk tidak bisa dipilih di order baru.">@csrf @method('PATCH')<input type="hidden" name="active" value="0">
                                                            <button role="menuitem">@include('erp.icon', ['name' => 'eye-off'])Nonaktifkan</button></form>
                                                    @else
                                                        <form method="post" action="{{ route('products.status', $row->id) }}">@csrf @method('PATCH')<input type="hidden" name="active" value="1">
                                                            <button role="menuitem">@include('erp.icon', ['name' => 'check-circle'])Aktifkan</button></form>
                                                    @endif
                                                @endif
                                                <form method="post" action="{{ route('master.destroy', [$module, $row->id]) }}" data-confirm="Hapus {{ strtolower($title) }} {{ $row->name }}? Data ini dihapus permanen.">
                                                    @csrf @method('DELETE')
                                                    <button role="menuitem" class="is-danger" aria-label="Hapus {{ $row->name }}">@include('erp.icon', ['name' => 'trash'])Hapus</button>
                                                </form>
                                            </div>
                                        </details>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach</tbody>
                </table>
            </div>
            {{ $rows->links() }}
        @endif
    </section>
    @include('erp.list-export')
@endsection
