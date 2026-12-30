<fieldset class="item">
    <legend>Item {{ is_numeric($index) ? $index + 1 : '' }}</legend>
    <div class="grid-3">
        <label>Deskripsi <input name="items[{{ $index }}][description]" value="{{ $line['description'] ?? '' }}" required maxlength="255"></label>
        <label>Jumlah <input name="items[{{ $index }}][quantity]" type="number" min="1" max="1000000" value="{{ $line['quantity'] ?? 1 }}" required></label>
        <label>Harga per satuan (Rp) <input name="items[{{ $index }}][unit_price]" type="number" min="0" max="1000000000" value="{{ $line['unit_price'] ?? 0 }}" required></label>
        <label>Diskon item (Rp) <input name="items[{{ $index }}][discount]" type="number" min="0" value="{{ $line['discount'] ?? 0 }}"></label>
    </div>
    <button class="secondary remove-item" type="button" data-remove>Hapus item</button>
</fieldset>
