@extends('erp.layout')
@section('title', $delivery->number.' | CONTOH PRODUKSI')
@section('content')
    @include('erp.company-print')
<header class="page-head">
    <div>@if($orderContext ?? null)<a class="breadcrumb no-print" href="{{ route('sales-orders.show', $orderContext->id) }}#order-delivery">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Order {{ $orderContext->number }}</span></a>@else<a class="breadcrumb no-print" href="{{ route('deliveries.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Pengiriman</span></a>@endif<h1>{{ $delivery->number }}</h1><p>{{ $customer }}</p></div>
    <div class="page-actions">@include('erp.status', ['status'=>$delivery->status]) @if($canManage)<form method="post" class="no-print" action="{{ route('deliveries.pdf', $delivery->id) }}">@csrf<button class="secondary">Unduh PDF</button></form>@endif</div>
</header>
<section class="panel"><dl class="facts">
    @if($canManage)<div><dt>Alamat</dt><dd>{{ $delivery->address }}</dd></div>@endif
    <div><dt>Kurir</dt><dd>{{ $delivery->courier }}</dd></div>
    <div><dt>Tanggal berangkat</dt><dd>{{ $delivery->dispatch_on }}</dd></div>
    @if($canManage)<div><dt>Penerima</dt><dd>{{ $delivery->receiver ?? '—' }}</dd></div>@endif
    <div><dt>Tanggal diterima</dt><dd>{{ $delivery->delivered_on ?? '—' }}</dd></div>
    @if($canManage && $delivery->proof_path)<div class="no-print"><dt>Lampiran</dt><dd><a href="{{ route('deliveries.proof', $delivery->id) }}">Unduh bukti penerimaan</a></dd></div>@endif
</dl></section>
<section class="panel flush"><div class="table-scroll" tabindex="0" role="region" aria-label="Item surat jalan"><table>
    <thead><tr><th scope="col">Produk</th><th scope="col">Jumlah (pcs)</th>@if($stockPreview)<th scope="col" class="no-print">Stok untuk pengiriman</th>@endif<th scope="col">Retur (pcs)</th></tr></thead>
    <tbody>@foreach($items as $item)
        <tr><td>{{ $item->sku }} · {{ $item->name }} @if($item->description)<br>{{ $item->description }}@endif</td><td>{{ $item->quantity }}</td>
            @if($stockPreview)
                @php($stock = $stockPreview[$item->id])
                <td class="no-print">{{ $stock['warehouse'] ? 'Gudang utama' : 'Hasil QC order' }} · {{ number_format($stock['available'], 0, ',', '.') }} pcs
                    @if(! $stock['warehouse'] && $stock['available'] < $item->quantity && ($work = ($openWork ?? collect())->get($item->sales_order_item_id)))
                        <a class="button secondary small" href="{{ route('work-orders.show', $work) }}#hasil-qc">Isi hasil QC</a>
                    @endif
                    @if($stock['lid_warehouse'] !== null)
                        <div class="muted small-text">Jika diambil dari stok gudang: {{ number_format($stock['lid_warehouse'], 0, ',', '.') }} pcs</div>
                    @endif
                </td>
            @endif
            <td>{{ $item->returned }}</td>
        </tr>
    @endforeach</tbody>
</table></div></section>
@if($canManage && $delivery->status === 'draft')
    @if($legacyCheck)
        <section class="panel no-print">
            <h2>Riwayat pengiriman order lama {{ $legacyCheck['reference'] }}</h2>
            @if($legacyCheck['source'])<p class="muted">{{ $legacyCheck['source'] }}</p>@endif
            <ul class="record-list">
                @foreach($items as $item)
                    @php($history = $legacyCheck['items'][$item->sales_order_item_id])
                    <li>{{ $history['sku'] }}
                        @if($history['remaining'] === null)
                            <span class="muted">· Data terkirim belum cocok</span>
                        @else
                            · Terkirim sebelumnya {{ number_format($history['shipped'], 0, ',', '.') }} pcs
                            · Sisa kirim {{ number_format($history['remaining'], 0, ',', '.') }} pcs
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($legacyCheck['errors'])
                <p class="notice">Pemberangkatan ditahan. Cocokkan riwayat dan jumlah pada draft.</p>
            @endif
        </section>
    @endif
    @php($currentItems = $items->keyBy('sales_order_item_id'))
    <details class="panel no-print"><summary>Ubah draft surat jalan</summary>
        <form method="post" class="form-grid form-actions" action="{{ route('deliveries.update', $delivery->id) }}">@csrf @method('PUT')@if($orderContext ?? null)<input type="hidden" name="return_to" value="order">@endif
            <label>Tanggal berangkat <input type="date" name="dispatch_on" value="{{ $delivery->dispatch_on }}" required></label>
            <label>Kurir <input name="courier" value="{{ $delivery->courier }}" required></label>
            <label>Ongkos kirim (Rp) <input type="number" name="delivery_cost" min="0" value="{{ $delivery->delivery_cost }}" required></label>
            @foreach($orderItems as $index=>$orderItem)
                <input type="hidden" name="items[{{ $index }}][sales_order_item_id]" value="{{ $orderItem->id }}">
                <label class="wide">{{ $orderItem->sku }} dikirim (pcs) <input name="items[{{ $index }}][quantity]" type="number" min="0" value="{{ $currentItems->get($orderItem->id)?->quantity ?? 0 }}" required></label>
            @endforeach
            <div class="wide"><button>Simpan perubahan</button></div>
        </form>
    </details>
    @if(empty($legacyCheck['errors']))
    <form class="no-print" method="post" action="{{ route('deliveries.dispatch', $delivery->id) }}" data-confirm="Berangkatkan barang dan pindahkan stok ke transit?">
        @csrf
        @if($canSendLidFromWarehouse)
            <label class="check form-actions"><input type="checkbox" name="lid_from_warehouse" value="1" @checked(old('lid_from_warehouse'))> Kirim dari stok gudang untuk barang yang work order-nya belum dimulai</label>
        @endif
        <button>Berangkatkan barang</button>
    </form>
    @endif
    <form class="form-actions no-print" method="post" action="{{ route('deliveries.destroy', $delivery->id) }}" data-confirm="Hapus draft surat jalan {{ $delivery->number }}?">@csrf @method('DELETE')@if($orderContext ?? null)<input type="hidden" name="return_to" value="order"><input type="hidden" name="order_id" value="{{ $orderContext->id }}">@endif<button class="danger">Hapus draft</button></form>
@elseif($canManage && $delivery->status === 'dispatched')
    <section class="panel no-print">
        <h2>Konfirmasi penerimaan</h2>
        <form class="form-grid" method="post" enctype="multipart/form-data" action="{{ route('deliveries.receive', $delivery->id) }}" data-confirm="Konfirmasi barang sudah diterima customer?">@csrf
            <label>Tanggal diterima <input name="delivered_on" type="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <label>Nama penerima <input name="receiver" required></label>
            <label class="wide">Bukti penerimaan <input name="proof" type="file" accept="application/pdf,image/png,image/jpeg"></label>
            <div class="wide"><button>Konfirmasi diterima</button></div>
        </form>
    </section>
    <section class="panel no-print"><h2>Pengiriman gagal</h2>
        <form class="inline-form" method="post" action="{{ route('deliveries.fail', $delivery->id) }}" data-confirm="Konfirmasi barang transit kembali dalam kondisi baik?">@csrf
            <label>Tanggal kembali <input type="date" name="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <label>Alasan <input name="reason" required></label><button class="secondary">Barang kembali dari transit</button>
        </form>
    </section>
@elseif($canManage && $delivery->status === 'delivered')
    <section class="panel no-print"><h2>Retur customer</h2>
        @foreach($items->where(fn($item)=>$item->quantity > $item->returned) as $item)
            <form class="inline-form form-actions" method="post" action="{{ route('deliveries.return', $delivery->id) }}" data-confirm="Posting retur dan koreksi kuantitas order?">@csrf
                <input type="hidden" name="request_key" value="{{ $keys[$item->id] }}"><input type="hidden" name="delivery_item_id" value="{{ $item->id }}">
                <label>{{ $item->sku }} diretur (pcs) <input name="quantity" type="number" min="1" max="{{ $item->quantity - $item->returned }}" required></label>
                <label>Tanggal retur <input name="returned_on" type="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                <label>Kondisi <select name="usable"><option value="1">Lulus QC</option><option value="0">Karantina</option></select></label>
                <label>Alasan <input name="reason" required></label><button>Posting retur</button>
            </form>
        @endforeach
    </section>
@endif
@endsection
