<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Small key-value store for settings the owner changes from the app. Secret values are encrypted with the app key.
 */
class Settings
{
    public function supported(): bool
    {
        return Schema::hasTable('erp_settings');
    }

    public function get(string $key, bool $secret = false): ?string
    {
        if (! $this->supported()) {
            return null;
        }
        $value = DB::table('erp_settings')->where('key', $key)->value('value');
        if ($value === null || ! $secret) {
            return $value;
        }
        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null;
        }
    }

    public function put(string $key, ?string $value, bool $secret = false): void
    {
        if ($value === null) {
            DB::table('erp_settings')->where('key', $key)->delete();

            return;
        }
        DB::table('erp_settings')->updateOrInsert(['key' => $key], [
            'value' => $secret ? Crypt::encryptString($value) : $value, 'updated_at' => now(), 'created_at' => now(),
        ]);
    }
}
