@extends('erp.layout')
@php($list = $quote ? 'quotations.index' : 'sales-orders.index')
@php($rupiah = fn ($value): string => is_numeric($value) ? 'Rp'.number_format((float) $value, 0, ',', '.') : '—')
@php($editOpen = $errors->hasAny(['reference', 'recorded_at', 'customer_id', 'seller', 'activity', 'total', 'status']) || request('ubah'))
@section('title', $document->reference.' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head">
        <div>
            <a class="breadcrumb no-print" href="{{ route($list) }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Order</span></a>
            <h1>{{ $document->reference }}</h1>
            <p>{{ $document->name }}</p>
        </div>
        <div class="page-actions">
            @if($canEdit)<a class="button secondary no-print" href="#ubah-order">{{ $quote ? 'Ubah dokumen' : 'Ubah order' }}</a>@endif
            @include('erp.status', ['status' => $quote ? 'quotation' : 'confirmed'])
        </div>
    </header>
    @unless($quote)
        <section class="panel next-step no-print" aria-label="Langkah berikutnya">
            @include('erp.icon', ['name' => 'arrow-right'])
            <div>
                <strong>Order lama belum masuk alur kerja</strong>
                <p>{{ $canEdit ? 'Periksa item di bawah, lalu aktifkan order supaya produksi, pengiriman, dan tagihan bisa dibuat seperti order lain.' : 'Minta admin penjualan mengaktifkan order ini supaya produksi, pengiriman, dan tagihan bisa dibuat.' }}</p>
            </div>
            @if($canEdit && ! $products->isEmpty())<a class="button" href="#aktifkan-order">Aktifkan order</a>@endif
        </section>
    @endunless
    <section class="panel">
        <dl class="facts">
            <div><dt>{{ $quote ? 'Tanggal penawaran' : 'Tanggal order' }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($document->recorded_at)->format('d/m/Y') }}</dd></div>
            <div><dt>Customer</dt><dd>
                @if($document->customer_id && auth()->user()->can('customers.manage'))
                    <a href="{{ route('master.edit', ['customers', $document->customer_id]) }}">{{ $document->name }}</a>
                @else
                    {{ $document->name ?? '—' }}
                @endif
            </dd></div>
            <div><dt>Penjual</dt><dd>{{ $seller ?: '—' }}</dd></div>
            <div><dt>Nilai</dt><dd class="tabular">{{ $total }}</dd></div>
        </dl>
        @if($activity)<p class="form-actions">{{ $activity }}</p>@endif
    </section>
    <section class="panel flush" id="order-items">
        <div class="panel-heading"><h2>Item</h2></div>
        @if($details !== [])
            <div class="table-scroll" role="region" aria-label="Item dokumen" tabindex="0"><table>
                <thead><tr><th scope="col">Produk</th><th scope="col">Jumlah</th><th scope="col">Terkirim</th><th scope="col" class="money">Harga/satuan</th><th scope="col" class="money">Total</th></tr></thead>
                <tbody>@foreach($details as $line)
                    <tr>
                        <td><strong>{{ ($line['produk'] ?? '') ?: ($line['deskripsi'] ?? '—') }}</strong>@if(($line['deskripsi'] ?? '') !== '' && ($line['deskripsi'] ?? '') !== ($line['produk'] ?? ''))<br>{{ $line['deskripsi'] }}@endif</td>
                        <td>{{ is_numeric($line['qty'] ?? null) ? number_format((float) $line['qty'], 0, ',', '.').' pcs' : '—' }}</td>
                        <td>{{ is_numeric($line['qty_terkirim'] ?? null) ? number_format((float) $line['qty_terkirim'], 0, ',', '.').' pcs' : '—' }}</td>
                        <td class="money">{{ $rupiah($line['harga_satuan'] ?? null) }}</td>
                        <td class="money">{{ $rupiah($line['subtotal'] ?? null) }}</td>
                    </tr>
                @endforeach</tbody>
            </table></div>
        @else
            <p class="empty">Rincian item belum tersedia untuk dokumen ini.</p>
        @endif
    </section>
    @if($canEdit && !$quote)
        @if($products->isEmpty())
            <p class="notice">Tambahkan produk aktif di katalog sebelum mengisi item order.</p>
        @else
            @php($previousItems = old('snapshot') ? old('items') : $importedLines)
            @php($lines = array_values(is_array($previousItems) ? array_filter($previousItems, 'is_array') : []) ?: [[]])
            <details class="panel no-print" id="aktifkan-order" @if(old('snapshot')) open @endif>
                <summary>{{ $details === [] ? 'Tambah item' : 'Edit item' }} dan aktifkan order</summary>
                <p class="muted form-actions">Cocokkan produk dan harga dengan rincian di atas. Tambahkan baris untuk produk tambahan. Saat disimpan, order ini menjadi order aktif dengan nomor yang sama, lalu bisa diproduksi, dikirim, dan ditagih.</p>
                <form method="post" action="{{ route('sales-orders.document.items.store', $document->id) }}" data-items data-next-index="{{ count($lines) }}">
                    @csrf
                    <input type="hidden" name="snapshot" value="{{ $snapshot }}">
                    <div data-lines>@foreach($lines as $index => $line) @include('erp.item-inputs') @endforeach</div>
                    <template>@include('erp.item-inputs', ['index' => '__index__', 'line' => []])</template>
                    <button type="button" class="secondary" data-add>Tambah item</button>
                    <div class="form-grid form-actions">
                        <label>Total setelah perubahan (Rp) <input type="number" name="expected_total" required min="0" step="1" value="{{ old('expected_total', $rawTotal) }}"></label>
                        <label>Alasan perubahan <input name="reason" required maxlength="2000" value="{{ old('reason', 'Aktifkan order lama') }}"></label>
                    </div>
                    <div class="form-actions"><button>Simpan item dan aktifkan order</button></div>
                </form>
            </details>
        @endif
    @endif
    @if($canEdit)
        <details class="panel no-print" id="ubah-order" @if($editOpen) open @endif>
            <summary>Ubah data order</summary>
            <form method="post" action="{{ route(($quote ? 'quotations' : 'sales-orders').'.document.update', $document->id) }}">
                @csrf @method('PUT')
                <p class="muted form-actions">Perubahan tercatat di audit.</p>
                <div class="form-grid">
                    <label>Referensi order <input name="reference" value="{{ old('reference', $document->reference) }}" required maxlength="120"></label>
                    <label>Tanggal pembuatan <input name="recorded_at" type="datetime-local" step="1" value="{{ old('recorded_at', \Carbon\CarbonImmutable::parse($document->recorded_at)->format('Y-m-d\TH:i:s')) }}" required></label>
                    <label>Pelanggan <select name="customer_id" required>@if(! $document->customer_id)<option value="">Pilih customer ({{ $document->name }})</option>@endif @foreach($customers as $customerId => $customerName)<option value="{{ $customerId }}" @selected((int) old('customer_id', $document->customer_id) === $customerId)>{{ $customerName }}</option>@endforeach</select></label>
                    <label>Penjual <input name="seller" value="{{ old('seller', $seller) }}" maxlength="255"></label>
                    <label>Total (Rp) <input name="total" type="number" step="any" min="0" value="{{ old('total', $rawTotal) }}" required></label>
                    <label>Status <select name="status">@foreach($statuses as $status)<option value="{{ $status }}" @selected(old('status', $document->source_status) === $status)>{{ $status }}</option>@endforeach</select></label>
                    <label class="wide">Aktivitas <textarea name="activity" maxlength="2000">{{ old('activity', $activity) }}</textarea></label>
                </div>
                <div class="form-actions"><button>Simpan perubahan</button></div>
            </form>
        </details>
    @endif
@endsection
