    <section class="panel form-grid">
        <label>Tanggal <input type="date" name="order_date" required value="{{ old('order_date', ($legacy ?? null)?->order_date ?? $order?->order_date ?? \App\Domain\Erp\Documents::today()) }}"></label>
        <label>Vendor <select name="vendor_id" required><option value="">Pilih vendor</option>@foreach($vendors as $vendorId=>$vendorName)<option value="{{ $vendorId }}" @selected((string)$vendorId === (string)old('vendor_id', ($legacy ?? null)?->vendor_id ?? $order?->vendor_id ?? ($source ?? null)?->vendor_id))>{{ $vendorName }}</option>@endforeach</select></label>
        @unless($order?->is_history)
            <label>Perkiraan barang datang (opsional) <input type="date" name="expected_on" value="{{ old('expected_on', $order?->expected_on) }}"></label>
        @endunless
        @if($order?->is_history)
            <label>Total biaya (Rp) <input type="number" name="total" min="0" value="{{ old('total', $order->total) }}"><small>Dipakai bila rincian barang dikosongkan. Bila barang diisi, total mengikuti barang.</small></label>
        @endif
        @if($warehouses->count() > 1)
            <label>Gudang <select name="warehouse_id" required>@foreach($warehouses as $warehouseId=>$warehouse)<option value="{{ $warehouseId }}" @selected((string)$warehouseId === (string)old('warehouse_id', $order?->warehouse_id))>{{ $warehouse }}</option>@endforeach</select></label>
        @else
            <input type="hidden" name="warehouse_id" value="{{ $warehouses->keys()->first() }}">
        @endif
        <label class="wide">Catatan (opsional) <textarea name="notes" rows="2">{{ old('notes', $order?->notes) }}</textarea></label>
    </section>
    @php($lines = array_values(old('items', $lines)))
    <section class="panel" data-items data-next-index="{{ count($lines) }}">
        <h2>Barang @if($order?->is_history)<small class="muted">(opsional; tidak mengubah stok)</small>@endif</h2>
        <div data-lines>@foreach($lines as $index=>$line) @include('erp.item-inputs', ['purchasing' => true]) @endforeach</div>
        <template>@include('erp.item-inputs', ['index'=>'__index__','line'=>[], 'purchasing'=>true])</template>
        <button type="button" class="secondary" data-add>Tambah item</button>
    </section>
