<form @class(['doc-form' => $inline ?? false, 'form-grid form-actions' => ! ($inline ?? false)]) method="post" enctype="multipart/form-data" action="{{ route('work-orders.store', $document->id) }}" data-work-order-form>@csrf @if($inline ?? false)<input type="hidden" name="return_to" value="order">@endif
    <label class="doc-wide">Item <select name="sales_order_item_id" required data-work-item>
        @foreach($items as $item)
            @if($workTargets->has($item->id))
                <option value="{{ $item->id }}" data-remaining="{{ $workTargets->get($item->id) }}" @selected((int) old('sales_order_item_id') === $item->id)>{{ $item->name }} · Sisa target {{ number_format($workTargets->get($item->id), 0, ',', '.') }} pcs</option>
            @endif
        @endforeach
    </select></label>
    <label>Target (pcs) <input type="number" name="target_quantity" min="1" required value="{{ old('target_quantity') }}" data-work-target></label>
    <label>PIC <select name="assigned_to" required>@foreach($staff as $id=>$name)<option value="{{ $id }}" @selected((string) old('assigned_to') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    <label>Target selesai <input type="date" name="target_on"></label>
    @if($canChooseDesign)
        <label>Desain produksi
            <select name="requires_design">
                <option value="">Otomatis (LID tanpa desain)</option>
                <option value="1" @selected((string) old('requires_design') === '1')>Perlu desain</option>
                <option value="0" @selected((string) old('requires_design') === '0')>Tanpa desain</option>
            </select>
        </label>
    @endif
    <label>File desain (opsional)
        <input type="file" name="design" accept="application/pdf,image/png,image/jpeg">
        @unless($inline ?? false)<small>PDF, PNG, atau JPG. Jika diunggah, desain menunggu persetujuan sebelum produksi.</small>@endunless
    </label>
    <label @class(['wide' => ! ($inline ?? false), 'doc-rest' => $inline ?? false])>Catatan <input name="notes" value="{{ old('notes') }}"></label>
    @if($inline ?? false)
        <p class="muted small-text doc-wide">File desain PDF, PNG, atau JPG; jika diunggah, desain menunggu persetujuan sebelum produksi.</p>
        <div class="doc-actions"><button type="button" class="secondary" data-toggle-panel="new-work-order">Batal</button><button>Buat work order</button></div>
    @else
        <div class="wide"><button>Buat work order</button></div>
    @endif
</form>
