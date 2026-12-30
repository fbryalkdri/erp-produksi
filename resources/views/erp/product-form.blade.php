@extends('erp.layout')
@section('title', ($row?->name ?? 'Produk baru').' | CONTOH PRODUKSI')
@section('content')
    @php($parsed = $variant ? \App\Domain\Erp\ProductCatalog::parse($variant->reference) : null)
    @php($baseName = old('name', $row ? \App\Domain\Erp\ProductCatalog::baseName($row) : ($parsed['name'] ?? $variant?->reference)))
    @php($cupType = old('cup_type', $row?->cup_type ?? ($parsed['cup_type'] ?? null)))
    @php($size = old('size', $row?->size ?? ($parsed['size'] ?? null)))
    <header class="page-head">
        <div>
            <a class="breadcrumb" href="{{ route('master.index', ['module' => 'products'] + $listIndexParams) }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Produk</span></a>
            <h1>{{ $row?->name ?? 'Produk baru' }}</h1>
        </div>
        @if($row && $canManage)
            <div class="page-actions icon-actions">
                @include('erp.status', ['status' => $row->active ? 'active' : 'inactive'])
                @if($row->active)
                    <form method="post" action="{{ route('products.status', $row->id) }}" data-confirm="Nonaktifkan {{ $row->name }}? Produk tidak bisa dipilih di order baru.">@csrf @method('PATCH')<input type="hidden" name="active" value="0">
                        <button class="icon-button neutral" data-tooltip="Nonaktifkan" aria-label="Nonaktifkan produk">@include('erp.icon', ['name' => 'eye-off'])</button></form>
                @else
                    <form method="post" action="{{ route('products.status', $row->id) }}">@csrf @method('PATCH')<input type="hidden" name="active" value="1">
                        <button class="icon-button neutral" data-tooltip="Aktifkan" aria-label="Aktifkan produk">@include('erp.icon', ['name' => 'check-circle'])</button></form>
                @endif
                <form method="post" action="{{ route('master.destroy', ['products', $row->id]) }}" data-confirm="Hapus produk {{ $row->name }}? Data ini dihapus permanen.">@csrf @method('DELETE')
                    <button class="icon-button danger-tone" data-tooltip="Hapus produk" aria-label="Hapus produk">@include('erp.icon', ['name' => 'trash'])</button></form>
            </div>
        @endif
    </header>
    @if($openingIssue ?? null)
        <section class="panel next-step" aria-label="Stok impor belum bisa dipakai">
            <p><strong>Stok dari data impor belum bisa dipakai.</strong> {{ $openingIssue['reason'] ?? 'Angka stok impor tidak cocok.' }}</p>
            <a class="button secondary" href="{{ route('master.edit', ['products', $row->id, 'stock_import' => 1]) }}">Koreksi data impor</a>
        </section>
    @endif
    @if($canManage)
        <form class="panel product-form" method="post" action="{{ $row ? route('master.update', ['products', $row->id]) : route('master.store', 'products') }}" data-product-form
            @if(!$row && !$variant) data-draft-key="products-baru" @if(session()->hasOldInput()) data-draft-restore="false" @endif @endif>
            @csrf @if($row) @method('PUT') @endif
            @foreach($listContext as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            @if($variant)<input type="hidden" name="variant" value="{{ $variant->id }}">@endif
            <div class="form-grid">
                <label>Nama produk <input name="name" value="{{ $baseName }}" required maxlength="120" placeholder="Cup" data-name-part></label>
                <label>Jenis cup/lid <input name="cup_type" value="{{ $cupType }}" required maxlength="120" placeholder="Inject datar frosted" data-name-part></label>
                <label>Ukuran <input name="size" value="{{ $size }}" required maxlength="40" placeholder="12 oz" data-name-part></label>
                <label>Harga jual / pcs (Rp) <input name="sale_price" type="number" min="0" max="1000000000" required value="{{ old('sale_price', $row?->sale_price) }}">
                    <small>Dipakai otomatis saat produk dimasukkan ke order. Isi 0 untuk tutup yang ikut paket cup.</small></label>
                @if($canViewStock && ($row || \Illuminate\Support\Facades\Gate::allows('inventory.manage')))
                    @php($onHand = (int) ($stock->on_hand ?? 0))
                    @php($reserved = (int) ($stock->reserved ?? 0))
                    @php($onOrder = (int) ($vendorOrder->on_order ?? 0))
                    @php($waiting = (int) ($vendorOrder->waiting ?? 0))
                    @can('inventory.manage')
                        <label>Stok keseluruhan (pcs) <input name="on_hand" type="number" min="0" max="10000000000" data-stock="total" value="{{ old('on_hand', $onHand) }}">
                            <small>Semua barang yang ada di gudang.</small></label>
                        <label>Stok bisa dipakai (pcs) <input name="available" type="number" min="0" max="10000000000" data-stock="available" value="{{ old('available', $onHand - $reserved) }}" aria-describedby="available-help">
                            <small id="available-help" data-stock-help>Tidak boleh lebih dari stok keseluruhan.</small></label>
                    @else
                        <label>Stok keseluruhan <input type="text" readonly tabindex="-1" value="{{ number_format($onHand, 0, ',', '.') }} pcs"></label>
                        <label>Stok bisa dipakai <input type="text" readonly tabindex="-1" value="{{ number_format($onHand - $reserved, 0, ',', '.') }} pcs"></label>
                    @endcan
                    @if($row)
                        <label>Stok dipesan ke vendor <input type="text" readonly tabindex="-1" value="{{ number_format($onOrder, 0, ',', '.') }} pcs">
                            <small>{{ $waiting > 0 ? number_format($waiting, 0, ',', '.').' pcs sudah datang dan menunggu konfirmasi.' : 'Barang yang dipesan ke vendor dan belum masuk stok.' }}</small></label>
                    @endif
                @endif
            </div>
            <p class="product-name-preview muted">Nama yang disimpan: <strong data-name-preview>{{ \App\Domain\Erp\ProductCatalog::compose((string) $baseName, $cupType, $size) ?: '—' }}</strong></p>
            @if($row && $canConfigureLids && preg_match('/^CUP(?:[-_\s]|$)/i', $row->sku))
                <details class="product-more" @if($errors->has('lid_product_id')) open @endif>
                    <summary>Pengaturan lain</summary>
                    <div class="form-grid">
                        <label>Tutup paket
                            <select name="lid_product_id">
                                <option value="">Tanpa tutup paket</option>
                                @foreach($lidProducts as $lid)
                                    <option value="{{ $lid->id }}" @selected((int) old('lid_product_id', $row->lid_product_id ?? null) === $lid->id)>{{ $lid->name }}{{ $lid->active ? '' : ' (nonaktif)' }}</option>
                                @endforeach
                            </select>
                            <small>Satu tutup ditambahkan untuk setiap cup pada order baru.</small>
                        </label>
                    </div>
                </details>
            @endif
            <div class="form-actions"><button>Simpan produk</button></div>
        </form>
    @else
        <section class="panel">
            <dl class="facts">
                <div><dt>Nama produk</dt><dd>{{ \App\Domain\Erp\ProductCatalog::baseName($row) }}</dd></div>
                <div><dt>Jenis cup/lid</dt><dd>{{ $row->cup_type ?: '—' }}</dd></div>
                <div><dt>Ukuran</dt><dd>{{ $row->size ?: '—' }}</dd></div>
                <div><dt>Harga jual / pcs</dt><dd>Rp{{ number_format($row->sale_price, 0, ',', '.') }}</dd></div>
                @if($canViewStock)
                    <div><dt>Stok keseluruhan</dt><dd>{{ number_format($stock->on_hand ?? 0, 0, ',', '.') }} pcs</dd></div>
                    <div><dt>Stok bisa dipakai</dt><dd>{{ number_format($stock->available ?? 0, 0, ',', '.') }} pcs</dd></div>
                    <div><dt>Stok dipesan</dt><dd>{{ number_format($stock->reserved ?? 0, 0, ',', '.') }} pcs</dd></div>
                @endif
            </dl>
        </section>
    @endif
@endsection
