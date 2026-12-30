<?php

namespace App\Console\Commands;

use App\Domain\Erp\Audit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetErpTotp extends Command
{
    protected $signature = 'erp:totp-reset {email}';

    protected $description = 'Remove the Google Authenticator from an account so it is set up again at the next sign-in';

    public function handle(Audit $audit): int
    {
        $email = strtolower((string) $this->argument('email'));
        $reset = DB::transaction(function () use ($email, $audit): bool {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if (! $user) {
                return false;
            }
            $user->totp_secret = null;
            $user->totp_last_step = null;
            $user->session_version++;
            $user->save();
            $audit->record(null, 'authenticator.reset', 'users', $user->id);

            return true;
        }, 5);

        if (! $reset) {
            $this->error('Akun tidak ditemukan.');

            return self::FAILURE;
        }
        $this->info('Google Authenticator direset dan semua sesi akun dicabut. Atur ulang saat masuk berikutnya.');

        return self::SUCCESS;
    }
}
