@extends('erp.layout')
@section('title', $payment->number.' | CONTOH PRODUKSI')
@section('content')
@php($available = $payment->amount - $allocations->sum('amount') - $refunds->sum('amount'))
<header class="page-head"><div>@include('erp.back-link', ['fallback' => route('payments.index'), 'label' => 'Pembayaran'])<h1>{{ $payment->number }}</h1></div><div class="page-actions">@if($payment->settlement_mode === 'outstanding' && $payment->status === 'posted')<span class="status">{{ $payment->bank_reconciled_at ? 'Bank cocok' : 'Menunggu bank' }}</span>@else @include('erp.status', ['status'=>$payment->status]) @endif</div></header>
@php($forCustomer = (bool) $payment->customer_id)
@php($used = $allocations->sum('amount'))
@php($canRefund = auth()->user()->can('finance.reverse') && $forCustomer && $available > 0 && $payment->status === 'posted')
@php($canReverse = auth()->user()->can('finance.reverse') && $payment->status === 'posted' && $refunds->isEmpty())
<section class="panel">
    <dl class="facts">
        <div><dt>Tanggal bayar</dt><dd>{{ \Carbon\CarbonImmutable::parse($payment->actual_paid_on)->format('d/m/Y') }}</dd></div>
        <div><dt>Uang diterima</dt><dd>Rp{{ number_format($payment->amount, 0, ',', '.') }}</dd></div>
        <div><dt>Sudah dipakai</dt><dd>Rp{{ number_format($used, 0, ',', '.') }}</dd></div>
        <div><dt>Belum dialokasikan</dt><dd @class(['warn-text' => $available > 0])>Rp{{ number_format($available, 0, ',', '.') }}</dd></div>
        @if($payment->settlement_mode === 'outstanding')<div><dt>Kecocokan bank</dt><dd>Rp{{ number_format($bankMatched, 0, ',', '.') }} dari Rp{{ number_format($payment->amount, 0, ',', '.') }}</dd></div>@endif
    </dl>
    <form method="post" enctype="multipart/form-data" action="{{ route('payments.proof.store', $payment->id) }}" class="proof-row no-print">@csrf @include('erp.order-return')
        <span class="muted">Bukti:</span>
        @if($payment->proof_path)<a href="{{ route('payments.proof', $payment->id) }}">Unduh bukti pembayaran</a>@else<span class="muted">belum ada</span>@endif
        <label class="sr-only" for="payment-proof">Foto atau PDF bukti</label>
        <input id="payment-proof" type="file" name="proof" accept=".jpg,.jpeg,.png,.pdf" required data-tooltip="JPG, PNG, atau PDF; maksimal 8 MB">
        <button type="submit" class="secondary small">{{ $payment->proof_path ? 'Ganti bukti' : 'Simpan bukti' }}</button>
    </form>
</section>
@if($payment->status === 'draft')
    <details class="panel no-print"><summary>Ubah draft pembayaran</summary>
        <form method="post" class="form-grid form-actions" action="{{ route('payments.update', $payment->id) }}">@csrf @method('PUT') @include('erp.order-return')
            <label>Tanggal aktual <input type="date" name="actual_paid_on" value="{{ $payment->actual_paid_on }}" required></label>
            <label>Nominal (Rp) <input type="number" min="1" name="amount" value="{{ $payment->amount }}" required></label>
            <label>Rekening <select name="account_id" required>@foreach($editAccounts as $id=>$name)<option value="{{ $id }}" @selected($payment->account_id === $id)>{{ $name }}</option>@endforeach</select></label>
            <label>Metode <select name="method"><option value="transfer" @selected($payment->method === 'transfer')>Transfer</option><option value="cash" @selected($payment->method === 'cash')>Tunai</option><option value="other" @selected($payment->method === 'other')>Lainnya</option></select></label>
            <div class="wide"><button>Simpan perubahan</button></div>
        </form>
    </details>
    <form class="panel" method="post" action="{{ route('payments.action', [$payment->id, 'verify']) }}" data-confirm="Verifikasi pembayaran ini?">@csrf @include('erp.order-return')
        <h2>Verifikasi pembayaran</h2><button>Verifikasi pembayaran</button>
    </form>
@elseif($payment->status === 'verified')
    <form class="panel" method="post" action="{{ route('payments.action', [$payment->id, 'post']) }}" data-confirm="Posting pembayaran ini?">@csrf @include('erp.order-return') <button>Posting pembayaran</button>
        @if($payment->settlement_mode === 'outstanding')<p class="muted form-hint">Jurnal memakai akun perantara. Setelah posting, cocokkan pembayaran ini dengan mutasi bank di halaman Pembukuan &gt; Kas &amp; bank.</p>@endif
    </form>
@endif
<section class="panel">
    <h2>Dipakai untuk {{ $forCustomer ? 'invoice' : 'tagihan' }}</h2>
    <ul class="record-list">@forelse($allocations as $allocation)
        <li><strong>{{ $allocation->invoice_number ?? $allocation->bill_number }}</strong> · Rp{{ number_format($allocation->amount, 0, ',', '.') }}</li>
    @empty<li class="muted">Belum dipakai untuk {{ $forCustomer ? 'invoice' : 'tagihan' }} mana pun.</li>@endforelse</ul>
    @if($payment->status === 'posted' && $available > 0)
        @if(collect($targets)->isEmpty())
            <p class="muted">Sisa Rp{{ number_format($available, 0, ',', '.') }} tersimpan sebagai saldo customer dan bisa dipakai untuk invoice berikutnya.</p>
        @else
            <form class="inline-form form-actions" method="post" action="{{ route('payments.allocate', $payment->id) }}">@csrf @include('erp.order-return')
                <input type="hidden" name="request_key" value="{{ old('request_key', $key) }}">
                <label>{{ $forCustomer ? 'Invoice' : 'Tagihan' }} <select name="{{ $forCustomer ? 'invoice_id' : 'supplier_bill_id' }}" required>@if(count($targets) > 1)<option value="">Pilih dokumen</option>@endif @foreach($targets as $id=>$number)<option value="{{ $id }}">{{ $number }}</option>@endforeach</select></label>
                <label>Nominal (Rp) <input name="amount" type="number" min="1" max="{{ $available }}" value="{{ $available }}" required></label>
                <input type="hidden" name="effective_on" value="{{ \App\Domain\Erp\Documents::today() }}">
                <button>Pakai sisa saldo</button>
            </form>
        @endif
    @endif
</section>
@if($refunds->isNotEmpty())
    <section class="panel"><h2>Refund uang muka</h2>
        <ul class="record-list">@foreach($refunds as $refund)<li><strong>{{ $refund->number }}</strong> · Rp{{ number_format($refund->amount, 0, ',', '.') }} · {{ $refund->reason }}</li>@endforeach</ul>
    </section>
@endif
@if($canRefund || $canReverse)
    <section class="panel no-print other-actions">
        <h2>Tindakan lain</h2>
        @if($canRefund)
            <details class="more-fields"><summary>Refund uang muka: kembalikan sisa uang ke customer</summary>
                <form method="post" class="form-grid form-actions" action="{{ route('payments.refund', $payment->id) }}" data-confirm="Kas sudah dibayarkan kembali kepada customer?">@csrf @include('erp.order-return')
                    <input type="hidden" name="request_key" value="{{ old('request_key', $refundKey) }}">
                    <label>Rekening refund <select name="account_id" required>@foreach($refundAccounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                    <label>Tanggal refund <input name="refund_on" type="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                    <label>Nominal (Rp) <input name="amount" type="number" min="1" max="{{ $available }}" value="{{ $available }}" required></label>
                    <label>Alasan <input name="reason" required></label>
                    <div class="wide"><button>Posting refund</button></div>
                </form>
            </details>
        @endif
        @if($canReverse)
            <details class="more-fields"><summary>Batalkan pembayaran (reversal): bila uang ternyata tidak masuk atau salah catat</summary>
                <form method="post" class="inline-form form-actions" action="{{ route('payments.action', [$payment->id, 'reverse']) }}" data-confirm="Buat reversal untuk pembayaran ini?">@csrf @include('erp.order-return')
                    <label>Tanggal reversal <input type="date" name="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                    <label>Alasan <input name="reason" required></label>
                    <button class="negative">Posting reversal</button>
                </form>
            </details>
        @endif
    </section>
@endif
@can('finance.reverse')
    @if(in_array($payment->status, ['draft', 'verified'], true) && $allocations->isEmpty() && $refunds->isEmpty())
        <form class="panel no-print" method="post" action="{{ route('payments.destroy', $payment->id) }}" data-confirm="Hapus pembayaran {{ $payment->number }} beserta file buktinya? Tindakan ini tidak dapat dibatalkan.">
            @csrf @method('DELETE') @include('erp.order-return')
            <h2>Hapus pembayaran belum diposting</h2>
            <p class="muted">Hanya pembayaran tanpa alokasi yang bisa dihapus. Nomor yang sudah digunakan tidak akan dipakai ulang.</p>
            <button type="submit" class="negative">Hapus pembayaran</button>
        </form>
    @endif
@endcan
@include('erp.history', ['history' => $history ?? collect()])
@endsection
