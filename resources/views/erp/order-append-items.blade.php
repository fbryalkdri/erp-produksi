@if($canAppendItems && $products->isNotEmpty())
    @php($appendFailed = ($returnToEdit ?? false) ? old('return_to') === 'edit' : (session()->hasOldInput() && ! old('edit_items') && ! old('edit_details')))
    @php($previousInput = $appendFailed ? old('items', []) : [])
    @php($newItems = array_values(is_array($previousInput) ? array_filter($previousInput, 'is_array') : []) ?: [[]])
    @if($inline ?? false)
        <div class="add-items no-print" id="order-add-items" @unless($appendFailed && $errors->any()) hidden @endunless>
            <form method="post" action="{{ route('sales-orders.items.store', $document->id) }}" data-items data-next-index="{{ count($newItems) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $document->version }}">
                <div data-lines>@foreach($newItems as $index => $line) @include('erp.item-inputs', ['simple' => true]) @endforeach</div>
                <template>@include('erp.item-inputs', ['index' => '__index__', 'line' => [], 'simple' => true])</template>
                <div class="add-items-actions">
                    <button type="button" class="secondary" data-add>+ Baris lain</button>
                    <span class="muted small-text">Harga terisi dari data produk dan bisa diubah untuk order ini.</span>
                    <button type="button" class="secondary" data-toggle-panel="order-add-items">Batal</button>
                    <button>Tambahkan ke order</button>
                </div>
            </form>
        </div>
    @else
    <details class="panel no-print" @if($appendFailed && $errors->any()) open @endif>
        <summary>+ Tambah item</summary>
        <form class="form-actions" method="post" action="{{ route('sales-orders.items.store', $document->id) }}" data-items data-next-index="{{ count($newItems) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $document->version }}">
            @if($returnToEdit ?? false)<input type="hidden" name="return_to" value="edit">@endif
        <div data-lines>@foreach($newItems as $index => $line) @include('erp.item-inputs') @endforeach</div>
            <template>@include('erp.item-inputs', ['index' => '__index__', 'line' => []])</template>
            <button type="button" class="secondary" data-add>Tambah baris</button>
            @if($document->status !== 'draft')
                <label class="form-actions">Alasan penambahan <input name="reason" value="{{ $appendFailed ? old('reason') : '' }}" maxlength="2000"></label>
            @endif
            <div class="form-actions"><button>Simpan item</button></div>
        </form>
    </details>
    @endif
@elseif($canReplaceTemporaryTotal)
    <p class="notice no-print">Order lama ini masih memakai baris total sementara. <a href="{{ route('sales-orders.edit', $document->id) }}">Lengkapi rincian produk</a>.</p>
@elseif($hasTemporaryTotal)
    <p class="notice no-print">Cocokkan rincian order lama dan dokumen terkait untuk order yang masih memakai baris total sementara.</p>
@elseif($canAppendItems)
    <p class="notice no-print">Tambahkan produk aktif di katalog sebelum mengisi item order.</p>
@endif
