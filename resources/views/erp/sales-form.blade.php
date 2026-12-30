@extends('erp.layout')
@php($route = $quote ? 'quotations' : 'sales-orders')
@php($title = $document ? 'Ubah '.$document->number : ($quote ? 'Buat penawaran' : 'Buat order'))
@section('title', $title.' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head"><div><a class="breadcrumb" href="{{ route($route.'.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Order</span></a><h1>{{ $title }}</h1></div></header>
    @if(!$operational && $products->isEmpty())
        <p class="notice">Belum ada produk aktif. <a href="{{ route('master.index', 'products') }}">Buka Produk</a>.</p>
    @endif
    @php($prefill = !$document && !$quote && request()->filled('customer_id') ? ['customer_id' => (string) request()->integer('customer_id')] : [])
    <form method="post" action="{{ $document ? route($route.'.update', $document->id) : route($route.'.store') }}"
        @unless($document) data-draft-key="{{ $quote ? 'penawaran-baru' : 'order-baru' }}" @if(session()->hasOldInput()) data-draft-restore="false" @endif @if($prefill) data-draft-prefill="{{ json_encode($prefill) }}" @endif @endunless>
        @csrf
        @if($document) @method('PUT') <input type="hidden" name="version" value="{{ $document->version }}"> @endif
        @if($operational)<input type="hidden" name="edit_scope" value="operational">@endif
        @if(! $document && ! $quote && request()->integer('prospek', (int) old('prospek')) > 0)<input type="hidden" name="prospek" value="{{ request()->integer('prospek', (int) old('prospek')) }}">@endif
        <div class="panel form-grid">
            @if($operational)
                <p class="wide muted">Data operasional yang dapat diubah mencakup alamat pengiriman, jadwal, PIC, dan catatan. Alamat baru juga berlaku untuk surat jalan yang masih draft.</p>
            @else
                <label>Pelanggan <select name="customer_id" @required(!$quote)><option value="">Pilih pelanggan</option>@foreach($customers as $id=>$name)<option value="{{ $id }}" @selected((string)$id === (string)old('customer_id', $document?->customer_id ?? ($prefill['customer_id'] ?? null)))>{{ $name }}</option>@endforeach</select>
                    @if(!$document && !$quote && auth()->user()->can('customers.manage'))<small><a href="{{ route('master.create', ['module' => 'customers', 'kembali' => 'order']) }}">+ Pelanggan baru</a> — isian order ini tersimpan otomatis dan bisa dilanjutkan.</small>@endif
                </label>
            @endif
            @if($quote)
                <label>Tanggal penawaran <input type="date" name="issue_date" required value="{{ old('issue_date', $document?->issue_date ?? \App\Domain\Erp\Documents::today()) }}"></label>
                <label>Berlaku sampai <input type="date" name="valid_until" required value="{{ old('valid_until', $document?->valid_until) }}"></label>
            @else
                @unless($operational)<label>Tanggal order <input type="date" name="order_date" required value="{{ old('order_date', $document?->order_date ?? \App\Domain\Erp\Documents::today()) }}"></label>@endunless
                @php($foldExtras = ! $operational && ! $document && ! collect(['requested_on', 'target_on', 'pic_id', 'address', 'urgent', 'terms', 'notes'])->contains(fn ($field) => filled(old($field))) && ! $errors->hasAny(['requested_on', 'target_on', 'pic_id', 'address', 'terms', 'notes']))
                @if($foldExtras)<details class="wide more-fields" data-more-fields><summary>Detail lain (opsional): jadwal kirim, PIC, alamat, termin, catatan</summary><div class="form-grid">@endif
                <label>Tanggal kirim yang diminta customer <input type="date" name="requested_on" value="{{ old('requested_on', $document?->requested_on) }}"><small>Kosongkan bila customer tidak meminta tanggal tertentu.</small></label>
                <label>Target selesai internal <input type="date" name="target_on" value="{{ old('target_on', $document?->target_on) }}"><small>Tenggat untuk tim sendiri, biasanya sebelum tanggal kirim.</small></label>
                <label>Penanggung jawab (PIC) <select name="pic_id"><option value="">{{ $document ? 'Pertahankan PIC saat ini' : 'Saya' }}</option>@foreach($staff as $id=>$name)<option value="{{ $id }}" @selected((string)$id === (string)old('pic_id', $document?->pic_id))>{{ $name }}</option>@endforeach</select></label>
                <label>Alamat pengiriman <input name="address" value="{{ old('address', $document?->address) }}" @required($operational) @unless($operational) placeholder="Kosongkan untuk memakai alamat customer" @endunless></label>
                @if(\App\Domain\Erp\Documents::supportsOrderFlags())
                    <label class="check"><input type="checkbox" name="urgent" value="1" @checked(old('urgent', $document?->urgent ?? false))> Urgent <small>Order urgent tampil paling atas di daftar order.</small></label>
                @endif
            @endif
            @unless($operational)<label>Termin pembayaran <input name="terms" value="{{ old('terms', $document?->terms) }}" placeholder="Contoh: 7 hari setelah pengantaran"></label>@endunless
            <label class="wide">Catatan <textarea name="notes">{{ old('notes', $document?->notes) }}</textarea></label>
            @if(! $quote && ($foldExtras ?? false))</div></details>@endif
            @if($operational || $document?->status === 'confirmed') <label class="wide">Alasan revisi <input name="reason" value="{{ old('return_to') === 'edit' ? '' : old('reason') }}" required></label> @endif
        </div>
        @unless($operational)
        @php($lines = array_values(old('items', $existingLines)))
        <section class="panel" data-items data-next-index="{{ count($lines) }}">
            <h2>Item</h2>
            <div data-lines>@foreach($lines as $index=>$line) @include('erp.item-inputs') @endforeach</div>
            <template>@include('erp.item-inputs', ['index'=>'__index__','line'=>[]])</template>
            <button type="button" class="secondary" data-add>Tambah item</button>
        </section>
        @endunless
        <div class="form-actions actions">
            <button type="submit">{{ $document ? 'Simpan perubahan' : 'Simpan draft' }}</button>
            @if(!$quote && Gate::allows('production.manage'))
                <button type="submit" name="continue_to_production" value="1" class="secondary">
                    {{ !$document || $document->status === 'draft' ? 'Simpan dan konfirmasi' : 'Simpan dan buka produksi' }}
                </button>
            @endif
        </div>
    </form>
    @if($operational)
        <section class="panel flush" id="order-items">
            <div class="panel-heading"><h2>Item dalam order</h2></div>
            <div class="table-scroll" role="region" aria-label="Item dalam order" tabindex="0"><table>
                <thead><tr><th scope="col">Produk</th><th scope="col">Jumlah</th></tr></thead>
                <tbody>@foreach($orderItems as $item)
                    <tr><td>{{ $item->name }}</td><td>{{ number_format($item->units, 0, ',', '.') }} {{ $item->unit }}</td></tr>
                @endforeach</tbody>
            </table></div>
        </section>
        @include('erp.order-append-items', $appendForm + ['returnToEdit' => true])
    @endif
@endsection
