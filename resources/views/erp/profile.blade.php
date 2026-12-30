@extends('erp.layout')
@section('title', 'Akun saya | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Akun saya</h1><p class="muted">{{ auth()->user()->email }}</p></div></header>
@if(in_array(auth()->user()->role, \App\Http\Controllers\SessionController::TOTP_ROLES, true))
<section class="panel">
    <h2>Google Authenticator</h2>
    <p>@include('erp.status', ['status' => auth()->user()->totp_secret ? 'active' : 'inactive']) Kode dari Google Authenticator wajib dimasukkan setiap kali akun owner masuk.</p>
    <p class="muted">Jika HP hilang atau diganti, minta pengelola server menjalankan reset autentikator; Anda akan diminta memasang ulang saat masuk berikutnya.</p>
</section>
@endif
<section class="panel">
    <h2>Ubah kata sandi</h2>
    <form class="form-grid" method="post" action="{{ route('settings.password') }}">@csrf @method('PUT')
        <label class="wide">Kata sandi saat ini <input name="current_password" type="password" autocomplete="current-password" required></label>
        <label>Kata sandi baru <input name="password" type="password" autocomplete="new-password" minlength="12" required></label>
        <label>Ulangi kata sandi baru <input name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required></label>
        <div class="wide"><button>Perbarui kata sandi</button></div>
    </form>
</section>
@endsection
