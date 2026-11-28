<?php

declare(strict_types=1);

use App\Models\Crm\CrmContact;
use App\Models\EditorPayout;
use App\Models\Invoice;
use App\Models\Shoot;
use App\Models\User;
use App\Services\EditorPayoutService;
use App\Services\InvoiceReportService;
use App\Services\InvoiceService;
use App\Services\Invoices\PhotographerPayoutReconciliation;
use App\Services\PayoutReportService;
use App\Support\ReportingWeek;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

function requireFinance(bool $condition): void
{
    if (! $condition) {
        throw new RuntimeException('Finance probe precondition failed.');
    }
}

function financePath(string $path, string $root): string
{
    requireFinance(str_starts_with($path, $root.'/') && realpath($path) === $path);
    return $path;
}

function privateFinanceFile(string $path, string $root): string
{
    financePath($path, $root);
    requireFinance(is_file($path) && fileowner($path) === posix_geteuid() && (fileperms($path) & 0077) === 0);
    return $path;
}

function setFinanceEnvironment(array $settings): void
{
    foreach (array_keys(getenv()) as $name) {
        if (! in_array($name, ['PATH', 'HOME', 'LANG', 'LC_ALL', 'TMPDIR'], true)) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }
    foreach ($settings as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}

function financeConnection(array $options, string $workspace, string $project): Connection
{
    $engine = $options['engine'];
    $readonly = $options['phase'] === 'reports';
    $db = $options['database'];
    $storage = $workspace.'/finance-runtime-'.$options['phase'].'-'.$engine;
    requireFinance(mkdir($storage, 0700));
    foreach (['logs', 'framework/cache/data', 'framework/sessions', 'framework/views'] as $subfolder) {
        requireFinance(mkdir($storage.'/'.$subfolder, 0700, true));
    }

    $env = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1',
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_TIMEZONE' => 'UTC', 'TZ' => 'UTC',
        'APP_CONFIG_CACHE' => $storage.'/config.php', 'APP_SERVICES_CACHE' => $storage.'/services.php',
        'APP_PACKAGES_CACHE' => $storage.'/packages.php', 'APP_EVENTS_CACHE' => $storage.'/events.php',
        'APP_ROUTES_CACHE' => $storage.'/routes.php',
        'LOG_CHANNEL' => 'null', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null', 'CLAMAV_SCAN_ON_UPLOAD' => 'false',
        'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'SERVER_MONITOR_ENABLED' => 'false', 'DB_CONNECTION' => $engine,
        'DB_FOREIGN_KEYS' => 'true', 'DB_URL' => '',
    ];
    if ($engine === 'sqlite') {
        $env['DB_DATABASE'] = financePath($db['path'], $workspace);
        requireFinance(is_file($db['path']));
    } else {
        financePath($db['socket'], $workspace);
        requireFinance(filetype($db['socket']) === 'socket'
            && preg_match('/^repro_finance_[a-z0-9_]{1,45}$/D', $db['name']) === 1
            && preg_match('/^[a-z0-9_]{1,32}$/D', $db['username']) === 1
            && $db['username'] !== 'root'
            && preg_match('/^[a-f0-9-]{36}$/D', $db['server_uuid']) === 1);
        $env += [
            'DB_SOCKET' => $db['socket'], 'DB_DATABASE' => $db['name'], 'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'], 'DB_COLLATION' => 'utf8mb4_0900_bin',
            'REPRO_MYSQL_EXPECTED_SERVER_UUID' => $db['server_uuid'],
            // The sealed reporting account cannot acquire a write lock. The write phase uses the real gate.
            'REPRO_MYSQL_WRITER_POLICY' => $readonly ? 'false' : 'true',
        ];
    }
    setFinanceEnvironment($env);
    date_default_timezone_set('UTC');
    chdir($project);

    require $project.'/vendor/autoload.php';
    $app = require $project.'/bootstrap/app.php';
    $app->useStoragePath($storage);
    $app->afterBootstrapping(LoadConfiguration::class, function ($candidate) use ($engine, $readonly): void {
        if ($engine === 'sqlite' && $readonly) {
            $candidate['config']->set('database.connections.sqlite.options', [
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            ]);
        }
        if ($engine === 'mysql') {
            $candidate['config']->set('database.connections.mysql.repro_require_server_identity', true);
        }
    });
    $app->make(Kernel::class)->bootstrap();
    requireFinance($app->environment('testing') && config('database.default') === $engine);

    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    Bus::fake();
    Notification::fake();

    $connection = $app['db']->connection();
    requireFinance($connection->getDriverName() === $engine);
    if ($engine === 'sqlite') {
        if ($readonly) {
            $connection->statement('PRAGMA query_only=ON');
            requireFinance((int) $connection->selectOne('PRAGMA query_only')->query_only === 1);
        }
        $databases = $connection->select('PRAGMA database_list');
        requireFinance(count($databases) === 1 && $databases[0]->name === 'main' && $databases[0]->file === $db['path']);
    } else {
        requireFinance($connection instanceof \App\Database\MySqlConnection && $connection->writerPolicyEnabled() === ! $readonly);
        $identity = $connection->selectOne('SELECT VERSION() AS version, @@server_uuid AS uuid, @@skip_networking AS socket_only, @@socket AS socket, @@event_scheduler AS scheduler, DATABASE() AS schema_name, CURRENT_USER() AS account');
        requireFinance($identity->version === '8.4.13' && $identity->uuid === $db['server_uuid']
            && $identity->socket === $db['socket'] && (int) $identity->socket_only === 1 && $identity->scheduler === 'OFF'
            && $identity->schema_name === $db['name'] && $identity->account === $db['username'].'@localhost');
        $connection->statement("SET SESSION time_zone = '+00:00'");
        $privileges = [];
        $tokenGrant = false;
        foreach ($connection->select('SHOW GRANTS') as $grant) {
            $line = array_values((array) $grant)[0];
            requireFinance(is_string($line) && ! str_contains(strtoupper($line), 'WITH GRANT OPTION'));
            if (str_starts_with($line, 'GRANT USAGE ON *.* TO ')) {
                continue;
            }
            if (! $readonly && str_starts_with($line, 'GRANT SELECT, UPDATE (`id`) ON `repro_mysql_control`.`writer_token` TO ')) {
                $tokenGrant = true;
                continue;
            }
            requireFinance(preg_match('/^GRANT ([A-Z, ]+) ON `([a-z0-9_\\\\]+)`\.\* TO /D', $line, $matches) === 1
                && str_replace('\\_', '_', $matches[2]) === $db['name']);
            array_push($privileges, ...explode(', ', $matches[1]));
        }
        sort($privileges);
        if ($readonly) {
            requireFinance($privileges === ['SELECT']);
            $connection->statement('SET SESSION TRANSACTION READ ONLY');
        } else {
            requireFinance($tokenGrant && in_array('SELECT', $privileges, true)
                && in_array('INSERT', $privileges, true) && in_array('UPDATE', $privileges, true)
                && ! array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']));
        }
    }
    return $connection;
}

/** Convert existing application money outputs to signed integer cents. */
function cents(mixed $value): ?int
{
    if ($value === null) {
        return null;
    }
    requireFinance(is_numeric($value) && is_finite((float) $value) && abs((float) $value) < 1000000000000);
    return (int) round((float) $value * 100, 0, PHP_ROUND_HALF_UP);
}

function financeInteger(mixed $value): ?int
{
    if ($value === null) {
        return null;
    }
    requireFinance(is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1));
    return (int) $value;
}

function financeDate(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    return Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function financeCanonical(mixed $value): mixed
{
    if (! is_array($value)) {
        requireFinance(! is_object($value) && ! is_resource($value));
        return $value;
    }
    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }
    foreach ($value as &$item) {
        $item = financeCanonical($item);
    }
    return $value;
}

function financeJson(mixed $value): string
{
    return json_encode(financeCanonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/** Fingerprint a set of records with multiplicity, independent of database order. */
function financeFingerprint(iterable $records, string $key): array
{
    $rows = [];
    foreach ($records as $record) {
        $rows[] = hash_hmac('sha256', financeJson($record), $key);
    }
    sort($rows, SORT_STRING);
    return ['count' => count($rows), 'sha256' => hash_hmac('sha256', implode("\n", $rows), $key)];
}

function crmLinkedContacts(string $key): array
{
    $contacts = CrmContact::unscopedForSystem()->whereNotNull('client_user_id')
        ->select(['id', 'client_user_id', 'assigned_rep_id', 'company_id', 'lead_source', 'stage',
            'segment', 'client_type', 'first_shoot_date', 'needs_review', 'review_reasons'])->lazyById(200);

    return financeFingerprint($contacts->map(fn (CrmContact $contact) => [
        'contact_id' => financeInteger($contact->id),
        'client_user_id' => $contact->client_user_id,
        'assigned_rep_id' => $contact->assigned_rep_id,
        'company_id' => $contact->company_id,
        'lead_source' => $contact->lead_source,
        'stage' => $contact->stage,
        'segment' => $contact->segment,
        'client_type' => $contact->client_type,
        'first_shoot_date' => $contact->first_shoot_date?->toDateString(),
        'needs_review' => $contact->needs_review,
        'review_reasons' => $contact->review_reasons,
    ]), $key);
}

function crmClientImportDryRun(string $key, string &$step): array
{
    $step = 'crm_import_linked_contacts_before';
    $before = crmLinkedContacts($key);
    $step = 'crm_import_dry_run';
    $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
    requireFinance(app(Kernel::class)->call('crm:import-clients', ['--dry-run' => true], $output) === 0);

    $lines = preg_split('/\R/', trim($output->fetch()), -1, PREG_SPLIT_NO_EMPTY);
    requireFinance(array_pop($lines) === 'Dry run: nothing was saved.');
    $rows = [];
    foreach ($lines as $line) {
        if (preg_match('/^\+(?:-+\+)+$/D', $line) === 1) {
            continue;
        }
        requireFinance(str_starts_with($line, '|') && str_ends_with($line, '|'));
        $rows[] = array_map('trim', explode('|', substr($line, 1, -1)));
    }
    $headers = ['clients', 'skipped_existing', 'linked', 'created', 'client_pool', 'booked', 'no_shoots', 'unassigned', 'invalid_rep', 'flagged'];
    requireFinance(count($rows) === 2 && $rows[0] === $headers && count($rows[1]) === count($headers));
    $values = [];
    foreach ($rows[1] as $value) {
        requireFinance(preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) === 1 && (string) (int) $value === $value);
        $values[] = (int) $value;
    }
    $counts = array_combine($headers, $values);
    $classified = $counts['client_pool'] + $counts['booked'] + $counts['no_shoots'];
    requireFinance($counts['clients'] === $counts['skipped_existing'] + $classified
        && $counts['linked'] === 0 && $counts['created'] === 0 && $counts['flagged'] === 0
        && $counts['invalid_rep'] <= $counts['unassigned'] && $counts['unassigned'] <= $classified);

    $step = 'crm_import_linked_contacts_after';
    requireFinance(crmLinkedContacts($key) === $before);

    return ['counters' => $counts, 'existing_linked_contacts' => $before];
}

function financeMoneyFields(array $row, array $keys): array
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $row)) {
            $row[$key] = cents($row[$key]);
        }
    }
    return $row;
}

function financeRecipients(iterable $rows): iterable
{
    foreach ($rows as $row) {
        $row = financeMoneyFields($row, [
            'gross_total', 'average_value', 'commission_total', 'compensation_total', 'payout_total',
            'pending_total', 'unallocated_total', 'total_earned', 'unpaid_amount', 'paid_amount',
        ]);
        foreach (['id', 'shoot_count', 'service_count', 'pending_count', 'unallocated_count', 'late_count'] as $integer) {
            if (isset($row[$integer])) {
                $row[$integer] = financeInteger($row[$integer]);
            }
        }
        if (isset($row['editor']['id'])) {
            $row['editor']['id'] = financeInteger($row['editor']['id']);
        }
        foreach (['pending_lines', 'invoice_lines'] as $collection) {
            if (isset($row[$collection])) {
                $row[$collection] = array_map(function (array $line): array {
                    if (isset($line['shoot_id'])) {
                        $line['shoot_id'] = financeInteger($line['shoot_id']);
                    }
                    return financeMoneyFields($line, ['amount']);
                }, $row[$collection]);
                usort($row[$collection], fn (array $left, array $right) => financeJson($left) <=> financeJson($right));
            }
        }
        if (isset($row['invoice_ids'])) {
            $row['invoice_ids'] = array_map('financeInteger', $row['invoice_ids']);
            sort($row['invoice_ids'], SORT_NUMERIC);
        }
        yield $row;
    }
}

function financeReports(Carbon $anchor, string $key, string &$step): array
{
    $invoices = app(InvoiceReportService::class);
    $payouts = app(PayoutReportService::class);
    $editor = app(EditorPayoutService::class);
    [$lastWeek] = ReportingWeek::lastCompleted($anchor);
    $weekly = [];
    for ($index = 7; $index >= 0; --$index) {
        $start = $lastWeek->copy()->subWeeks($index);
        $end = $start->copy()->addDays(6)->endOfDay();
        $step = 'weekly_invoice_summary';
        Carbon::setTestNow($start->copy()->addDays(6)->setTime(12, 0));
        $report = $invoices->summary('week');
        Carbon::setTestNow($anchor);
        $summary = ['summary' => financeMoneyFields($report['summary'], ['total_invoiced', 'total_paid', 'total_outstanding']),
            'breakdown' => array_map(fn (array $row) => financeMoneyFields($row, ['total_invoiced', 'total_paid', 'total_outstanding']), $report['breakdown'])];
        $step = 'weekly_photographer_report';
        $photographers = financeFingerprint(financeRecipients($payouts->buildPhotographerSummaries($start, $end)), $key);
        $step = 'weekly_sales_report';
        $reps = financeFingerprint(financeRecipients($payouts->buildSalesRepSummaries($start, $end)), $key);
        $step = 'weekly_editor_report';
        $editors = $editor->getAdminEarnings(['start' => $start->toDateString(), 'end' => $end->toDateString()], false);
        $step = 'weekly_reshoot_report';
        $complimentary = financeMoneyFields($payouts->buildComplimentaryReshootSummary($start, $end), [
            'nominal_value_comped', 'photographer_compensation', 'sales_rep_compensation',
            'actual_editor_cost', 'total_company_comp_cost', 'revenue', 'cash_collected', 'accounts_receivable', 'margin',
        ]);
        $weekly[$start->toDateString()] = [
            'invoice_summary' => financeFingerprint([$summary], $key),
            'photographer_summaries' => $photographers,
            'sales_rep_summaries' => $reps,
            'editor_summaries' => financeFingerprint(financeRecipients($editors['data']), $key),
            'editor_totals' => financeFingerprint([
                financeMoneyFields($editors['summary'], ['total_earned', 'unpaid_amount', 'paid_amount']),
            ], $key),
            'complimentary_summary' => financeFingerprint([$complimentary], $key),
        ];
    }
    $step = 'past_due_invoice_report';
    $pastDue = [];
    foreach ($invoices->pastDue() as $row) {
        $row['id'] = financeInteger($row['id']);
        if (isset($row['client']['id'])) {
            $row['client']['id'] = financeInteger($row['client']['id']);
        }
        $pastDue[] = financeMoneyFields($row, ['total', 'total_paid', 'balance_due']);
    }
    $step = 'last_completed_reconciliation';
    [$start, $end] = ReportingWeek::lastCompleted($anchor);
    $reconciliation = [];
    foreach (app(PhotographerPayoutReconciliation::class)->rows($start, $end) as $row) {
        $reconciliation[] = [
            'work' => $row['work_key'], 'shoot' => financeInteger($row['shoot_id']),
            'service' => financeInteger($row['service_id']), 'line' => financeInteger($row['shoot_service_id']),
            'recipient' => financeInteger($row['resolved_photographer_id']), 'payout' => cents($row['photographer_pay']),
            'owner' => financeInteger($row['owner_invoice_id']), 'eligible' => (bool) $row['eligible'],
            'late' => (bool) $row['late_work'], 'scheduled' => financeDate($row['scheduled_date']),
            'completed' => financeDate($row['completed_date']), 'pending' => $row['pending_reason'],
        ];
    }
    return ['weeks' => $weekly, 'past_due' => financeFingerprint($pastDue, $key),
        'last_completed_photographer_reconciliation' => financeFingerprint($reconciliation, $key),
        'crm_client_import_dry_run' => crmClientImportDryRun($key, $step)];
}

function financeInvoiceProjection(Invoice $invoice, string $key): array
{
    $invoice->refresh()->load('items');
    $lines = [];
    foreach ($invoice->items as $item) {
        $meta = $item->meta ?? [];
        $lines[] = [
            'shoot' => financeInteger($item->shoot_id), 'compensation' => financeInteger($item->shoot_compensation_id),
            'line' => financeInteger(data_get($meta, 'shoot_service_id')), 'type' => $item->type,
            'description' => $item->description, 'quantity' => (string) $item->quantity,
            'unit' => cents($item->unit_amount), 'total' => cents($item->total_amount), 'recorded_at' => financeDate($item->recorded_at),
            'work_key' => data_get($meta, 'work_key'), 'late_work' => (bool) data_get($meta, 'late_work', false),
        ];
    }
    return [
        'number' => $invoice->invoice_number, 'role' => $invoice->role, 'document' => $invoice->document_type,
        'user' => financeInteger($invoice->user_id), 'client' => financeInteger($invoice->client_id),
        'photographer' => financeInteger($invoice->photographer_id), 'rep' => financeInteger($invoice->sales_rep_id),
        'shoot' => financeInteger($invoice->shoot_id), 'status' => $invoice->status, 'approval' => $invoice->approval_status,
        'sent' => $invoice->is_sent, 'is_paid' => $invoice->is_paid, 'paid_at' => financeDate($invoice->paid_at),
        'payment_required' => $invoice->payment_required, 'payout_revision' => $invoice->payout_revision,
        'bill_start' => financeDate($invoice->billing_period_start), 'bill_end' => financeDate($invoice->billing_period_end),
        'period_start' => financeDate($invoice->period_start), 'period_end' => financeDate($invoice->period_end),
        'date' => financeDate($invoice->issue_date), 'due' => financeDate($invoice->due_date),
        'total' => cents($invoice->total), 'total_amount' => cents($invoice->total_amount),
        'tax' => cents($invoice->tax), 'subtotal' => cents($invoice->subtotal), 'paid' => cents($invoice->amount_paid),
        'items' => financeFingerprint($lines, $key),
    ];
}

function financeWrites(Carbon $anchor, Connection $connection, string $key, string &$step): array
{
    [$start, $end] = ReportingWeek::lastCompleted($anchor);
    $invoiceService = app(InvoiceService::class);
    $editor = app(EditorPayoutService::class);
    $step = 'eligible_client_sample';
    $clients = Shoot::query()->whereNotNull('client_id')->whereBetween('scheduled_date', [
        $start->toDateTimeString(), $end->toDateTimeString(),
    ])->excludeHistoricalImportsFromNewBilling()->whereHas('client')
        ->where(fn ($query) => $query->whereNull('shoot_type')->orWhere('shoot_type', '!=', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT))
        ->select('client_id')->distinct()->orderBy('client_id')->limit(6)->pluck('client_id');
    $step = 'weekly_payout_invoice_generation';
    $generated = $invoiceService->generateForLastCompletedWeek(false);
    $step = 'client_invoice_generation';
    $clientInvoices = [];
    foreach ($clients as $clientId) {
        $user = User::findOrFail($clientId);
        $clientInvoices[] = $invoiceService->generateInvoice($user, Invoice::ROLE_CLIENT, $start, $end);
    }
    $step = 'editor_payout_synchronization';
    $editor->syncPayouts($start, $end);
    $editorRows = [];
    foreach (EditorPayout::query()->whereDoesntHave('shoot', fn ($query) => $query->where('shoot_type', Shoot::SHOOT_TYPE_INTERNAL_TEST))
        ->whereBetween('completed_at', [$start, $end])->cursor() as $payout) {
        $editorRows[] = [
            'editor' => financeInteger($payout->editor_id), 'shoot' => financeInteger($payout->shoot_id),
            'service' => financeInteger($payout->service_id), 'line' => financeInteger($payout->shoot_service_id),
            'removed' => financeInteger($payout->removed_shoot_service_id), 'quantity' => financeInteger($payout->quantity_snapshot),
            'rate' => cents($payout->rate_snapshot), 'amount' => cents($payout->payout_amount),
            'completed_at' => financeDate($payout->completed_at), 'paid' => (bool) $payout->is_paid,
            'paid_at' => financeDate($payout->paid_at), 'paid_by' => financeInteger($payout->paid_by),
        ];
    }
    $step = 'payout_allocation_verification';
    $invoiceIndex = $generated->keyBy('id');
    $allocations = [];
    foreach ($connection->table('payout_work_allocations')->whereIn('invoice_id', $invoiceIndex->keys()->all())->get() as $allocation) {
        $value = (array) $allocation;
        $invoice = $invoiceIndex->get($allocation->invoice_id);
        requireFinance($invoice instanceof Invoice);
        $allocations[] = array_intersect_key($value, array_flip(['role', 'work_key', 'source_work_key'])) + [
            'recipient' => financeInteger($allocation->recipient_id), 'invoice_number' => $invoice->invoice_number,
            'shoot' => financeInteger($value['shoot_id'] ?? null), 'line' => financeInteger($value['shoot_service_id'] ?? null),
        ];
    }
    return [
        'week' => $start->toDateString(),
        'weekly_payout_invoices' => financeFingerprint($generated->map(fn (Invoice $invoice) => financeInvoiceProjection($invoice, $key)), $key),
        'client_invoices' => financeFingerprint(array_map(fn (Invoice $invoice) => financeInvoiceProjection($invoice, $key), $clientInvoices), $key),
        'payout_work_allocations' => financeFingerprint($allocations, $key),
        'editor_payout_rows' => financeFingerprint($editorRows, $key),
    ];
}

$step = 'preflight';
ob_start();
try {
    requireFinance(PHP_SAPI === 'cli' && $argc === 2 && posix_geteuid() > 0 && is_file($argv[1])
        && realpath($argv[1]) === $argv[1] && fileowner($argv[1]) === posix_geteuid() && (fileperms($argv[1]) & 0077) === 0);
    $options = json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
    $workspace = $options['sandbox_root'];
    requireFinance($workspace !== '/' && realpath($workspace) === $workspace && is_dir($workspace));
    privateFinanceFile($argv[1], $workspace);
    $project = financePath($options['project_root'], $workspace);
    requireFinance(is_dir($project) && is_file($project.'/vendor/autoload.php') && is_file($project.'/bootstrap/app.php'));
    foreach (glob($project.'/.env*') as $file) {
        requireFinance(basename($file) === '.env.example');
    }
    requireFinance(! file_exists($project.'/bootstrap/cache/config.php')
        && in_array($options['phase'], ['reports', 'writes'], true)
        && in_array($options['engine'], ['sqlite', 'mysql'], true));
    $currentNamespace = readlink('/proc/self/ns/net');
    requireFinance(is_string($currentNamespace) && preg_match('/^net:\[[0-9]+\]$/D', $currentNamespace) === 1
        && preg_match('/^net:\[[0-9]+\]$/D', $options['baseline_net']) === 1
        && $currentNamespace !== $options['baseline_net']);
    if (is_readable('/proc/net/route')) {
        requireFinance(count(file('/proc/net/route', FILE_IGNORE_NEW_LINES)) === 1);
    }
    $key = file_get_contents(privateFinanceFile($options['digest_key_file'], $workspace));
    requireFinance(strlen($key) === 32 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $options['as_of_utc']) === 1);
    $step = 'isolated_application_boot';
    $connection = financeConnection($options, $workspace, $project);
    $anchor = Carbon::parse($options['as_of_utc'], 'UTC');
    requireFinance($anchor->format('Y-m-d\TH:i:s\Z') === $options['as_of_utc']);
    Carbon::setTestNow($anchor);
    if ($options['phase'] === 'reports') {
        $connection->beginTransaction();
        try {
            $result = financeReports($anchor, $key, $step);
        } finally {
            $connection->rollBack();
        }
    } else {
        $result = financeWrites($anchor, $connection, $key, $step);
    }
    ob_end_clean();
    echo financeJson(['result' => 'completed', 'phase' => $options['phase'], 'as_of_utc' => $options['as_of_utc'],
        'values' => $result]).PHP_EOL;
} catch (Throwable $error) {
    ob_end_clean();
    $failure = ['result' => 'refused', 'step' => $step, 'exception_type' => get_class($error)];
    if (preg_match('/^[0-9A-Z]{5}$/D', (string) $error->getCode()) === 1) {
        $failure['sqlstate'] = (string) $error->getCode();
    }
    echo financeJson($failure).PHP_EOL;
    exit(1);
}
