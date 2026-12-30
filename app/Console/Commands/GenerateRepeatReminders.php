<?php

namespace App\Console\Commands;

use App\Domain\Erp\Crm;
use Illuminate\Console\Command;

class GenerateRepeatReminders extends Command
{
    protected $signature = 'erp:repeat-reminders';

    protected $description = 'Create in-app reminders from the most recently completed orders';

    public function handle(Crm $crm): int
    {
        $crm->refreshReminders();

        return self::SUCCESS;
    }
}
