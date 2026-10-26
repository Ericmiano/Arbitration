<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// On cPanel (no persistent scheduler process), a single cron entry runs
// `php artisan schedule:run` every minute and Laravel dispatches whatever's
// actually due - so this one line is the only cron entry ever needed here.
Schedule::command('cases:remind-updates')->daily();

// No persistent queue worker on cPanel either, so document scans (and
// anything else queued) would sit in `jobs` forever without this: drain
// whatever's waiting once a minute, bounded so it can't run into the next
// minute's invocation. --stop-when-empty also means the process exits
// itself rather than idling and costing a process slot between runs.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();
