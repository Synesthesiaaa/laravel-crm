<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| Run `php artisan schedule:run` every minute via OS task scheduler (cron):
|   * * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1
|
| On Windows (Task Scheduler):
|   Action: php C:\xampp\htdocs\laravel-crm\artisan schedule:run
|   Trigger: every 1 minute
|
*/

// Prune expired Spatie activity log records older than 90 days
Schedule::command('activitylog:clean --days=90')
    ->daily()
    ->at('01:00')
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Prune durable read receipts for derived notification items.
Schedule::call(function (): void {
    app(\App\Services\Notifications\NotificationReadService::class)
        ->prune((int) config('notifications.read_state_retention_days', 90));
})->daily()->at('01:30')->name('prune-notification-read-states')->withoutOverlapping();

// Prune stale queue jobs and failed jobs (keep 7 days)
Schedule::command('queue:prune-failed --hours=168')
    ->daily()
    ->at('02:00')
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Permanently delete records covered by active form retention policies.
Schedule::command('data-retention:run')
    ->everyMinute()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Clear expired cache entries (file driver only — Redis manages its own TTL)
Schedule::command('cache:prune-stale-tags')
    ->hourly()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Invalidate dashboard stats cache to force fresh data every hour
Schedule::call(function () {
    \Illuminate\Support\Facades\Cache::forget('admin_dashboard_stats');
    \Illuminate\Support\Facades\Cache::forget('dashboard_activity_trend');
    \Illuminate\Support\Facades\Cache::forget('dashboard_top_agents');
})->hourly()->name('invalidate-dashboard-cache')->withoutOverlapping();

// Reconcile stuck call sessions: force stale active calls to failed
Schedule::job(new \App\Jobs\ReconcileCallStateJob)
    ->everyFifteenMinutes()
    ->name('reconcile-call-state')
    ->withoutOverlapping(10);

// Surface recent failed application jobs as telephony alerts.
Schedule::job(new \App\Jobs\ProcessTelephonyDeadLettersJob)
    ->everyTenMinutes()
    ->name('process-telephony-dead-letters')
    ->withoutOverlapping(10);

// Capture Horizon metrics for the dashboard.
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Keep local call history warm without making the scheduler perform remote I/O.
if ((bool) config('vicidial.call_history_sync.schedule_enabled', true)) {
    Schedule::command('vicidial:sync-call-history --recent')
        ->everyMinute()
        ->withoutOverlapping(2)
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/scheduler.log'));
}

Schedule::command('email-campaigns:maintain')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('email-campaigns:dispatch-due --recover')->everyMinute()->withoutOverlapping(5);
Schedule::command('email-feedback:maintain')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('users:imports-prune')->hourly()->withoutOverlapping();
Schedule::command('checkpoints:rollout')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Dispatch durable remote telephony writes and quarantine claims whose worker
// disappeared after dispatch, since replaying them could duplicate remote work.
Schedule::call(function (): void {
    $outbox = app(\App\Services\Telephony\TelephonySyncOutboxService::class);
    $outbox->expireStaleClaims();
    $outbox->dispatchPending();
})->everyMinute()->name('dispatch-telephony-sync-outbox')->withoutOverlapping(5);
