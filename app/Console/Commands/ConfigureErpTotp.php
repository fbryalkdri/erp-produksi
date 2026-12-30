<?php

namespace App\Console\Commands;

use App\Domain\Erp\Audit;
use App\Http\Controllers\SessionController;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

class ConfigureErpTotp extends Command
{
    protected $signature = 'erp:totp {email}';

    protected $description = 'Provision a Google Authenticator for an owner account';

    public function handle(Google2FA $totp, Audit $audit): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Gunakan terminal privat dan interaktif.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', strtolower($this->argument('email')))->where('active', true)
            ->whereIn('role', SessionController::TOTP_ROLES)->first();
        if (! $user) {
            $this->error('Akun owner aktif tidak ditemukan.');

            return self::FAILURE;
        }

        $secret = $totp->generateSecretKey();
        $this->line('Tambahkan akun berikut ke aplikasi autentikator di terminal privat ini.');
        $this->line($totp->getQRCodeUrl(config('app.name'), $user->email, $secret));
        $code = (string) $this->secret('Kode 6 digit dari aplikasi autentikator');
        $step = preg_match('/^[0-9]{6}$/', $code) ? $totp->verifyKeyNewer($secret, $code, -1, 1) : false;
        if (! is_int($step)) {
            $this->error('Kode verifikasi tidak sesuai. Autentikator tidak diubah.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $secret, $step, $audit): void {
            $account = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $account->active || ! in_array($account->role, SessionController::TOTP_ROLES, true)) {
                throw new \RuntimeException('Akun tidak lagi memenuhi syarat untuk autentikator.');
            }
            $account->totp_secret = $secret;
            $account->totp_last_step = $step;
            $account->session_version++;
            $account->save();
            $audit->record($account->id, 'authenticator.provision', 'users', $account->id);
        }, 5);
        $this->info('Autentikator aktif. Sesi lama telah dicabut. Gunakan kode berikutnya untuk masuk.');

        return self::SUCCESS;
    }
}
