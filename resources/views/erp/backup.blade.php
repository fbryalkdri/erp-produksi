@extends('erp.layout')
@section('title', 'Backup | CONTOH PRODUKSI')
@section('content')
@php
    $backupTime = fn ($value, string $format = 'd/m/Y H:i') => $value ? \Carbon\CarbonImmutable::parse($value, 'UTC')->setTimezone('Asia/Pontianak')->format($format) : null;
    $backupSize = fn ($bytes) => $bytes === null ? '—' : ($bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.').' MB' : max(1, (int) round($bytes / 1024)).' KB');
    $driveState = ! $connected ? 'Belum disambung' : (! $last || ! $details ? '—' : ($last->offsite_at ? 'Tersalin' : ($last->offsite_error ? 'Gagal tersalin' : 'Belum tersalin')));
@endphp
<header class="page-head">
    <div>
        <h1>Backup</h1>
        <p class="muted">Database dan semua lampiran disalin otomatis tiap malam pukul 02.00.</p>
    </div>
    <div class="page-actions">
        <form method="post" action="{{ route('settings.backup.download') }}">@csrf<button class="secondary">@include('erp.icon', ['name' => 'download'])Unduh backup terakhir</button></form>
        <form method="post" action="{{ route('settings.backup.run') }}">@csrf<button>Backup sekarang</button></form>
    </div>
</header>

@if($late)
    <p class="notice error">
        {{ $last ? 'Backup terakhir sudah lebih dari 2 hari lalu.' : 'Belum ada backup.' }}
        @unless($scheduleRunning) Jadwal otomatis belum berjalan: pasang cron harian di hosting sesuai petunjuk upload.@endunless
    </p>
@endif

<dl class="backup-status">
    <div><dt>Backup terakhir</dt><dd>{{ $backupTime($last?->finished_at) ?? 'Belum pernah' }}</dd></div>
    <div @class(['is-alert' => $driveState === 'Gagal tersalin'])><dt>Google Drive</dt><dd>{{ $driveState }}</dd></div>
    <div><dt>Uji buka backup</dt><dd>{{ $backupTime($verified?->verified_at, 'd/m/Y') ?? 'Belum pernah' }}</dd></div>
</dl>
@if($details && $last?->offsite_error && ! $last->offsite_at)<p class="muted backup-error">{{ $last->offsite_error }}</p>@endif

<section class="panel">
    <h2>Salinan di Google Drive</h2>
    @if($connected)
        <p>Tersambung ke <strong>{{ $account ?? 'akun Google' }}</strong>. Tiap backup disalin ke folder “Backup Contoh”; 30 salinan terakhir disimpan.</p>
        <form method="post" action="{{ route('settings.backup.google.disconnect') }}" data-confirm="Putuskan Google Drive? Backup berikutnya hanya tersimpan di server.">@csrf @method('DELETE')
            <button class="link-button danger-text">Putuskan Google Drive</button>
        </form>
    @else
        <p class="muted">Supaya data tetap aman bila server rusak. Cukup disiapkan sekali:</p>
        <ol class="backup-steps">
            <li>Buka <strong>console.cloud.google.com</strong>, buat project baru, lalu aktifkan <strong>Google Drive API</strong>.</li>
            <li>Di <strong>OAuth consent screen</strong> pilih External, isi nama aplikasi, lalu tekan <strong>Publish app</strong>.</li>
            <li>Di <strong>Credentials</strong> buat <strong>OAuth client ID</strong> jenis Web application, dengan Authorized redirect URI:
                <code class="backup-uri">{{ $redirect }}</code></li>
            <li>Salin Client ID dan Client secret ke bawah, lalu tekan Sambungkan.</li>
        </ol>
        <form method="post" action="{{ route('settings.backup.google') }}" class="backup-connect">@csrf
            <label>Client ID<input name="client_id" value="{{ old('client_id') }}" autocomplete="off" @required(! $hasClient) placeholder="…apps.googleusercontent.com"></label>
            <label>Client secret<input name="client_secret" type="password" autocomplete="off" @required(! $hasClient) @if($hasClient) placeholder="Sudah tersimpan" @endif></label>
            <button>Sambungkan Google Drive</button>
        </form>
    @endif
</section>

<section class="panel">
    <h2>Kunci backup</h2>
    <p class="muted">Berkas backup dikunci. Simpan kuncinya di tempat aman, terpisah dari Google Drive. Tanpa kunci ini backup tidak bisa dibuka.</p>
    <form method="post" action="{{ route('settings.backup.key') }}" class="backup-key">@csrf
        <label>Password Anda<input name="password" type="password" autocomplete="current-password" required></label>
        <button class="secondary">@include('erp.icon', ['name' => 'lock'])Unduh kunci</button>
    </form>
</section>

<section class="panel flush">
    <div class="panel-heading"><h2>Riwayat</h2></div>
    <div class="table-scroll" role="region" aria-label="Riwayat backup" tabindex="0" data-stack><table>
        <thead><tr><th scope="col">Waktu</th><th scope="col">Dibuat</th><th scope="col">Hasil</th><th scope="col">Google Drive</th><th scope="col" class="money">Ukuran</th></tr></thead>
        <tbody>@forelse($runs as $run)<tr>
            <td>{{ $backupTime($run->finished_at ?? $run->created_at) }}</td>
            <td>{{ ($run->trigger ?? null) === 'manual' ? 'Manual' : 'Otomatis' }}</td>
            <td @class(['danger-text' => $run->status === 'failed'])>{{ ['completed' => 'Berhasil', 'failed' => 'Gagal', 'running' => 'Berjalan'][$run->status] ?? $run->status }}</td>
            <td @class(['danger-text' => empty($run->offsite_at) && ! empty($run->offsite_error)])>{{ ! empty($run->offsite_at) ? 'Ada di Drive' : (! empty($run->offsite_error) ? 'Gagal ke Drive' : '—') }}</td>
            <td class="money">{{ $backupSize($run->size_bytes ?? null) }}</td>
        </tr>@empty<tr><td colspan="5">Belum ada backup.</td></tr>@endforelse</tbody>
    </table></div>
</section>
@endsection
