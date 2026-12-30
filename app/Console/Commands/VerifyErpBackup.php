<?php

namespace App\Console\Commands;

use App\Domain\Erp\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class VerifyErpBackup extends Command
{
    protected $signature = 'erp:backup-verify {name?}';

    protected $description = 'Verify a backup with an isolated SQLite restore and checksum checks';

    public function handle(Backup $backup): int
    {
        $start = microtime(true);
        try {
            $result = $backup->verify($this->argument('name'));
            $this->info(sprintf('Restore terisolasi selesai dalam %.2f detik. %d lampiran cocok, debit dan kredit seimbang.', microtime(true) - $start, $result['attachments']));

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            Log::error('ERP backup verification failed', ['exception_type' => $error::class]);
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
