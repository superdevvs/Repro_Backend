<?php
\Illuminate\Support\Facades\Schedule::command('social-studio:tick')->everyMinute()->withoutOverlapping(10)->runInBackground();
\Illuminate\Support\Facades\Schedule::command('listing-studio:expire-early-access')
    ->timezone('America/New_York')->cron('0-34 0 1 1 *')
    ->when(fn () => \App\Services\ListingStudio\StudioEarlyAccess::expiryWindow())
    ->withoutOverlapping(2)->onOneServer()->runInBackground();

\Illuminate\Support\Facades\Schedule::command('iguide-lab:prune-import-uploads')->hourly()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('iguide-lab:tour-monitors')->everyMinute()->withoutOverlapping(5)->runInBackground();

\Illuminate\Support\Facades\Schedule::command('messaging:prune-uploads')->daily()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('lightbox-ai:maintain')->hourly()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('voice:maintain-voicemail', function (\App\Services\Voice\VoiceVoicemailService $voicemail) {
    $voicemail->maintain();
    $this->info('Voicemail maintenance completed.');
});
\Illuminate\Support\Facades\Schedule::command('voice:maintain-voicemail')->everyMinute()->withoutOverlapping();

\Illuminate\Support\Facades\Schedule::command('copilot:check-watches')->everyFiveMinutes()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('copilot:prune')->dailyAt('03:35')->withoutOverlapping();

use App\Jobs\SendSystemEmailDispatchJob;
use App\Models\ShootUploadAttempt;
use App\Models\SystemEmailDispatch;
use App\Services\SystemOverviewTelemetryService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('system-overview:prune', function (SystemOverviewTelemetryService $telemetry) {
    $result = $telemetry->prune();
    $this->info('System overview telemetry pruned.');
    foreach ($result as $table => $count) {
        $this->line(sprintf('%s: %d', $table, $count));
    }
})->purpose('Prune system overview telemetry older than 24 hours');

Artisan::command('system-emails:recover {--limit=100}', function () {
    $limit = max(1, min((int) $this->option('limit'), 500));

    SystemEmailDispatch::query()
        ->where('status', 'pending')
        ->where('created_at', '<=', now()->subMinute())
        ->oldest('id')
        ->limit($limit)
        ->pluck('id')
        ->each(fn (int $id) => SendSystemEmailDispatchJob::dispatch($id));

    SystemEmailDispatch::query()
        ->where('status', 'failed')
        ->where('attempt_count', '<', 5)
        ->where('updated_at', '<=', now()->subMinutes(2))
        ->oldest('id')
        ->limit($limit)
        ->pluck('id')
        ->each(fn (int $id) => SendSystemEmailDispatchJob::dispatch($id));

    $uncertain = SystemEmailDispatch::query()
        ->where('status', 'processing')
        ->where('updated_at', '<=', now()->subMinutes(5))
        ->pluck('id')
        ->all();

    if ($uncertain !== []) {
        Log::critical('System email dispatches require provider reconciliation before resend.', [
            'dispatch_ids' => $uncertain,
        ]);
    }

    $overdue = SystemEmailDispatch::query()
        ->whereIn('status', ['pending', 'failed'])
        ->where('created_at', '<=', now()->subMinutes(5))
        ->count();

    if ($overdue > 0) {
        Log::critical('System email outbox has dispatches older than five minutes.', [
            'overdue_count' => $overdue,
        ]);
    }

    $this->info('System email outbox recovery queued.');
})->purpose('Recover known-safe pending/failed protected email dispatches');

Artisan::command('shoot-uploads:audit-pending {--minutes=5}', function () {
    $minutes = max(1, min((int) $this->option('minutes'), 1440));
    $stale = ShootUploadAttempt::query()
        ->where('status', ShootUploadAttempt::STATUS_PENDING)
        ->where('updated_at', '<=', now()->subMinutes($minutes))
        ->oldest('id')
        ->get(['id', 'shoot_id', 'actor_id', 'idempotency_key', 'correlation_id', 'updated_at']);

    if ($stale->isNotEmpty()) {
        Log::critical('Upload attempts require reconciliation before retry.', [
            'threshold_minutes' => $minutes,
            'attempt_count' => $stale->count(),
            'attempts' => $stale->map(fn (ShootUploadAttempt $attempt) => [
                'id' => $attempt->id,
                'shoot_id' => $attempt->shoot_id,
                'actor_id' => $attempt->actor_id,
                'idempotency_key' => $attempt->idempotency_key,
                'correlation_id' => $attempt->correlation_id,
                'updated_at' => $attempt->updated_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    $this->info(sprintf('Upload attempt audit complete: %d stale pending attempt(s).', $stale->count()));
})->purpose('Alert on pending upload attempts that require safe reconciliation');

Artisan::command('groundwire-sms:recover', function () {
    app(\App\Services\Messaging\GroundwireSmsPushService::class)->recover();
    $this->info('Groundwire notification recovery complete.');
})->purpose('Recover recent Groundwire SMS notifications without resending messages');

// Generic native alert outbox. Off until separately configured and device-verified.
\Illuminate\Support\Facades\Artisan::command('mobile-notifications:dispatch', function () {
    app(\App\Services\MobileNotifications\MobileNotificationService::class)->reconcile();
})->purpose('Repair and enqueue pending native notification alerts');
\Illuminate\Support\Facades\Schedule::command('mobile-notifications:dispatch')->everyMinute()->withoutOverlapping();

\Illuminate\Support\Facades\Schedule::command('provider:auto-deliver --limit=100')->everyFiveMinutes()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('delivery-notifications:recover --limit=100')->everyMinute()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('aryeo:monitor-api')->everyMinute()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('checkins:weekly-summary', function (\App\Services\ClientCheckins $checkins) {
    $settings = $checkins->settings();
    if ($settings['enabled'] && $settings['automatic_summary']) {
        $checkins->summary(now('America/New_York')->startOfWeek(\Carbon\Carbon::MONDAY)->subWeek()->toDateString());
    }
});
\Illuminate\Support\Facades\Schedule::command('checkins:weekly-summary')
    ->weeklyOn(1, '08:00')->timezone('America/New_York')->withoutOverlapping(30)->runInBackground();
