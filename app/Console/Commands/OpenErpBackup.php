<?php

namespace App\Console\Commands;

use App\Domain\Erp\Backup;
use Illuminate\Console\Command;
use RuntimeException;

class OpenErpBackup extends Command
{
    protected $signature = 'erp:backup-open {file : Encrypted backup (.zip.enc)} {output : Where to write the plain zip} {--key= : Base64 key; defaults to this server\'s key}';

    protected $description = 'Decrypt a backup into a plain zip with database.sqlite and attachments, for a manual restore';

    public function handle(Backup $backup): int
    {
        try {
            $backup->open($this->argument('file'), $this->argument('output'), $this->option('key'));
            $this->info('Backup dibuka: '.$this->argument('output'));

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
