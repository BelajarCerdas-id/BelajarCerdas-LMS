<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Finalize exam attempts that expired while the student was disconnected:
// without this they stay in_progress forever and their grade never appears
// in teacher grading. The command is idempotent and cheap when nothing is
// pending.
Schedule::command('assessment:finalize-expired')->everyMinute()->withoutOverlapping(10);
