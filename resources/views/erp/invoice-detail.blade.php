@extends('erp.layout')
@section('title', $invoice->number.' | CONTOH PRODUKSI')
@section('content')
    @include('erp.company-print', ['paymentDocument'=>true])
@php($outstanding = $invoice->total - $invoice->credited_amount - $invoice->paid_amount)
@php($paymentStatus = $outstanding === 0 ? ($invoice->paid_on ? 'paid' : ($invoice->paid_amount > 0 ? 'in_payment' : 'settled')) : ($invoice->paid_amount === 0 ? 'unpaid' : 'partial'))
@php($date = fn (?string $value): string => $value ? \Carbon\CarbonImmutable::parse($value)->format('d/m/Y') : '—')
<header class="page-head"><div>@include('erp.back-link', ['fallback' => route('invoices.index'), 'label' => 'Invoice'])<h1>{{ $invoice->number }}</h1><p>{{ $invoice->customer }}</p></div>
    <div class="page-actions">@include('erp.status', ['status'=>$invoice->status === 'cancelled' ? 'ditolak' : $invoice->status])
        @if($invoice->status === 'posted' && $outstanding > 0 && auth()->user()->can('finance.post'))<a class="button no-print" href="{{ $invoice->sales_order_id ? route('sales-orders.show', [$invoice->sales_order_id, 'bayar' => $invoice->id]).'#order-payment' : route('payments.index', ['invoice' => $invoice->id]).'#catat-pembayaran' }}">@include('erp.icon', ['name' => 'wallet'])Catat pembayaran</a>@endif
        <form method="post" class="no-print" action="{{ route('invoices.pdf', $invoice->id) }}">@csrf<button class="secondary">Unduh PDF</button></form></div>
</header>
<section class="panel">
    <dl class="facts">
        @if($invoice->sales_order_id)<div><dt>Order</dt><dd><a href="{{ route('sales-orders.show', $invoice->sales_order_id) }}">{{ $invoice->order_number }}</a></dd></div>
        @else<div><dt>Asal</dt><dd>Invoice dari sistem lama</dd></div>@endif
        <div><dt>Tanggal terbit</dt><dd>{{ $date($invoice->issue_date) }}</dd></div>
        <div><dt>Jatuh tempo</dt><dd>{{ $date($invoice->due_date) }}</dd></div>
        <div><dt>Alamat</dt><dd>{{ $invoice->address }}</dd></div>
        <div><dt>Termin</dt><dd>{{ $invoice->terms ?? '—' }}</dd></div>
        @if($invoice->status === 'posted')
            <div><dt>Status pembayaran</dt><dd>@include('erp.status', ['status'=>$paymentStatus]) @if($outstanding > 0 && $invoice->due_date < \App\Domain\Erp\Documents::today())<span class="status bad">Lewat jatuh tempo</span>@endif</dd></div>
            <div><dt>Saldo piutang</dt><dd>Rp{{ number_format($outstanding, 0, ',', '.') }}</dd></div>
            @if($invoice->paid_on)<div><dt>Tanggal lunas</dt><dd>{{ $date($invoice->paid_on) }}</dd></div>@endif
        @endif
    </dl>
</section>
@if($invoice->status === 'draft')
    @php($editLines = array_values(old('items', $items->map(fn ($item): array => ['description' => $item->description, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price, 'discount' => $item->discount])->all())))
    <details class="panel no-print" @if($errors->any()) open @endif>
        <summary>Ubah draft invoice</summary>
        <form method="post" action="{{ route('invoices.update', $invoice->id) }}" class="form-actions">
            @csrf @method('PUT') @include('erp.order-return')
            <div class="form-grid">
                <label>Tanggal invoice <input name="issue_date" type="date" value="{{ old('issue_date', $invoice->issue_date) }}" required></label>
                <label>Jatuh tempo <input name="due_date" type="date" value="{{ old('due_date', $invoice->due_date) }}" required></label>
                <label>Termin <input name="terms" value="{{ old('terms', $invoice->terms) }}" maxlength="255"></label>
                <label>Total (Rp) <input name="total" type="number" min="1" value="{{ old('total', $invoice->total) }}" required></label>
                <label class="wide">Deskripsi invoice <input name="description" value="{{ old('description', $invoice->description) }}" required maxlength="255"></label>
            </div>
            <div data-items data-next-index="{{ count($editLines) }}" class="form-actions">
                <h3>Rincian item</h3>
                <div data-lines>@foreach($editLines as $index => $line) @include('erp.invoice-item-inputs') @endforeach</div>
                <template>@include('erp.invoice-item-inputs', ['index' => '__index__', 'line' => []])</template>
                <button type="button" class="secondary" data-add>Tambah item</button>
            </div>
            <div class="form-actions"><button>Simpan perubahan</button></div>
        </form>
    </details>
    <section class="panel next-step no-print">
        @include('erp.icon', ['name' => 'arrow-right'])
        <div><strong>Invoice masih draft</strong><p>Periksa item dan nominal. Posting invoice untuk mencatat tagihan ke customer; setelah diposting, invoice tidak bisa diubah.</p>
            @unless($periodOpen)
                <p class="period-warning" role="status">@include('erp.icon', ['name' => 'alert'])<span>Tanggal {{ $date($invoice->issue_date) }} ada di bulan yang sudah ditutup (dikunci), jadi invoice belum bisa diposting. Ganti tanggal terbit, atau minta owner membuka kunci bulan itu.</span></p>
            @endunless
        </div>
        <div class="actions">
            @can('invoice.post')<form method="post" action="{{ route('invoices.post', $invoice->id) }}" data-confirm="Posting invoice ini? Tagihan tercatat sebagai piutang customer.">@csrf @include('erp.order-return')<button @disabled(! $periodOpen)>Posting invoice</button></form>@endcan
            <form method="post" action="{{ route('invoices.destroy', $invoice->id) }}" data-confirm="Hapus draft invoice {{ $invoice->number }} secara permanen?">@csrf @method('DELETE') @include('erp.order-return')<button class="danger">Hapus draft</button></form>
        </div>
    </section>
@endif
@if(in_array($invoice->status, ['draft', 'posted'], true) && $invoice->sales_order_id && auth()->user()->can($invoice->status === 'draft' ? 'invoice.draft' : 'finance.reverse')
    && \App\Domain\Erp\Billing::rejectBlocker($invoice) === null)
    <details class="panel no-print" id="tolak-invoice" @if($errors->has('reject') || $errors->has('reason')) open @endif>
        <summary>Tolak invoice</summary>
        <form class="form-grid" method="post" action="{{ route('invoices.reject', $invoice->id) }}" data-confirm="Tolak invoice {{ $invoice->number }}? Invoice tetap tersimpan dengan status Ditolak dan tagihannya dihapus.">@csrf @include('erp.order-return')
            <p class="wide muted small-text">Pakai bila invoice salah atau customer menolak tagihan. Invoice tetap ada di daftar dengan status Ditolak. Order-nya tetap berjalan dan bisa dibuatkan invoice baru.</p>
            <label class="wide">Alasan <input name="reason" required maxlength="2000" placeholder="Contoh: nominal salah"></label>
            <div class="wide"><button class="danger">Tolak invoice</button></div>
        </form>
    </details>
@endif
<section class="panel no-print">
    <h2>Arsip invoice pelanggan</h2>
    @if($invoice->attachment_path)<p><a href="{{ route('invoices.attachment.show', $invoice->id) }}">Unduh lampiran saat ini</a></p>@endif
    <form method="post" enctype="multipart/form-data" action="{{ route('invoices.attachment.store', $invoice->id) }}" class="inline-form form-actions">
        @csrf @include('erp.order-return')
        <label>Foto atau PDF invoice <input type="file" name="attachment" accept=".jpg,.jpeg,.png,.pdf" required></label>
        <button type="submit">{{ $invoice->attachment_path ? 'Ganti lampiran' : 'Simpan lampiran' }}</button>
    </form>
    <p class="muted form-hint">Opsional. Simpan foto atau scan invoice yang sudah dikirim/ditandatangani pelanggan sebagai arsip. JPG, PNG, atau PDF; maksimal 8 MB.</p>
</section>
<section class="panel flush"><div class="table-scroll"><table>
    <thead><tr><th scope="col">Deskripsi</th><th scope="col">Jumlah</th><th scope="col" class="money">Harga/unit</th><th scope="col" class="money">Diskon</th><th scope="col" class="money">Total</th></tr></thead>
    <tbody>@foreach($items as $line)<tr><td>{{ $line->description }}</td><td>{{ $line->quantity }}</td><td class="money">Rp{{ number_format($line->unit_price, 0, ',', '.') }}</td><td class="money">Rp{{ number_format($line->discount, 0, ',', '.') }}</td><td class="money">Rp{{ number_format($line->total, 0, ',', '.') }}</td></tr>@endforeach
    <tr><td colspan="4"><strong>Total invoice</strong></td><td class="money">Rp{{ number_format($invoice->total, 0, ',', '.') }}</td></tr></tbody>
</table></div></section>
@if($creditNotes->isNotEmpty() || ($invoice->status === 'posted' && $invoice->sales_order_id && $outstanding > 0 && auth()->user()->can('finance.reverse')))
    <section class="panel no-print">
        <h2>Koreksi tagihan (credit note)</h2>
        @if($creditNotes->isNotEmpty())<ul class="record-list">@foreach($creditNotes as $note)<li>{{ $note->number }} · Rp{{ number_format($note->amount, 0, ',', '.') }} · {{ $note->reason }}</li>@endforeach</ul>@endif
        @can('finance.reverse') @if($invoice->status === 'posted' && $outstanding > 0)
            <details @if($errors->hasAny(['credit_on', 'amount', 'reason'])) open @endif @class(['form-actions' => $creditNotes->isNotEmpty()])>
                <summary>Kurangi sisa tagihan</summary>
                <p class="muted form-actions">Pakai bila tagihan perlu dikurangi tanpa pembayaran, misalnya diskon susulan atau barang retur. Sisa tagihan saat ini Rp{{ number_format($outstanding, 0, ',', '.') }}.</p>
                <form class="form-grid form-actions" method="post" action="{{ route('invoices.credit', $invoice->id) }}" data-confirm="Kurangi tagihan dengan credit note? Tindakan ini langsung tercatat di pembukuan.">@csrf @include('erp.order-return')
                    <input type="hidden" name="request_key" value="{{ old('request_key', $creditKey) }}">
                    <label>Tanggal koreksi <input name="credit_on" type="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                    <label>Nominal pengurangan (Rp) <input name="amount" type="number" min="1" max="{{ $outstanding }}" required></label>
                    <label class="wide">Alasan <input name="reason" placeholder="Contoh: diskon susulan 5% disetujui owner" required></label><div class="wide"><button>Simpan credit note</button></div>
                </form>
            </details>
        @endif @endcan
    </section>
@endif
@if($history->isNotEmpty())
    <section class="panel no-print form-actions"><h2>Riwayat pembayaran</h2><ul class="record-list">
        @foreach($history as $row)<li>{{ $date($row->effective_on) }} · @include('erp.status', ['status'=>$row->status]) @if($row->was_late) <span class="muted">Lewat jatuh tempo</span> @endif</li>@endforeach
    </ul></section>
@endif
@endsection
