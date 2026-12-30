@php($shippable = !$legacyFulfillment || collect($legacyFulfillment['items'])->contains(fn ($item) => ($item['remaining'] ?? 0) > 0))
@php($canDraftDelivery = auth()->user()->can('delivery.manage') && $document->status !== 'selesai' && $shippable && $items->isNotEmpty())
@php($deliveryFailed = $errors->hasAny(['items', 'courier', 'dispatch_on', 'delivery_cost']))
@if($inline ?? false)
    <div class="panel-heading">
        <h2 id="order-delivery-title">Surat jalan</h2>
        <div class="dialog-actions">@if($canDraftDelivery)<button type="button" class="secondary" data-toggle-panel="new-delivery" aria-controls="new-delivery" aria-expanded="false">@include('erp.icon', ['name' => 'plus'])Buat surat jalan</button>@endif
        @if($closeButton ?? false)<button type="button" class="icon-button neutral" data-close-dialog title="Tutup"><span class="sr-only">Tutup</span>@include('erp.icon', ['name' => 'x'])</button>@endif</div>
    </div>
@endif
@can('delivery.manage')
@if($canDraftDelivery)
    @if($inline ?? false)<div class="add-items" id="new-delivery" @unless($deliveryFailed) hidden @endunless>@else
    <details class="form-actions" @if(($openDraftForm ?? false) || $deliveryFailed) open @endif><summary>Buat surat jalan</summary>@endif
        <form @class(['doc-form' => $inline ?? false, 'form-grid form-actions' => ! ($inline ?? false)]) method="post" action="{{ route('deliveries.store', $document->id) }}">@csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', $deliveryKey) }}">
            @if($inline ?? false)<input type="hidden" name="return_to" value="order">@endif
            <label>Kurir <input name="courier" required value="{{ old('courier') }}" placeholder="Nama kurir / ekspedisi"></label>
            <label>Tanggal berangkat <input type="date" name="dispatch_on" value="{{ old('dispatch_on', \App\Domain\Erp\Documents::today()) }}" required></label>
            <label>Biaya pengantaran (Rp) <input type="number" min="0" name="delivery_cost" value="{{ old('delivery_cost', 0) }}" required></label>
            @if($inline ?? false)<p class="doc-wide doc-subhead">Jumlah dikirim</p>@endif
            @if($items->contains(fn ($item) => ($item->lid_product_id ?? null) !== null))
                <p @class(['muted', 'wide' => ! ($inline ?? false), 'doc-wide small-text' => $inline ?? false])>Jumlah tutup yang kurang untuk paket CUP ditambahkan saat draft disimpan.</p>
            @endif
            @foreach($items as $index=>$item)
                @php($availableToShip = $legacyFulfillment['items'][$item->id]['remaining'] ?? 0)
                @if(!$legacyFulfillment || $availableToShip > 0)
                    <input type="hidden" name="items[{{ $index }}][sales_order_item_id]" value="{{ $item->id }}">
                    <label>{{ $item->name }} (pcs) <input type="number" name="items[{{ $index }}][quantity]" min="0" @if($legacyFulfillment) max="{{ $availableToShip }}" @endif value="{{ old('items.'.$index.'.quantity', $legacyFulfillment ? $availableToShip : max(0, $item->quantity - $item->net_delivered - $item->in_transit)) }}" required></label>
                @endif
            @endforeach
            @if($inline ?? false)
                <div class="doc-actions"><button type="button" class="secondary" data-toggle-panel="new-delivery">Batal</button><button>Simpan draft surat jalan</button></div>
            @else
                <div class="wide"><button>Simpan draft surat jalan</button></div>
            @endif
        </form>
    @if($inline ?? false)</div>@else</details>@endif
@elseif($legacyFulfillment && !$shippable && $document->status !== 'selesai')
    <p @class(['muted form-hint', 'doc-note' => $inline ?? false])>Periksa sisa kirim dari riwayat order lama sebelum membuat surat jalan.</p>
@elseif(($openDraftForm ?? false) && $items->isEmpty())
    <p class="muted form-hint">Tidak ada item dengan sisa jumlah untuk dikirim.</p>
@endif
@endcan
