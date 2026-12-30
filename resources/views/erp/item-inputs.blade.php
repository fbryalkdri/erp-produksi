<fieldset class="item">
    <legend @class(['sr-only' => $simple ?? false])>Item {{ is_numeric($index) ? $index + 1 : '' }}</legend>
    <div @class(['grid-3' => ! ($simple ?? false), 'item-row' => $simple ?? false])>
        <label>Produk
            <select name="items[{{ $index }}][product_id]" data-item-product required><option value="">Pilih produk</option>
                @foreach($products as $product)<option value="{{ $product->id }}" @if(! ($purchasing ?? false) && isset($product->sale_price)) data-price="{{ (int) $product->sale_price }}" @endif @selected((string)$product->id === (string)($line['product_id'] ?? ''))>{{ $product->name }}@if(($purchasing ?? false) && isset($product->available)) (stok {{ number_format($product->available, 0, ',', '.') }} pcs)@endif</option>@endforeach
            </select>
        </label>
        <label>Jumlah <input type="number" min="1" max="1000000" name="items[{{ $index }}][units]" required value="{{ $line['units'] ?? 1 }}"></label>
        @if($simple ?? false)
            @php($listedPrice = collect($products)->firstWhere('id', (int) ($line['product_id'] ?? 0))?->sale_price)
            <label>Harga per satuan (Rp) <input name="items[{{ $index }}][unit_price]" type="number" min="0" max="1000000000" data-item-price value="{{ $line['unit_price'] ?? $listedPrice ?? '' }}" placeholder="Harga produk"></label>
        @endif
        <label>Satuan <select name="items[{{ $index }}][unit]" data-item-unit><option value="pcs">pcs</option>@foreach($conversions as $conversion)<option data-product="{{ $conversion->product_id }}" value="{{ $conversion->unit }}" @selected($conversion->unit === ($line['unit'] ?? '') && (string)$conversion->product_id === (string)($line['product_id'] ?? ''))>{{ $conversion->unit }}</option>@endforeach</select></label>
        @unless($simple ?? false)
        <label>Harga per satuan (Rp) <input name="items[{{ $index }}][unit_price]" type="number" min="0" value="{{ $line['unit_price'] ?? '' }}" @required($purchasing ?? false) placeholder="{{ ($purchasing ?? false) ? 'Harga beli' : 'Kosongkan untuk harga jual produk' }}"></label>
        <label>Diskon item (Rp) <input name="items[{{ $index }}][discount]" type="number" min="0" value="{{ $line['discount'] ?? 0 }}"></label>
        <label>Keterangan item (opsional) <input placeholder="{{ ($purchasing ?? false) ? 'Contoh: ukuran atau merek' : 'Contoh: sablon 2 warna, logo depan' }}" name="items[{{ $index }}][description]" value="{{ $line['description'] ?? '' }}"></label>
        @endunless
    </div>
    <button class="secondary remove-item" type="button" data-remove>Hapus item</button>
</fieldset>
