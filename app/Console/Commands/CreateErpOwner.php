<?php

namespace App\Console\Commands;

use App\Domain\Erp\Audit;
use App\Models\User;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateErpOwner extends Command
{
    protected $signature = 'erp:owner {name} {email}';

    protected $description = 'Create the initial ERP owner';

    public function handle(Audit $audit): int
    {
        if (! $this->input->isInteractive() || User::query()->where('role', 'owner')->exists()) {
            $this->error('Perintah memerlukan sesi interaktif dan hanya berlaku sebelum owner pertama dibuat.');

            return self::FAILURE;
        }

        $data = Validator::make([
            'name' => $this->argument('name'),
            'email' => strtolower($this->argument('email')),
            'password' => $this->secret('Kata sandi'),
            'password_confirmation' => $this->secret('Ulangi kata sandi'),
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Password::min(12)->max(72), function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 72) {
                    $fail('Kata sandi tidak boleh melebihi 72 byte.');
                }
            }],
        ])->validate();

        DB::transaction(function () use ($data, $audit): void {
            $user = new User($data);
            $user->role = 'owner';
            $user->save();
            $audit->record($user->id, 'user.bootstrap', 'users', $user->id);
        });

        $this->info('Akun owner dibuat.');

        return self::SUCCESS;
    }
}
