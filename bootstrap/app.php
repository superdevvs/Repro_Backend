<?php

use App\Http\Controllers\HealthCheckController;
use App\Http\Middleware\EnsureAuthenticatedUserIsActive;
use App\Http\Middleware\ImpersonationMiddleware;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SystemOverviewTelemetryMiddleware;
use App\Http\Middleware\TelnyxToolBridgeAuth;
use App\Http\Middleware\ValidateExternalApiKey;
use App\Jobs\DispatchScheduledMessages;
use App\Services\SystemOverviewTelemetryService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        // /up reads the database and names its engine (Laravel's default
        // health route never touched the database). No middleware group, so a
        // health ping starts no session and writes nothing.
        then: function () {
            Route::get('/up', HealthCheckController::class)->name('health');
        },
    )
    ->withSchedule(function (Schedule $schedule) {
        // Sales CRM. Every command returns early while CRM_ENABLED is off.
        $schedule->command('crm:send-due')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('crm:nightly')->dailyAt('03:15')->withoutOverlapping()->onOneServer();
        $schedule->command('crm:follow-up-digest')->weekdays()->at('07:00')->timezone(\App\Services\Crm\CrmBusinessTime::TIMEZONE)->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Crm\CrmWebsiteIntakeReceipt::class)->retryPending())
            ->name('crm:website-intake')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('crm:calendar-sync')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('voice-browser:reconcile')->everyMinute()->withoutOverlapping();
        $schedule->command('groundwire-sms:recover')->everyMinute()->withoutOverlapping();
        // Laravel 11 in this project boots schedules from the application builder.
        $schedule->command('automations:run-system')->everyMinute()->withoutOverlapping();
        $schedule->job(new DispatchScheduledMessages)->everyMinute();
        // Cadence matches app/Console/Kernel.php. everyMinute + failed-run gaps
        // previously re-fired property-contact SMS in a loop (2026-09-30 storm).
        $schedule->command('messaging:shoot-reminders')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('messaging:property-contact-reminders')->dailyAt('09:00')->withoutOverlapping();
        $schedule->command('messaging:invoice-reminders')->dailyAt('09:30')->withoutOverlapping();
        $schedule->command('messaging:payment-reminders-sweep')->weeklyOn(1, '04:30')->withoutOverlapping();
        // Invoice summaries and payouts also run through automations:run-system;
        // their visible rules retain Monday 03:00 and Sunday 05:00 defaults.
        $schedule->command('cubicasa:resync-pending')->everyThirtyMinutes()->withoutOverlapping();
        $schedule->command('floorplans:recover-provider-assets --limit=100')->everyTenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Shoots\GeneratedThreeDPlans::class)->recover())
            ->name('shoots:3d-plan-recover')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        // A short, dedicated drain also supports hosts where installing a
        // system service requires escalated permissions.
        $schedule->command('queue:work database', [
            '--queue' => config('shoot_3d_plans.queue'), '--stop-when-empty',
            '--max-jobs' => 2, '--max-time' => 150, '--timeout' => 150,
        ])->name('shoots:3d-plan-worker')->everyMinute()
            ->when(fn () => config('shoot_3d_plans.enabled') && config('shoot_3d_plans.scheduler_worker'))
            ->withoutOverlapping(6)->onOneServer()->runInBackground();
        // Reconciliation safety net for an iGuide the photographer produces
        // hours or days after the booking, when no webhook reached us. This was
        // only ever registered in app/Console/Kernel.php, which withSchedule()
        // makes inert, so it never actually ran.
        //
        // Offset to :15/:45 rather than sharing CubiCasa's :00/:30 slot. Both
        // resync commands write shoot rows, the database is SQLite, and
        // cubicasa:resync-pending is already failing on "database is locked".
        // Running a second writer in the same minute would only add to that.
        $schedule->command('iguide:resync-pending')->cron('15,45 * * * *')->withoutOverlapping();
        $schedule->command('iguide-uploads:prune')
            ->cron('7,37 * * * *')
            ->withoutOverlapping()
            ->onOneServer();
        $schedule->command('system-overview:prune')->hourly();
        $schedule->command('auth:prune-security-limits --limit=1000')->hourly()->withoutOverlapping();
        $schedule->command('telnyx:prune-webhook-events')->dailyAt('02:30');
        $schedule->command('messages:retry-stuck --minutes=5 --max-attempts=3 --limit=100')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->onOneServer();
        $schedule->command('voice:dispatch-scheduled-calls')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();
        $schedule->command('messaging:audit-transactional-email --hours=168 --limit=50')
            ->dailyAt('08:00')
            ->onOneServer();
        $schedule->command('system-emails:recover --limit=100')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();
        $schedule->command('listing-studio:recover-account-setups --limit=100')
            ->everyMinute()->withoutOverlapping()->onOneServer();
        $schedule->command('listing-studio:prune-guest-trials --limit=100')
            ->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('listing-studio:billing-emails-dispatch --limit=100')
            ->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('listing-studio:subscription-receipts-dispatch --limit=100')
            ->everyMinute()->withoutOverlapping()->onOneServer();
        $schedule->command('listing-studio:orders-dispatch --limit=100')
            ->everyMinute()->withoutOverlapping()->onOneServer();
        $schedule->command('listing-studio:paid-uploads-prune --limit=100')
            ->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('shoot-uploads:audit-pending --minutes=5')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->onOneServer();
        // Completed/failed upload replays expire after 30 days; pending attempts are never pruned.
        $schedule->command('model:prune')->dailyAt('03:45')->withoutOverlapping()->onOneServer();
        // Failed-job rows older than 14 days. Off until the remaining rows are
        // archived; QUEUE_PRUNE_FAILED_ENABLED turns it on.
        $schedule->command('queue:prune-failed --hours=336')
            ->dailyAt('03:55')->withoutOverlapping()->onOneServer()
            ->when(fn () => (bool) config('queue.failed.prune_enabled'));
        // Outside alerting: database, backup age, free disk and the oldest
        // waiting job, pinged to the alert service. Off while
        // HEARTBEAT_PING_URL is empty.
        $schedule->command('ops:heartbeat')
            ->everyMinute()->withoutOverlapping(5)->runInBackground()
            ->when(fn () => trim((string) config('heartbeat.url')) !== '');
        $schedule->command('media:prune-downloads')->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('media:prune-editor-archives --apply --json')
            ->dailyAt('04:15')->withoutOverlapping()->onOneServer()
            ->sendOutputTo(storage_path('logs/editor-archive-retention.log'));
    })
    ->withMiddleware(function (Middleware $middleware) {
        // Laravel's own health route was exempt from maintenance mode; keep that.
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
        $middleware->prepend(\App\Http\Middleware\ApiRequestContextMiddleware::class);
        $middleware->prepend(\App\Http\Middleware\ServerMonitorTiming::class);
        $middleware->prepend(\Illuminate\Http\Middleware\HandleCors::class);
        $middleware->prepend(\App\Http\Middleware\ListingStudioAdmissionCors::class);
        // Must stay first: it answers Telnyx during maintenance before the
        // maintenance check and before any middleware that touches the database.
        $middleware->prepend(\App\Http\Middleware\CaptureTelnyxDuringMaintenance::class);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustConfiguredProxies::class);
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_TRAEFIK,
        );
        $middleware->validateCsrfTokens(except: [
            'iguide_webhook.php',
            'cubicasa_webhook.php',
        ]);

        // Append impersonation middleware to run after auth
        $middleware->api(append: [
            ImpersonationMiddleware::class,
            EnsureAuthenticatedUserIsActive::class,
            \App\Http\Middleware\EnforceEmailVerificationPilot::class,
            SystemOverviewTelemetryMiddleware::class,
        ]);

        // Ensure bearer authentication and impersonation resolve before account gates.
        $middleware->appendToPriorityList(\Illuminate\Auth\Middleware\Authenticate::class, ImpersonationMiddleware::class);
        $middleware->appendToPriorityList(ImpersonationMiddleware::class, EnsureAuthenticatedUserIsActive::class);
        $middleware->appendToPriorityList(EnsureAuthenticatedUserIsActive::class, \App\Http\Middleware\EnforceEmailVerificationPilot::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'impersonate' => ImpersonationMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'external_api_key' => ValidateExternalApiKey::class,
            'telnyx.toolbridge' => TelnyxToolBridgeAuth::class,
            'crm.enabled' => \App\Http\Middleware\EnsureCrmEnabled::class,
        ]);
    })
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withExceptions(function (Exceptions $exceptions) {
        // API diagnostics are deliberately redacted by the response/telemetry services.
        $exceptions->report(function (\Throwable $exception) {
            if (request()->is('api/*')) {
                return false;
            }
        });

        // Add CORS headers to all error responses
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            $responder = app(\App\Services\ApiErrorResponder::class);
            $status = $responder->status($e);

            if (\App\Support\PublicHtmlErrorPage::shouldRender($request, $status)) {
                return \App\Support\PublicHtmlErrorPage::response($request, $status);
            }

            // Only handle API routes
            if ($request->is('api/*')) {
                $allowedOrigins = config('cors.allowed_origins', []);
                $originHeader = $request->headers->get('Origin');
                $origin = '*';

                if ($originHeader && in_array($originHeader, $allowedOrigins, true)) {
                    $origin = $originHeader;
                } elseif (! empty($allowedOrigins)) {
                    $origin = $allowedOrigins[0];
                } elseif (config('app.frontend_url')) {
                    $origin = config('app.frontend_url');
                }

                if ($request->user()) {
                    try {
                        app(SystemOverviewTelemetryService::class)->recordException($request, $e, $status);
                    } catch (\Throwable $telemetryError) {
                        // Telemetry must not replace the actual error response.
                    }
                }

                return $responder->render($e, $request)
                    ->header('Access-Control-Allow-Origin', $origin)
                    ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                    ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-Impersonate-User-Id, X-Trace-Id, X-System-Session-Id, X-System-Current-Route, Idempotency-Key, Content-Range, X-Chunk-SHA256')
                    ->header('Access-Control-Allow-Credentials', 'true');
            }
        });
    })->create();
