@php($detailsFailed = (bool) old('edit_details'))
<form class="panel inline-edit no-print-form" method="post" action="{{ route('sales-orders.details.update', $document->id) }}" data-inline-edit>
    @csrf @method('PUT')
    <input type="hidden" name="version" value="{{ $document->version }}">
    <input type="hidden" name="edit_details" value="1">
    <dl class="facts">
        @if($detailCustomers)
            <div><dt><label for="order-customer">Pelanggan</label></dt><dd><select id="order-customer" name="customer_id" class="inline-input">@foreach($detailCustomers as $id => $name)<option value="{{ $id }}" @selected((string) $id === (string) ($detailsFailed ? old('customer_id') : $document->customer_id))>{{ $name }}</option>@endforeach</select></dd></div>
            <div><dt><label for="order-date">Tanggal order</label></dt><dd><input id="order-date" class="inline-input" type="date" name="order_date" required value="{{ $detailsFailed ? old('order_date') : $document->order_date }}"></dd></div>
        @else
            <div><dt>Tanggal order</dt><dd>{{ \Carbon\CarbonImmutable::parse($document->order_date)->format('d/m/Y') }}</dd></div>
        @endif
        @if($document->status === 'draft' && \App\Domain\Erp\Documents::supportsOffers())
            <div><dt><label for="order-valid-until">Berlaku sampai</label></dt><dd><input id="order-valid-until" class="inline-input" type="date" name="valid_until" value="{{ $detailsFailed ? old('valid_until') : $document->valid_until }}"></dd></div>
        @endif
        <div class="fact-wide"><dt><label for="order-address">Alamat pengiriman</label></dt><dd><textarea id="order-address" class="inline-input" name="address" rows="2" required maxlength="2000">{{ $detailsFailed ? old('address') : $document->address }}</textarea></dd></div>
        @include('erp.order-payment-facts')
        @if(\App\Domain\Erp\Documents::supportsOrderFlags())
            <div><dt>Prioritas</dt><dd><label class="check"><input type="checkbox" name="urgent" value="1" @checked($detailsFailed ? old('urgent') : $document->urgent)> Urgent</label></dd></div>
        @endif
        <div class="fact-wide"><dt><label for="order-notes">Catatan</label></dt><dd><textarea id="order-notes" class="inline-input" name="notes" rows="1" maxlength="4000" placeholder="Tambah catatan">{{ $detailsFailed ? old('notes') : $document->notes }}</textarea></dd></div>
    </dl>
    <div class="inline-save" data-inline-save @unless($detailsFailed) hidden @endunless>
        <span class="muted small-text">Ada perubahan yang belum disimpan.</span>
        <button type="reset" class="secondary">Batal</button>
        <button type="submit">Simpan</button>
    </div>
</form>
