@extends('erp.layout')
@section('title', 'Pembayaran | CONTOH PRODUKSI')
@section('content')
@php($direction = old('vendor_id') ? 'out' : 'in')
<header class="page-head"><div><h1>Pembayaran</h1><p class="muted">Catat pembayaran customer atau vendor, lalu cocokkan transfer dengan mutasi bank sesuai mode di Akun dan periode.</p></div></header>
<section class="panel" id="catat-pembayaran">
    <details @if($errors->any() || $prefill) open @endif>
        <summary>Catat pembayaran baru</summary>
        @if($prefill)<p class="muted form-actions">Untuk invoice <strong>{{ $prefill->number }}</strong>, sisa tagihan Rp{{ number_format($prefill->outstanding, 0, ',', '.') }}. Periksa tanggal dan rekening, lalu simpan.</p>@endif
        <form class="form-grid form-actions payment-form" method="post" enctype="multipart/form-data" action="{{ route('payments.store') }}" data-payment-form>@csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', $key) }}">
            <fieldset class="wide choice-row">
                <legend>Jenis pembayaran</legend>
                <label class="choice"><input type="radio" name="direction" value="in" @checked($direction === 'in')> Uang masuk dari customer</label>
                <label class="choice"><input type="radio" name="direction" value="out" @checked($direction === 'out')> Uang keluar ke vendor</label>
            </fieldset>
            <label class="for-in"><span class="label-text">Customer<span class="req" aria-hidden="true">*</span></span> <select name="customer_id" data-direction="in" data-direction-party><option value="">Pilih customer</option>@foreach($customers as $id=>$name)<option value="{{ $id }}" @selected((string)$id === (string)old('customer_id', $prefill?->customer_id))>{{ $name }}</option>@endforeach</select></label>
            <label class="for-out"><span class="label-text">Vendor<span class="req" aria-hidden="true">*</span></span> <select name="vendor_id" data-direction="out" data-direction-party><option value="">Pilih vendor</option>@foreach($vendors as $id=>$name)<option value="{{ $id }}" @selected((string)$id === (string)old('vendor_id'))>{{ $name }}</option>@endforeach</select></label>
            <label>Tanggal uang diterima atau dibayar <input type="date" name="actual_paid_on" value="{{ old('actual_paid_on', \App\Domain\Erp\Documents::today()) }}" required></label>
            <label>Nominal (Rp) <input type="number" name="amount" min="1" value="{{ old('amount', $prefill?->outstanding) }}" required></label>
            <label>Masuk ke / keluar dari rekening <select name="account_id" required><option value="">Pilih rekening</option>@foreach($accounts as $id=>$name)<option value="{{ $id }}" @selected((string)$id === (string)old('account_id'))>{{ $name }}</option>@endforeach</select></label>
            <label>Metode <select name="method"><option value="transfer" @selected(old('method') === 'transfer')>Transfer</option><option value="cash" @selected(old('method') === 'cash')>Tunai</option><option value="other" @selected(old('method') === 'other')>Lainnya</option></select></label>
            <label class="wide">Foto bukti transfer atau pembayaran (opsional) <input type="file" name="proof" accept="application/pdf,image/png,image/jpeg"><small>JPG, PNG, atau PDF; maksimal 8 MB.</small></label>
            <fieldset class="item wide">
                <legend>Untuk tagihan mana? (opsional)</legend>
                <div class="grid-2">
                    <label class="for-in">Invoice customer <select name="allocations[0][invoice_id]" data-direction="in"><option value="">Pilih invoice</option>@foreach($invoices as $id=>$number)<option value="{{ $id }}" @selected((string)$id === (string)old('allocations.0.invoice_id', $prefill?->id))>{{ $number }}</option>@endforeach</select></label>
                    <label class="for-out">Tagihan vendor <select name="allocations[0][supplier_bill_id]" data-direction="out"><option value="">Pilih tagihan</option>@foreach($bills as $id=>$number)<option value="{{ $id }}" @selected((string)$id === (string)old('allocations.0.supplier_bill_id'))>{{ $number }}</option>@endforeach</select></label>
                    <label>Nominal untuk tagihan ini (Rp) <input type="number" min="1" name="allocations[0][amount]" value="{{ old('allocations.0.amount', $prefill?->outstanding) }}"></label>
                </div>
                <p class="muted form-actions">Bila tidak dipilih, atau nominalnya lebih besar dari tagihan, sisanya dicatat sebagai uang muka dan bisa dialokasikan nanti dari halaman detail pembayaran.</p>
            </fieldset>
            <div class="wide"><button>Simpan draft pembayaran</button><p class="muted form-hint">Setelah disimpan, buka pembayaran ini lalu klik <strong>Posting pembayaran</strong> agar tercatat di pembukuan.</p></div>
        </form>
    </details>
</section>
@include('erp.list-search', ['label' => 'Cari nomor pembayaran, customer, atau vendor'])
<section class="panel flush" data-live-search-results="{{ $payments->total() }}"><div class="table-scroll" tabindex="0" role="region" aria-label="Pembayaran"><table>
    <thead><tr><th scope="col">Nomor</th><th scope="col">Rekanan</th><th scope="col">Tanggal</th><th scope="col">Status</th><th scope="col" class="money">Nominal</th></tr></thead>
    <tbody>@forelse($payments as $payment)<tr><td><a href="{{ route('payments.show', $payment->id) }}">{{ $payment->number }}</a></td><td>{{ $payment->customer ?? $payment->vendor }}</td>
        <td class="nowrap">{{ \Carbon\CarbonImmutable::parse($payment->actual_paid_on)->format('d/m/Y') }}</td><td>@if($payment->settlement_mode === 'outstanding' && $payment->status === 'posted')<span class="status">{{ $payment->bank_reconciled_at ? 'Bank cocok' : 'Menunggu bank' }}</span>@else @include('erp.status', ['status'=>$payment->status]) @endif</td><td class="money">Rp{{ number_format($payment->amount, 0, ',', '.') }}</td></tr>
    @empty<tr><td colspan="5">Belum ada pembayaran. Catat pembayaran pertama lewat form di atas, atau dari tombol Catat pembayaran di invoice.</td></tr>@endforelse</tbody>
</table></div>{{ $payments->links() }}</section>
@endsection
