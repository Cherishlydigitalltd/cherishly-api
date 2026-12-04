<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Jobs\SettlePendingFunds;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');




// Hourly rather than once a day: it only settles funds whose available_at
// has passed, so extra runs are harmless, and a missed ping (the scheduler
// is driven by an outside service hitting /api/cron/run) no longer delays
// settlement by a whole day.
Schedule::job(new SettlePendingFunds)->hourly()->name('settle-pending-funds')->withoutOverlapping();

// Invitations the host scheduled for later.
Schedule::call(fn () => app(\App\Services\InvitationService::class)->sendDueScheduled())
    ->everyMinute()
    ->name('send-scheduled-invitations')
    ->withoutOverlapping();

// Vendor orders marked delivered that the celebrant didn't confirm or dispute.
Schedule::call(fn () => app(\App\Services\MarketplaceService::class)->autoComplete())
    ->hourly()
    ->name('complete-delivered-vendor-orders')
    ->withoutOverlapping();

// Delete sign-in tokens that expired more than a day ago.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->name('prune-expired-tokens');

// The nightly database backup is NOT scheduled here. The scheduler is
// triggered by a web request (/api/cron/run), and on the shared host the
// backup never finished that way. It runs from its own cPanel cron job:
//   0 2 * * *  cd ~/webapi.cherishlyng.com && /usr/local/bin/php artisan db:backup
// Nightly wallet check: hourly between 02:00 and 05:00 UTC (3–6am Lagos),
// doing its work once a day, so one missed cron ping doesn't skip a night.
Schedule::command('wallets:check')->hourlyAt(0)->between('02:00', '05:00')->name('wallet-check')->withoutOverlapping(30);
