<fieldset class="item form-actions">
    <legend>Baris {{ is_numeric($index) ? $index + 1 : '' }}</legend>
    <div class="form-grid">
        <label class="wide">Keterangan <input name="lines[{{ $index }}][description]" maxlength="500" value="{{ $line['description'] ?? '' }}" placeholder="Contoh: listrik bulan Desember" required></label>
        <label>Kategori <select name="lines[{{ $index }}][account_id]" required>
            <option value="">Pilih kategori</option>
            @foreach($accounts as $account)<option value="{{ $account->id }}" @selected((string)($line['account_id'] ?? '') === (string)$account->id)>{{ $account->name }}</option>@endforeach
        </select></label>
        <label>Nilai (Rp) <input type="number" name="lines[{{ $index }}][amount]" min="1" step="1" value="{{ $line['amount'] ?? '' }}" required></label>
    </div>
    <button type="button" class="secondary" data-remove>Hapus baris</button>
</fieldset>
