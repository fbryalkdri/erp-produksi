@extends('erp.layout')
@section('title', 'Akun dan periode | CONTOH PRODUKSI')
@section('content')
@php
    $accountFailed = old('code') !== null;
@endphp
@section('book-actions')
    <button type="button" class="secondary" data-toggle-panel="new-account" aria-controls="new-account" aria-expanded="{{ $accountFailed ? 'true' : 'false' }}">@include('erp.icon', ['name' => 'plus'])Tambah rekening</button>
@endsection
@include('erp.books-head', ['active' => 'akun'])
<div class="books-forms">
    <section class="panel" id="new-account" @unless($accountFailed) hidden @endunless><h2>Tambah rekening kas atau bank</h2>
        <form class="form-grid" method="post" action="{{ route('accounting.accounts') }}">@csrf
            <label>Kode <input name="code" required></label><label>Nama rekening <input name="name" required></label><div class="wide"><button>Simpan rekening</button></div>
        </form>
    </section>
</div>
<section class="panel">
    <h2>Alur pembayaran transfer baru</h2>
    <p class="muted panel-lead">Mode akun perantara mencatat pembayaran transfer sebagai dana menunggu bank. Saldo rekening berubah saat mutasi bank dicocokkan di Pembukuan &gt; Kas &amp; bank. Pembayaran tunai tetap langsung dicatat ke kas.</p>
    <form method="post" action="{{ route('accounting.payment-mode') }}" class="inline-form">@csrf @method('PUT')
        <label>Mode <select name="payment_mode" required>
            <option value="direct" @selected($paymentMode === 'direct')>Langsung ke rekening</option>
            <option value="outstanding" @selected($paymentMode === 'outstanding')>Akun perantara sampai rekonsiliasi</option>
        </select></label>
        <button>Simpan mode</button>
    </form>
    <p class="muted form-hint">Berlaku hanya untuk pembayaran transfer yang dibuat setelah pengaturan disimpan. Jangan ubah mode untuk menyamakan transaksi lama; gunakan mutasi bank asli.</p>
</section>
<section class="panel">
    <h2>Periode fiskal</h2>
    <p class="muted panel-lead">Bulan dibuka otomatis saat ada transaksi. Kunci bulan yang sudah tutup buku supaya transaksinya tidak bisa diubah lagi.</p>
    <ul class="record-list">@forelse($periods as $period)
        <li>{{ $period->starts_on }} hingga {{ $period->ends_on }} · {{ $period->locked ? 'Terkunci' : 'Terbuka' }}
            @unless($period->locked)<form class="inline-form form-actions" method="post" action="{{ route('accounting.periods.lock', $period->id) }}" data-confirm="Kunci periode fiskal ini?">@csrf<label>Alasan penguncian <input name="reason" required></label><button class="secondary">Kunci periode</button></form>@endunless
        </li>
    @empty<li>Belum ada transaksi yang dibukukan.</li>@endforelse</ul>
</section>
<section class="panel flush">
    <div class="panel-heading"><h2>Daftar akun</h2></div>
    <div class="table-scroll"><table><thead><tr><th scope="col">Kode akun</th><th scope="col">Nama</th><th scope="col">Kas atau bank</th><th scope="col">Tindakan</th></tr></thead>
    <tbody>@foreach($accounts as $account)<tr><td>{{ $account->code }}</td><td>{{ $account->name }}</td><td>{{ $account->is_cash ? 'Ya' : '—' }}</td><td>
        @if($account->is_cash && $account->type === 'asset')
            <details><summary>Ubah nama</summary><form class="inline-form form-actions" method="post" action="{{ route('accounting.accounts.update', $account->id) }}">@csrf @method('PUT')<label>Nama rekening <input name="name" value="{{ $account->name }}" required></label><button>Simpan</button></form></details>
            <form class="form-actions" method="post" action="{{ route('accounting.accounts.destroy', $account->id) }}" data-confirm="Hapus rekening {{ $account->name }}? Rekening yang sudah dipakai tidak bisa dihapus.">@csrf @method('DELETE')<button class="danger">Hapus</button></form>
        @endif
    </td></tr>@endforeach</tbody></table></div>{{ $accounts->links() }}
</section>
@endsection
