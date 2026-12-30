<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk | CONTOH PRODUKSI ERP</title>
    <link rel="stylesheet" href="{{ asset('erp.css') }}?v={{ filemtime(public_path('erp.css')) }}">
    <link rel="icon" type="image/png" href="{{ asset('brand/favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
    <script src="{{ asset('erp.js') }}?v={{ filemtime(public_path('erp.js')) }}" defer></script>
</head>
<body class="login-body">
@php
    $flow = [
        ['icon' => 'file-text', 'label' => 'Penawaran'],
        ['icon' => 'clipboard', 'label' => 'Order'],
        ['icon' => 'factory', 'label' => 'Produksi'],
        ['icon' => 'truck', 'label' => 'Pengiriman'],
        ['icon' => 'receipt', 'label' => 'Invoice'],
    ];
@endphp
<div class="login-frame">
    <aside class="login-aside" aria-label="CONTOH PRODUKSI">
        <div class="wordmark"><img class="logo" src="{{ asset('brand/logo-white.png') }}" alt="CONTOH PRODUKSI" width="665" height="240"></div>
        <div class="login-story">
            <p class="login-statement">Operasional sablon cup <strong>CONTOH PRODUKSI</strong>, dari penawaran sampai tagihan.</p>
            <ol class="login-flow">
                @foreach($flow as $flowStep)
                    <li>@include('erp.icon', ['name' => $flowStep['icon']])<span>{{ $flowStep['label'] }}</span></li>
                @endforeach
            </ol>
        </div>
        <p class="login-foot"><span>#ContohUntukmu</span><span>© {{ now('Asia/Pontianak')->year }} CONTOH PRODUKSI</span></p>
    </aside>
    <main class="login-main">
        <div class="login-panel">
            <img class="login-logo" src="{{ asset('brand/logo.png') }}" alt="CONTOH PRODUKSI" width="665" height="240">
            @if($step === 'password')
                <h1>Masuk ke ERP</h1>
                <p class="muted login-lead">Gunakan email dan kata sandi akun Anda.</p>
                @include('erp.notices')
                <form method="post" action="{{ route('session.store') }}" data-login-form>
                    @csrf
                    <label>Email
                        <span class="field-icon">@include('erp.icon', ['name' => 'mail'])<input name="email" type="email" autocomplete="username" value="{{ old('email') }}" placeholder="nama@email.com" required autofocus></span>
                    </label>
                    <label>Kata sandi
                        <span class="field-icon">@include('erp.icon', ['name' => 'lock'])<input id="login-password" name="password" type="password" autocomplete="current-password" required>
                            <button type="button" class="reveal" aria-controls="login-password" aria-pressed="false" aria-label="Tampilkan kata sandi" data-reveal>@include('erp.icon', ['name' => 'eye'])@include('erp.icon', ['name' => 'eye-off'])</button>
                        </span>
                    </label>
                    <button type="submit" class="login-submit"><span data-submit-label>Masuk</span>@include('erp.icon', ['name' => 'arrow-right'])@include('erp.icon', ['name' => 'loader'])</button>
                </form>
                <p class="login-help">Lupa kata sandi? Hubungi owner atau admin untuk mengatur ulang.</p>
            @else
                @if($step === 'totp-setup')
                    <h1>Aktifkan Google Authenticator</h1>
                    <p class="muted login-lead">Akun owner wajib memakai kode dari Google Authenticator. Lakukan sekali saja.</p>
                    <ol class="setup-steps">
                        <li>Buka aplikasi <strong>Google Authenticator</strong> di HP, ketuk <strong>+</strong>, lalu pilih <strong>Masukkan kunci penyiapan</strong>.</li>
                        <li>Isi nama akun <strong>{{ $pendingEmail }}</strong> dan kunci berikut, jenis <strong>Berbasis waktu</strong>:
                            <code class="setup-key">{{ $setupKey }}</code>
                            <a class="setup-link" href="{{ $setupUrl }}">Buka langsung di Google Authenticator (jika halaman ini dibuka di HP)</a>
                        </li>
                        <li>Masukkan kode 6 angka yang muncul di aplikasi.</li>
                    </ol>
                @else
                    <h1>Kode Google Authenticator</h1>
                    <p class="muted login-lead">Buka Google Authenticator di HP Anda dan masukkan kode 6 angka untuk <strong>{{ $pendingEmail }}</strong>.</p>
                @endif
                @include('erp.notices')
                <form method="post" action="{{ route('login.totp.verify') }}" data-login-form>
                    @csrf
                    <label>Kode 6 angka
                        <span class="field-icon">@include('erp.icon', ['name' => 'lock'])<input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="123456" required autofocus></span>
                    </label>
                    <button type="submit" class="login-submit"><span data-submit-label>{{ $step === 'totp-setup' ? 'Aktifkan dan masuk' : 'Verifikasi' }}</span>@include('erp.icon', ['name' => 'arrow-right'])@include('erp.icon', ['name' => 'loader'])</button>
                </form>
                <p class="login-help"><a href="{{ route('login') }}">Kembali ke halaman masuk</a> · HP hilang? Hubungi pengelola server untuk mereset autentikator.</p>
            @endif
        </div>
    </main>
</div>
</body>
</html>
