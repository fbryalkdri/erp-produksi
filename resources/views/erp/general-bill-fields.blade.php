    <section class="panel form-grid">
        <label>Tanggal <input type="date" name="issue_date" value="{{ old('issue_date', $bill?->issue_date ?? \App\Domain\Erp\Documents::today()) }}" required></label>
        <label>Pemasok <select name="vendor_id" required><option value="">Pilih pemasok</option>
            @foreach($vendors as $vendorId => $vendorName)<option value="{{ $vendorId }}" @selected((string)old('vendor_id', $bill?->vendor_id) === (string)$vendorId)>{{ $vendorName }}</option>@endforeach
        </select></label>
        @if($bill?->odoo_import_row_id)
            <label>Jatuh tempo <input type="date" name="due_date" value="{{ old('due_date', $bill->due_date) }}"></label>
            <label>Total (Rp) <input type="number" name="total" min="1" value="{{ old('total', $bill->total) }}"><small>Dipakai bila rincian dikosongkan. Bila rincian diisi, total mengikuti rincian.</small></label>
        @else
        <label>No. nota pemasok (opsional) <input name="vendor_reference" maxlength="128" value="{{ old('vendor_reference', $bill && $bill->vendor_reference !== $bill->number ? $bill->vendor_reference : '') }}"></label>
        @endif
    </section>
    @php($billLines = array_values(old('lines', $lines)))
    <section class="panel" data-items data-next-index="{{ count($billLines) }}">
        <h2>Rincian @if($bill?->odoo_import_row_id)<small class="muted">(opsional)</small>@endif</h2>
        <div data-lines>@foreach($billLines as $index => $line) @include('erp.general-bill-line') @endforeach</div>
        <template>@include('erp.general-bill-line', ['index' => '__index__', 'line' => []])</template>
        <button type="button" class="secondary" data-add>Tambah baris</button>
    </section>
