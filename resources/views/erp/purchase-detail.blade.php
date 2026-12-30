@extends('erp.layout')
@section('title', $order->number.' | CONTOH PRODUKSI')
@section('content')
@php
    $stageKeys = array_keys(\App\Domain\Erp\Purchasing::STAGES);
    $currentIndex = array_search($stage, $stageKeys, true);
    $open = in_array($order->status, ['ordered', 'shipped', 'partial_received'], true);
    $expected = $order->expected_on ? \Carbon\CarbonImmutable::parse($order->expected_on)->format('d/m/Y') : null;
    $late = \App\Domain\Erp\Purchasing::isLate($order);
    $booked = \App\Domain\Erp\Purchasing::isBooked($order);
    $unpaidBills = $bills->filter(fn ($bill) => \App\Http\Controllers\GeneralBillController::stage($bill) === 'baru');
@endphp
<header class="page-head">
    <div><a class="breadcrumb" href="{{ route('purchase-orders.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Biaya Operasional</span></a><h1>{{ $order->number }}</h1><p>{{ $vendor->name }}</p></div>
    <div class="page-actions">
        @if(in_array($order->status, ['ordered', 'partial_received'], true))
            <form method="post" class="no-print" action="{{ route('purchase-orders.ship', $order->id) }}">@csrf<button class="secondary">Tandai dikirim</button></form>
        @endif
        @if($open)
            <details class="filter-menu action-menu no-print">
                <summary class="button menu-trigger">Selesai, barang diterima<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                <div class="panel">
                    <form method="post" action="{{ route('purchase-orders.complete', $order->id) }}" data-confirm="Tandai {{ $order->number }} selesai? Semua barang masuk ke stok dan tagihan vendor dibuat.">@csrf
                        <label>Tanggal barang diterima <input type="date" name="received_on" required value="{{ \App\Domain\Erp\Documents::today() }}" max="{{ \App\Domain\Erp\Documents::today() }}"></label>
                        <button>Selesaikan</button>
                    </form>
                </div>
            </details>
        @endif
        @if($order->status === 'draft')
            <form method="post" class="no-print" action="{{ route('purchase-orders.order', $order->id) }}">@csrf<button>Pesan ke vendor</button></form>
        @endif
        @php($canDeletePurchase = ! $booked && ($bills->where('status', 'posted')->isEmpty() || auth()->user()->can('finance.post')))
        @php($canCancelPurchase = $order->status !== 'cancelled' && ! $order->is_history && ($bills->where('status', 'posted')->isEmpty() || auth()->user()->can('finance.post')))
        @if($canCancelPurchase)
            <details class="filter-menu action-menu cancel-menu no-print">
                <summary class="button secondary menu-trigger">Batalkan<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                <div class="panel">
                    <form method="post" class="menu-cancel" action="{{ route('purchase-orders.cancel', $order->id) }}" data-confirm="Batalkan biaya {{ $order->number }}?{{ $booked ? ' Barangnya dikeluarkan lagi dari stok dan tagihannya dibalik di pembukuan. Dokumen tetap tersimpan dengan status Batal.' : '' }}">@csrf
                        <label>Alasan pembatalan <textarea name="reason" rows="2" required maxlength="2000"></textarea></label>
                        <button class="danger">Batalkan biaya</button>
                    </form>
                    @if($canDeletePurchase)<form method="post" class="no-print menu-delete" action="{{ route('purchase-orders.destroy', $order->id) }}" data-confirm="Hapus {{ $order->number }} secara permanen?{{ $order->is_history ? ' Data ini tidak akan muncul lagi walau file diimpor ulang.' : ($receipts->isNotEmpty() || $bills->isNotEmpty() ? ' Barangnya dikeluarkan lagi dari stok dan tagihannya ikut dihapus.' : '') }}">@csrf @method('DELETE')<button class="link-button danger-text">Hapus permanen</button></form>@endif
                </div>
            </details>
        @elseif($canDeletePurchase)
            <form method="post" class="no-print" action="{{ route('purchase-orders.destroy', $order->id) }}" data-confirm="Hapus {{ $order->number }} secara permanen?{{ $order->is_history ? ' Data ini tidak akan muncul lagi walau file diimpor ulang.' : ($receipts->isNotEmpty() || $bills->isNotEmpty() ? ' Barangnya dikeluarkan lagi dari stok dan tagihannya ikut dihapus.' : '') }}">@csrf @method('DELETE')<button class="danger">@include('erp.icon', ['name' => 'trash'])Hapus</button></form>
        @endif
    </div>
</header>
@if($order->status === 'cancelled')
    <section class="panel next-step is-muted" aria-label="Status biaya operasional">@include('erp.icon', ['name' => 'info'])<div><strong>Biaya operasional dibatalkan.</strong></div></section>
@else
    <section class="panel order-progress" aria-labelledby="spending-progress-title">
        <h2 id="spending-progress-title" class="sr-only">Tahap biaya operasional</h2>
        <ol class="progress-steps">
            @foreach(\App\Domain\Erp\Purchasing::STAGES as $key => $label)
                @php($done = $currentIndex !== false && ($loop->index < $currentIndex || $stage === 'selesai'))
                <li class="{{ $done ? 'is-done' : ($key === $stage ? 'is-current' : '') }}" @if($key === $stage) aria-current="step" @endif>
                    @include('erp.order-step', ['done' => $done, 'key' => $key, 'label' => $label, 'number' => $loop->iteration, 'current' => $key === $stage])
                </li>
            @endforeach
        </ol>
        <div class="next-step">
            @include('erp.icon', ['name' => 'info'])
            <div>{{ match ($stage) {
                'dipesan' => $order->status === 'draft' ? 'Draft lama. Periksa lalu klik “Pesan ke vendor”.' : 'Barang sudah dipesan. Klik “Selesai” saat barang datang.',
                'dikirim' => 'Barang dalam pengiriman'.($order->shipped_on ? ' sejak '.\Carbon\CarbonImmutable::parse($order->shipped_on)->format('d/m/Y') : '').'. Klik “Selesai, barang diterima” saat barang datang, lalu konfirmasi di Produk & stok supaya stok bertambah.',
                'selesai' => ($order->is_history ? 'Biaya ini sudah selesai. Mengubah isinya tidak mengubah stok.'
                    : (($waitingConfirmation ?? 0) > 0 ? 'Barang sudah datang dan menunggu konfirmasi di Produk & stok sebelum masuk stok.'
                        : ($unpaidBills->isNotEmpty() ? 'Barang sudah masuk stok. Tinggal bayar vendor di bagian Tagihan.' : 'Barang sudah masuk stok dan vendor sudah dibayar.'))),
                default => '',
            } }}@if($expected && $open) <strong @class(['late-note' => $late])>Perkiraan datang {{ $expected }}{{ $late ? ', sudah lewat.' : '.' }}</strong>@endif</div>
        </div>
    </section>
@endif
@if($editable)
<form method="post" class="no-print" action="{{ route('purchase-orders.update', $order->id) }}">
    @csrf @method('PUT')
    @include('erp.purchase-fields', ['legacy' => null, 'source' => null])
    <div class="form-actions"><button>Simpan perubahan</button></div>
</form>
@else
<section class="panel">
    <dl class="facts">
        <div><dt>Tanggal</dt><dd>{{ \Carbon\CarbonImmutable::parse($order->order_date)->format('d/m/Y') }}</dd></div>
        <div><dt>Vendor</dt><dd>{{ $vendor->name }}</dd></div>
        @if($expected)<div><dt>Perkiraan datang</dt><dd>{{ $expected }}</dd></div>@endif
        <div><dt>Total biaya</dt><dd class="tabular">Rp{{ number_format($order->total, 0, ',', '.') }}</dd></div>
    </dl>
    @if($order->status !== 'cancelled')
    <form method="post" class="form-grid form-actions no-print" action="{{ route('purchase-orders.update', $order->id) }}">
        @csrf @method('PUT')
        <label class="wide">Catatan (opsional) <textarea name="notes" rows="2">{{ old('notes', $order->notes) }}</textarea></label>
        <div class="wide"><button class="secondary">Simpan perubahan</button> <small class="muted">Tanggal, vendor, dan barang terkunci karena sudah masuk stok. Bila salah, batalkan lalu catat ulang.</small></div>
    </form>
    @else
    <dl class="facts"><div><dt>Pembeli</dt><dd>{{ $buyer ?? '—' }}</dd></div></dl>
    @if($order->notes)<p class="form-actions muted">{{ $order->notes }}</p>@endif
    @endif
</section>
<section class="panel flush">
    <div class="panel-heading"><h2>Barang</h2></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Barang yang dibeli"><table>
        <thead><tr><th scope="col">Produk</th><th scope="col" class="num">Jumlah</th><th scope="col" class="money">Harga</th><th scope="col" class="money">Subtotal</th>@unless($order->is_history)<th scope="col" class="num">Masuk stok</th>@endunless</tr></thead>
        <tbody>@foreach($items as $item)<tr>
            <td>{{ $item->name }}</td>
            <td class="num">{{ number_format($item->units, 0, ',', '.') }} {{ $item->unit }}@if($item->unit !== 'pcs') <span class="muted">({{ number_format($item->quantity, 0, ',', '.') }} pcs)</span>@endif</td>
            <td class="money">Rp{{ number_format($item->unit_price, 0, ',', '.') }}</td>
            <td class="money">Rp{{ number_format($item->total, 0, ',', '.') }}</td>
            @unless($order->is_history)<td class="num">{{ number_format($item->received, 0, ',', '.') }} pcs</td>@endunless
        </tr>@endforeach
        @if($items->isEmpty())<tr><td colspan="4" class="muted">Belum ada rincian barang.</td></tr>@endif</tbody>
    </table></div>
</section>
@endif
@if($bills->isNotEmpty())
<section class="panel purchase-bills" id="tagihan"><h2>Tagihan</h2>
    <ul class="record-list">@foreach($bills as $bill)
        @php($billStage = \App\Http\Controllers\GeneralBillController::stage($bill))
        @php($outstanding = $bill->total - $bill->paid_amount - ($bill->credited_amount ?? 0))
        <li><a href="{{ route('general-bills.show', $bill->id) }}">{{ $bill->number }}</a> <span class="tabular">Rp{{ number_format($bill->total, 0, ',', '.') }}</span> @include('erp.status', ['status' => $billStage === 'baru' ? 'belum_bayar' : ($billStage === 'selesai' ? 'lunas' : $billStage)])
            @if($billStage === 'baru' && $cashAccounts->isNotEmpty())
                <form method="post" class="form-grid purchase-pay no-print" action="{{ route('general-bills.pay', $bill->id) }}" data-confirm="Catat pembayaran Rp{{ number_format($outstanding, 0, ',', '.') }} ke {{ $vendor->name }}?">@csrf<input type="hidden" name="return_to" value="purchase">
                    <label>Dibayar dari <select name="account_id" required>@foreach($cashAccounts as $accountId => $accountName)<option value="{{ $accountId }}">{{ $accountName }}</option>@endforeach</select></label>
                    <label>Cara bayar <select name="method"><option value="transfer">Transfer</option><option value="cash">Tunai</option><option value="other">Lainnya</option></select></label>
                    <label>Tanggal bayar <input type="date" name="actual_paid_on" required value="{{ \App\Domain\Erp\Documents::today() }}" max="{{ \App\Domain\Erp\Documents::today() }}"></label>
                    <div class="purchase-pay-action"><button>Bayar Rp{{ number_format($outstanding, 0, ',', '.') }}</button></div>
                </form>
            @endif
        </li>
    @endforeach</ul>
</section>
@endif
@can('inventory.approve_count')
@if($receipts->isNotEmpty())
<details class="panel no-print"><summary>Retur barang ke vendor</summary>
    @foreach($receipts as $receipt)
        @php($returnable = $receiptItems->get($receipt->id, collect())->filter(fn ($line) => $line->good > $line->returned_good))
        @if($returnable->isNotEmpty())
            <form class="form-grid form-actions" method="post" action="{{ route('goods-receipts.return', $receipt->id) }}" data-confirm="Kembalikan barang ke vendor? Stok berkurang.">@csrf
                <input type="hidden" name="request_key" value="{{ $returnKeys[$receipt->id] }}">
                <label>Barang <select name="goods_receipt_item_id" required>@foreach($returnable as $line)<option value="{{ $line->id }}">{{ $line->name }} ({{ $line->good - $line->returned_good }} pcs)</option>@endforeach</select></label>
                <label>Jumlah (pcs) <input type="number" min="1" name="quantity" required></label>
                <label>Tanggal retur <input name="returned_on" type="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                <label>Alasan <input name="reason" required></label>
                <div class="wide"><button class="secondary">Catat retur</button></div>
            </form>
        @endif
    @endforeach
</details>
@endif
@endcan
@if($vendorCredits->isNotEmpty())
<section class="panel"><h2>Kredit vendor tersedia</h2>
    <ul class="record-list">@foreach($vendorCredits as $credit)
        <li>{{ $credit->number }} · Rp{{ number_format($credit->remaining, 0, ',', '.') }}
            @if($vendorOpenBills->isNotEmpty())
                <form class="inline-form form-actions" method="post" action="{{ route('purchase-returns.credit', $credit->id) }}">@csrf
                    <input type="hidden" name="request_key" value="{{ $credit->key }}">
                    <label>Tagihan <select name="supplier_bill_id" required>@foreach($vendorOpenBills as $id=>$number)<option value="{{ $id }}">{{ $number }}</option>@endforeach</select></label>
                    <label>Nominal (Rp) <input name="amount" type="number" min="1" max="{{ $credit->remaining }}" required></label>
                    <label>Tanggal alokasi <input type="date" name="allocated_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                    <label>Alasan <input name="reason" required></label><button>Potong tagihan</button>
                </form>
            @endif
        </li>
    @endforeach</ul>
</section>
@endif
@include('erp.history', ['history' => $history ?? collect()])
@endsection
