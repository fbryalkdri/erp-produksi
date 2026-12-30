<?php

namespace App\Console\Commands;

use App\Domain\Erp\Backup;
use Illuminate\Console\Command;
use RuntimeException;

class RunErpBackup extends Command
{
    protected $signature = 'erp:backup';

    protected $description = 'Create an encrypted database and attachment backup';

    public function handle(Backup $backup): int
    {
        try {
            $this->info('Backup selesai: '.$backup->run());

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
