@php($hasDiscount = $items->contains(fn ($item) => $item->discount > 0))
@php($editLine = (int) old('edit_line'))
@php($columns = 4 + ($quote ? 0 : 1) + ($hasDiscount ? 1 : 0) + (($canEditItems ?? false) ? 1 : 0))
<section class="panel flush" id="order-items">
    <div class="panel-heading">
        <h2>Item</h2>
        @if(!$quote && ($appendForm['canAppendItems'] ?? false) && $appendForm['products']->isNotEmpty())
            <button type="button" class="secondary no-print" data-toggle-panel="order-add-items" aria-controls="order-add-items" aria-expanded="false">@include('erp.icon', ['name' => 'plus'])Tambah item</button>
        @endif
    </div>
    @if(!$quote)@include('erp.order-append-items', $appendForm + ['inline' => true])@endif
    <div class="table-scroll" role="region" aria-label="Item dokumen" tabindex="0"><table @class(['line-table' => $canEditItems ?? false])>
        <thead><tr><th scope="col">Produk</th><th scope="col" class="num">Jumlah</th>@unless($quote)<th scope="col" class="num">Terkirim</th>@endunless<th scope="col" class="money">Harga/satuan</th>@if($hasDiscount)<th scope="col" class="money">Diskon</th>@endif<th scope="col" class="money">Total</th>@if($canEditItems ?? false)<th scope="col" class="line-actions"><span class="sr-only">Aksi</span></th>@endif</tr></thead>
        <tbody>@foreach($items as $item)
            @php($shipped = $quote ? null : (($legacyFulfillment['items'][$item->id]['shipped'] ?? null) ?? 0) + $item->net_delivered)
            @php($editable = ($canEditItems ?? false) && ! ($item->included_lid ?? false))
            @php($locked = $editable && ($lockedLines ?? collect())->has($item->id))
            @php($editing = $editable && $editLine === $item->id)
            <tr data-line-view="{{ $item->id }}" @if($editing) hidden @endif>
                <td>@if($editable)<button type="button" class="line-name" data-line-toggle="{{ $item->id }}" title="Ubah item">{{ $item->name }}</button>@else<strong>{{ $item->name }}</strong>@endif
                    @if($item->description && $item->description !== $item->name)<br><span class="muted">{{ $item->description }}</span>@endif</td>
                <td class="num">{{ number_format($item->units, 0, ',', '.') }} {{ $item->unit }}@if($item->unit !== 'pcs')<br><span class="muted">{{ number_format($item->quantity, 0, ',', '.') }} pcs</span>@endif</td>
                @unless($quote)<td class="num">{{ number_format($shipped, 0, ',', '.') }} pcs</td>@endunless
                <td class="money">Rp{{ number_format($item->unit_price, 0, ',', '.') }}</td>
                @if($hasDiscount)<td class="money">Rp{{ number_format($item->discount, 0, ',', '.') }}</td>@endif
                <td class="money">Rp{{ number_format($item->total, 0, ',', '.') }}</td>
                @if($canEditItems ?? false)<td class="line-actions">@if($editable)
                    <button type="button" class="link-button" data-line-toggle="{{ $item->id }}">Ubah</button>
                    @unless($locked)<form method="post" action="{{ route('sales-orders.items.destroy', [$document->id, $item->id]) }}" data-confirm="Hapus {{ $item->name }} dari order?">@csrf @method('DELETE')<input type="hidden" name="version" value="{{ $document->version }}"><button class="icon-button" title="Hapus item"><span class="sr-only">Hapus {{ $item->name }}</span>@include('erp.icon', ['name' => 'trash'])</button></form>@endunless
                @endif</td>@endif
            </tr>
            @if($editable)
                @php($products = $lineCatalog['products'])
                @php($chosenProduct = (string) ($editing ? old('product_id') : $item->product_id))
                <tr class="line-edit" data-line-edit="{{ $item->id }}" @unless($editing) hidden @endunless>
                    <td colspan="{{ $columns }}">
                        <form class="line-form" method="post" action="{{ route('sales-orders.items.update', [$document->id, $item->id]) }}" data-line-form>@csrf @method('PUT')
                            <input type="hidden" name="version" value="{{ $document->version }}"><input type="hidden" name="edit_line" value="{{ $item->id }}">
                            <label class="line-product">Produk
                                @if($locked)<input type="hidden" name="product_id" value="{{ $item->product_id }}">@endif
                                <select @unless($locked) name="product_id" @endunless data-line-product @disabled($locked) required>
                                    @unless($products->contains('id', $item->product_id))<option value="{{ $item->product_id }}" data-price="{{ $item->unit_price }}">{{ $item->name }}</option>@endunless
                                    @foreach($products as $product)<option value="{{ $product->id }}" data-price="{{ $product->sale_price }}" @selected($chosenProduct === (string) $product->id)>{{ $product->name }}</option>@endforeach
                                </select>
                            </label>
                            <label>Jumlah <input type="number" name="units" min="1" max="1000000" required value="{{ $editing ? old('units') : $item->units }}"></label>
                            <label>Satuan <select name="unit" data-line-unit><option value="pcs">pcs</option>@foreach($lineCatalog['conversions'] as $conversion)<option value="{{ $conversion->unit }}" data-product="{{ $conversion->product_id }}" @selected($conversion->unit === ($editing ? old('unit') : $item->unit) && (string) $conversion->product_id === $chosenProduct)>{{ $conversion->unit }}</option>@endforeach</select></label>
                            <label>Harga/satuan (Rp) <input type="number" name="unit_price" min="0" required value="{{ $editing ? old('unit_price') : $item->unit_price }}" data-line-price></label>
                            <div class="line-buttons"><button type="button" class="secondary" data-line-toggle="{{ $item->id }}">Batal</button><button>Simpan</button></div>
                            @if($locked)<p class="muted small-text line-hint">Item ini sudah diproduksi atau dikirim: produk terkunci{{ $item->net_delivered + $item->in_transit > 0 ? ', jumlah minimal '.number_format($item->net_delivered + $item->in_transit, 0, ',', '.').' pcs' : '' }}.</p>@endif
                        </form>
                    </td>
                </tr>
            @endif
        @endforeach</tbody>
    </table></div>
</section>
