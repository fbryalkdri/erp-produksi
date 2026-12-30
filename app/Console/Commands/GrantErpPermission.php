<?php

namespace App\Console\Commands;

use App\Domain\Erp\Access;
use App\Domain\Erp\Audit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class GrantErpPermission extends Command
{
    protected $signature = 'erp:permission {owner-email} {user-email} {permission} {--revoke}';

    protected $description = 'Grant or revoke an explicitly approved individual permission';

    public function handle(Audit $audit): int
    {
        if (! $this->input->isInteractive() || ! in_array($this->argument('permission'), Access::INDIVIDUAL, true)) {
            $this->error('Izin tidak dikenal atau sesi tidak interaktif.');

            return self::FAILURE;
        }
        $owner = User::query()->where(['role' => 'owner', 'active' => true, 'email' => strtolower($this->argument('owner-email'))])->first();
        if (! $owner || ! Hash::check((string) $this->secret('Kata sandi owner'), $owner->password)) {
            $this->error('Autorisasi owner gagal.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', strtolower($this->argument('user-email')))->where('role', 'admin')->first();
        if (! $user || ! $this->confirm('Terapkan perubahan izin untuk '.$user->email.'?')) {
            return self::FAILURE;
        }
        $permission = $this->argument('permission');
        $revoke = $this->option('revoke');
        DB::transaction(function () use ($user, $owner, $audit, $permission, $revoke): void {
            $current = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->role === 'admin', 409, 'Role akun telah berubah.');
            $key = ['user_id' => $user->id, 'permission' => $permission];
            $changed = $revoke ? DB::table('user_permissions')->where($key)->delete() : DB::table('user_permissions')->insertOrIgnore($key);
            if ($changed) {
                $current->increment('session_version');
                $audit->record($owner->id, $revoke ? 'permission.revoke' : 'permission.grant', 'users', $user->id, after: ['permission' => $permission]);
            }
        }, 5);
        $this->info('Perubahan izin selesai.');

        return self::SUCCESS;
    }
}
