@extends('erp.layout')
@section('title', $bill->number.' | CONTOH PRODUKSI')
@section('content')
<header class="page-head">
    <div><a class="breadcrumb" href="{{ route('general-bills.index') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Tagihan</span></a><h1>{{ $bill->number }}</h1><p>{{ $bill->vendor_name }}</p></div>
    <div class="page-actions">
        @include('erp.status', ['status' => $stage])
        @if($stage === 'baru')
            @can('finance.post')
                <details class="filter-menu action-menu no-print">
                    <summary class="button menu-trigger">Bayar &amp; selesai<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <div class="panel">
                        <form method="post" action="{{ route('general-bills.pay', $bill->id) }}" data-confirm="Catat pembayaran Rp{{ number_format($outstanding, 0, ',', '.') }} dan tandai tagihan selesai?">@csrf
                            <label>Dibayar dari <select name="account_id" required>@foreach($cashAccounts as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                            <label>Cara bayar <select name="method"><option value="transfer">Transfer</option><option value="cash">Tunai</option><option value="other">Lainnya</option></select></label>
                            <label>Tanggal bayar <input type="date" name="actual_paid_on" required value="{{ \App\Domain\Erp\Documents::today() }}" max="{{ \App\Domain\Erp\Documents::today() }}"></label>
                            <button>Bayar Rp{{ number_format($outstanding, 0, ',', '.') }}</button>
                        </form>
                    </div>
                </details>
            @endcan
        @endif
        @if($bill->status === 'draft' && $bill->purchase_order_id === null)
            @can('finance.post')<form method="post" class="no-print" action="{{ route('general-bills.post', $bill->id) }}">@csrf<button>Terbitkan</button></form>@endcan
        @endif
        @if($bill->purchase_order_id === null && $bill->status === 'posted' && $bill->paid_amount <= 0)
            @can('finance.post')
                <details class="filter-menu action-menu cancel-menu no-print">
                    <summary class="button secondary menu-trigger">Batalkan<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <div class="panel">
                        <form method="post" class="menu-cancel" action="{{ route('general-bills.cancel', $bill->id) }}" data-confirm="Batalkan tagihan {{ $bill->number }}? Pembukuannya dibalik dan dokumen tetap tersimpan dengan status Batal.">@csrf
                            <label>Alasan pembatalan <textarea name="reason" rows="2" required maxlength="2000"></textarea></label>
                            <button class="danger">Batalkan tagihan</button>
                        </form>
                        @if($bill->odoo_import_row_id !== null)<form method="post" class="no-print menu-delete" action="{{ route('general-bills.destroy', $bill->id) }}" data-confirm="Hapus data lama {{ $bill->number }}? Tagihan ini tidak akan muncul lagi walau file diimpor ulang.">@csrf @method('DELETE')<button class="link-button danger-text">Hapus data lama</button></form>@endif
                    </div>
                </details>
            @endcan
        @elseif($bill->purchase_order_id === null && ($bill->status === 'draft' || ($bill->odoo_import_row_id !== null && $bill->status !== 'cancelled')))
            <form method="post" class="no-print" action="{{ route('general-bills.destroy', $bill->id) }}" data-confirm="Hapus {{ $bill->status === 'draft' ? 'draft' : 'data lama' }} {{ $bill->number }}?">@csrf @method('DELETE')<button class="danger">@include('erp.icon', ['name' => 'trash'])Hapus</button></form>
        @endif
    </div>
</header>
@if($editable)
<form method="post" class="no-print" action="{{ route('general-bills.update', $bill->id) }}">
    @csrf @method('PUT')
    @include('erp.general-bill-fields', ['lines' => $formLines])
    <div class="form-actions"><button>Simpan perubahan</button></div>
</form>
@else
<section class="panel">
    <dl class="facts">
        <div><dt>Tanggal</dt><dd>{{ \Carbon\CarbonImmutable::parse($bill->issue_date)->format('d/m/Y') }}</dd></div>
        <div><dt>Pemasok</dt><dd>{{ $bill->vendor_name }}</dd></div>
        <div><dt>Total</dt><dd class="tabular">Rp{{ number_format($bill->total, 0, ',', '.') }}</dd></div>
        <div><dt>Sisa dibayar</dt><dd class="tabular">{{ $bill->status === 'cancelled' ? '—' : 'Rp'.number_format(max(0, $outstanding), 0, ',', '.') }}</dd></div>
        @if($bill->spending)<div><dt>Dari biaya operasional</dt><dd><a href="{{ route('purchase-orders.show', $bill->purchase_order_id) }}">{{ $bill->spending }}</a></dd></div>@endif
    </dl>
    @if($stage === 'baru')
        @cannot('finance.post')<p class="form-actions muted">Pembayaran tagihan dicatat oleh owner.</p>@endcannot
    @endif
</section>
<section class="panel flush"><div class="panel-heading"><h2>Rincian</h2></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Rincian tagihan"><table><thead><tr><th scope="col">Keterangan</th><th scope="col">Kategori</th><th scope="col" class="money">Nilai</th></tr></thead><tbody>
        @forelse($lines as $line)<tr><td>{{ $line->description }}</td><td>{{ $line->account }}</td><td class="money">Rp{{ number_format($line->amount, 0, ',', '.') }}</td></tr>@empty<tr><td colspan="3" class="muted">Belum ada rincian.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endif
@if($payments->isNotEmpty())<section class="panel"><h2>Pembayaran</h2><ul class="record-list">
    @foreach($payments as $payment)<li>{{ $payment->number }} · {{ \Carbon\CarbonImmutable::parse($payment->actual_paid_on)->format('d/m/Y') }} · {{ $payment->account }} · Rp{{ number_format($payment->amount, 0, ',', '.') }}</li>@endforeach
</ul></section>@endif
@include('erp.history', ['history' => $history ?? collect()])
@endsection
