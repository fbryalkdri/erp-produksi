@extends('erp.layout')
@section('title', ($row?->name ?? $title).' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head"><div><a class="breadcrumb" href="{{ $correctOpening ? route('master.edit', ['products', $row->id]) : route('master.index', ['module' => $module] + $listIndexParams) }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>{{ $correctOpening ? 'Detail produk' : $title }}</span></a><h1>{{ $row?->name ?? ($variant ? 'Lengkapi produk' : 'Tambah '.strtolower($title)) }}</h1></div>
        @if($row && $canManage && ! $correctOpening && in_array($module, ['customers', 'vendors', 'products', 'leads'], true))
            <form method="post" action="{{ route('master.destroy', [$module, $row->id]) }}" data-confirm="Hapus {{ strtolower($title) }} {{ $row->name }}? Data ini dihapus permanen.">@csrf @method('DELETE')<button class="danger">@include('erp.icon', ['name' => 'trash'])Hapus {{ strtolower($title) }}</button></form>
        @endif
    </header>
    @if($canManage)
        <form class="panel" method="post" action="{{ $row ? route('master.update', [$module, $row->id]) : route('master.store', $module) }}"
            @if(!$row && !$variant && !$correctOpening) data-draft-key="{{ $module }}-baru" @if(session()->hasOldInput()) data-draft-restore="false" @endif @endif>
            @csrf
            @if(!$row && $module === 'customers' && request('kembali', old('kembali')) === 'order')<input type="hidden" name="kembali" value="order">@endif
            @foreach($listContext as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            @if($variant)<input type="hidden" name="variant" value="{{ $variant->id }}">@endif
            @if($correctOpening)<input type="hidden" name="stock_import" value="1">@endif
            @if($row) @method('PUT') @endif
            <div class="form-grid">
                @unless($correctOpening)<label>{{ $module === 'leads' ? 'Nama calon customer' : 'Nama' }} <input name="name" value="{{ old('name', $row?->name ?? $variant?->reference) }}" required maxlength="255"></label>@endunless
                @if($module === 'products')
                    <label>SKU <input name="sku" value="{{ old('sku', $row?->sku ?? ($suggestion['sku'] ?? null)) }}" required maxlength="60">@if($variant)<small>Disarankan dari nama produk.</small>@endif</label>
                    <label>Tipe <select name="type" required>@foreach(['raw'=>'Bahan baku','consumable'=>'Bahan habis pakai','finished'=>'Barang jadi','service'=>'Jasa'] as $key=>$label)<option value="{{ $key }}" @selected(old('type', $row?->type ?? 'raw') === $key)>{{ $label }}</option>@endforeach</select></label>
                    <label>Jenis cup/lid <input name="cup_type" value="{{ old('cup_type', $row?->cup_type ?? ($suggestion['cup_type'] ?? null)) }}"></label>
                    <label>Ukuran <input name="size" value="{{ old('size', $row?->size ?? ($suggestion['size'] ?? null)) }}"></label>
                    <label>Harga jual / pcs (Rp) <input name="sale_price" type="number" min="0" @required(! $variant) value="{{ old('sale_price', $row?->sale_price ?? ($variant ? '' : 0)) }}">@if($variant)<small>Boleh dikosongkan dan diisi saat membuat order.</small>@endif</label>
                    <label>Stok minimum (pcs) <input name="minimum_stock" type="number" min="0" required value="{{ old('minimum_stock', $row?->minimum_stock ?? 0) }}"></label>
                    @if($canConfigureLids && (! $row || preg_match('/^CUP(?:[-_\s]|$)/i', $row->sku)))
                        <label>Tutup paket (SKU LID)
                            <select name="lid_product_id">
                                <option value="">Pilih pasangan tutup</option>
                                @foreach($lidProducts as $lid)
                                    <option value="{{ $lid->id }}" @selected((int) old('lid_product_id', $row->lid_product_id ?? null) === $lid->id)>{{ $lid->sku }} · {{ $lid->name }}{{ $lid->active ? '' : ' (nonaktif)' }}</option>
                                @endforeach
                            </select>
                            <small>Satu tutup ditambahkan untuk setiap cup pada penawaran dan order baru.</small>
                        </label>
                    @endif
                @else
                    <label>{{ $module === 'leads' ? 'PIC (orang yang dihubungi)' : 'Nama kontak' }} <input name="contact" value="{{ old('contact', $row?->contact) }}"></label>
                    <label>Telepon <input name="phone" type="tel" value="{{ old('phone', $row?->phone) }}"></label>
                    <label>Email <input name="email" type="email" value="{{ old('email', $row?->email) }}"></label>
                @endif
                @if($module === 'leads')
                    @php($sources = \App\Domain\Erp\Crm::SOURCES)
                    @php($currentSource = old('source', $row?->source))
                    <label>Sumber prospek
                        <select name="source"><option value="">Pilih sumber</option>@foreach(array_unique(array_filter([...$sources, $currentSource])) as $source)<option value="{{ $source }}" @selected($currentSource === $source)>{{ $source }}</option>@endforeach</select>
                    </label>
                    @if(\App\Domain\Erp\Crm::supported())
                        <label>Ditangani oleh
                            <select name="pic_id"><option value="">Saya</option>@foreach($leadPics as $picId => $picName)<option value="{{ $picId }}" @selected((string) $picId === (string) old('pic_id', $row?->pic_id ?? ''))>{{ $picName }}</option>@endforeach</select>
                        </label>
                    @endif
                    <label>Estimasi nilai (Rp) <input name="estimated_value" type="number" min="0" required value="{{ old('estimated_value', $row?->estimated_value ?? 0) }}"></label>
                    @php($isLost = old('status', $row?->status) === 'lost')
                    <label>Tahap <select name="status">@foreach($isLost ? [...\App\Domain\Erp\Crm::STAGES, 'lost' => 'Gagal'] : \App\Domain\Erp\Crm::STAGES as $key => $label)<option value="{{ $key }}" @selected(old('status', $row?->status ?? 'contact') === $key)>{{ $label }}</option>@endforeach</select></label>
                    @if($isLost && \App\Domain\Erp\Crm::supported())
                        <label>Alasan gagal <select name="lost_category"><option value="">—</option>@foreach(\App\Domain\Erp\Crm::LOST_REASONS as $key => $label)<option value="{{ $key }}" @selected(old('lost_category', $row?->lost_category ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
                    @endif
                    @if($isLost)<label>Catatan alasan gagal <input name="lost_reason" value="{{ old('lost_reason', $row?->lost_reason) }}"></label>@endif
                    <label class="wide">Catatan <textarea name="notes">{{ old('notes', $row?->notes) }}</textarea></label>
                @else
                    <label>Status <select name="active"><option value="1" @selected(old('active', $row?->active ?? true))>Aktif</option><option value="0" @selected(!old('active', $row?->active ?? true))>Nonaktif</option></select></label>
                    @if($module !== 'products')<label class="wide">Alamat <textarea name="address">{{ old('address', $row?->address) }}</textarea></label>@endif
                    @if($module === 'customers')<label class="check"><input type="hidden" name="reminder_opt_out" value="0"><input type="checkbox" name="reminder_opt_out" value="1" @checked(old('reminder_opt_out', $row?->reminder_opt_out))> Hentikan pengingat repeat order</label>@endif
                @endif
            </div>
            @if($stockValues)
                <h2 class="form-actions">Data stok awal impor</h2>
                <p class="muted">Angka impor berlaku untuk pengiriman setelah diposting sebagai stok awal. Perubahan tercatat di audit.</p>
                <div class="form-grid">
                    @foreach($stockValues as $key => $value)
                        <label>{{ $stockFields[$key][1] }} <input name="stock[{{ $key }}]" type="number" step="any" value="{{ old('stock.'.$key, $value) }}"></label>
                    @endforeach
                </div>
            @endif
            <div class="form-actions"><button>{{ $correctOpening ? 'Simpan data stok awal' : 'Simpan '.strtolower($title) }}</button></div>
        </form>
    @else
        <section class="panel"><dl class="facts"><div><dt>SKU</dt><dd>{{ $row->sku }}</dd></div><div><dt>Harga jual / pcs</dt><dd>Rp{{ number_format($row->sale_price, 0, ',', '.') }}</dd></div><div><dt>Stok minimum</dt><dd>{{ $row->minimum_stock }} pcs</dd></div></dl></section>
    @endif
    @if($canViewActiveStock)
        <section class="panel">
            <h2>Persediaan aktif</h2>
            <dl class="facts">
                <div><dt>Stok fisik</dt><dd>{{ number_format($activeStock->on_hand ?? 0, 0, ',', '.') }} pcs</dd></div>
                <div><dt>Reservasi</dt><dd>{{ number_format($activeStock->reserved ?? 0, 0, ',', '.') }} pcs</dd></div>
                <div><dt>Stok tersedia</dt><dd>{{ number_format($activeStock->available ?? 0, 0, ',', '.') }} pcs</dd></div>
                @can('finance.view_cost')
                    <div><dt>Valuasi</dt><dd>Rp{{ number_format($activeStock->stock_value ?? 0, 0, ',', '.') }}</dd></div>
                @endcan
            </dl>
            @if($openingStatus === 'ready')
                <p class="muted form-hint">Stok migrasi siap diaktifkan.</p>
                @if($canActivateOpening)
                    <form class="inline-form form-actions" method="post" action="{{ route('inventory.opening-import') }}" data-confirm="Aktifkan stok awal produk ini dan catat nilai persediaannya ke jurnal?">
                        @csrf
                        <input type="hidden" name="product_id" value="{{ $row->id }}">
                        <label>Tanggal saldo awal <input type="date" name="opening_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                        <button>Aktifkan stok awal</button>
                    </form>
                @endif
            @elseif(in_array($openingStatus, ['blocked', 'reserved'], true))
                <p class="muted form-hint">Stok awal impor perlu dicocokkan di Persediaan.</p>
                @can('inventory.manage')
                    <a href="{{ route('inventory.index') }}#opening-stock">Lihat stok awal</a>
                @endcan
            @elseif($openingStatus === 'active')
                <p class="muted form-hint">Stok awal migrasi sudah diposting.</p>
            @endif
        </section>
    @endif
    @if($row && $module === 'products' && ! $correctOpening)
        <section class="panel"><h2>Konversi satuan</h2>
            <ul class="record-list">@forelse($conversions as $conversion)<li>1 {{ $conversion->unit }} = {{ number_format($conversion->pcs_per_unit, 0, ',', '.') }} pcs
                @if($canManage)<form method="post" action="{{ route('products.conversion.destroy', [$row->id, $conversion->unit]) }}" data-confirm="Hapus konversi satuan {{ $conversion->unit }}?">@csrf @method('DELETE')<button class="link-button">Hapus</button></form>@endif
            </li>@empty<li class="muted">Produk memakai satuan dasar pcs.</li>@endforelse</ul>
            @if($canManage)<form class="inline-form form-actions" method="post" action="{{ route('products.conversion', $row->id) }}">@csrf
                <label>Satuan <input name="unit" placeholder="dus" required></label><label>Pcs per satuan <input type="number" name="pcs_per_unit" min="1" required></label><button>Simpan konversi</button>
            </form>@endif
        </section>
    @endif
    @if($row && $module === 'leads')
        @php($offeredOrder = ($row->sales_order_id ?? null) ? \Illuminate\Support\Facades\DB::table('sales_orders')->where('id', $row->sales_order_id)->where('status', '!=', 'cancelled')->value('id') : null)
        @if($offeredOrder || $row->customer_id || ($row->status !== 'lost' && auth()->user()->can('sales.manage')))
            <section class="panel lead-next"><h2>Penawaran &amp; customer</h2>
                <div class="page-actions">
                    @if($offeredOrder)
                        <a class="button" href="{{ route('sales-orders.show', $offeredOrder) }}">{{ $row->status === 'won' ? 'Lihat order' : 'Lihat penawaran' }}</a>
                    @elseif($row->status !== 'lost' && auth()->user()->can('sales.manage'))
                        <form method="post" action="{{ route('crm.offer', $row->id) }}">@csrf<button>Buat penawaran</button></form>
                    @endif
                    @if($row->customer_id)<a class="button secondary" href="{{ route('master.edit', ['customers', $row->customer_id]) }}">Buka customer</a>@endif
                </div>
                <p class="muted">Penawaran dibuat sebagai draft order. Saat order itu dikonfirmasi, prospek otomatis menjadi Deal.</p>
            </section>
        @endif
        <section class="panel"><h2>Catatan &amp; follow-up</h2>
            <form class="inline-form" method="post" action="{{ route('leads.follow-up', $row->id) }}">@csrf
                <label>Catatan / rencana <input name="description" required placeholder="Contoh: kirim katalog via WA"></label><label>Follow-up pada (opsional) <input type="date" name="follow_up_on"></label><button>Simpan</button>
            </form>
            <ul class="record-list form-actions">@foreach($activities as $activity)
                <li>{{ $activity->description }} @if($activity->follow_up_on)<span class="muted">· follow-up {{ \Carbon\CarbonImmutable::parse($activity->follow_up_on)->format('d/m/Y') }}@if($activity->done_at) (selesai)@endif</span>@endif
                    @if($canManage)<details class="form-actions"><summary>Ubah aktivitas</summary>
                        <form class="inline-form form-actions" method="post" action="{{ route('leads.follow-up.update', [$row->id, $activity->id]) }}">@csrf @method('PUT')
                            <label>Aktivitas <input name="description" value="{{ $activity->description }}" required></label>
                            <label>Tindak lanjut pada <input type="date" name="follow_up_on" value="{{ $activity->follow_up_on }}"></label>
                            <button>Simpan perubahan</button>
                        </form>
                    </details>@endif
                    @if($activity->follow_up_on && !$activity->done_at)<form method="post" action="{{ route('leads.follow-up.complete', [$row->id, $activity->id]) }}">@csrf<button class="link-button">Tandai selesai</button></form>@endif
                    @if($canManage)<form method="post" action="{{ route('leads.follow-up.destroy', [$row->id, $activity->id]) }}" data-confirm="Hapus aktivitas prospek ini?">@csrf @method('DELETE')<button class="link-button">Hapus</button></form>@endif
                </li>
            @endforeach</ul>
        </section>
    @endif
@endsection
