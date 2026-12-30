<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('erp:repeat-reminders')->dailyAt('07:00')->timezone('Asia/Pontianak')->withoutOverlapping();

Schedule::command('erp:backup')->dailyAt('02:00')->timezone('Asia/Pontianak')->withoutOverlapping();
Schedule::command('erp:backup-verify')->weeklyOn(0, '03:00')->timezone('Asia/Pontianak')->withoutOverlapping();
