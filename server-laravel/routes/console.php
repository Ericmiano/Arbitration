<?php

use Illuminate\Support\Facades\Schedule;

// On cPanel (no persistent scheduler process), a single cron entry runs
// `php artisan schedule:run` every minute and Laravel dispatches whatever's
// actually due - so this one line is the only cron entry ever needed here.
// Paused (Nov 2026): AAK has no record of which historical cases closed, so
// every one is still 'ongoing' and this would ask arbitrators for updates on
// cases going back to 2016. Re-enable once closure records are captured.
// Schedule::command('cases:remind-updates')->daily();

// No persistent queue worker on cPanel either, so document scans (and
// anything else queued) would sit in `jobs` forever without this: drain
// whatever's waiting once a minute, bounded so it can't run into the next
// minute's invocation. --stop-when-empty also means the process exits
// itself rather than idling and costing a process slot between runs.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();
