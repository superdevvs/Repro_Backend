<?php
declare(strict_types=1);

use App\Models\Recruiting\RecruitApplicantFile;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ApplicantProbeRefusal extends RuntimeException {}

function check(bool $value, string $reason): void
{
    if (! $value) {
        throw new ApplicantProbeRefusal($reason);
    }
}

function privateFile(string $path, int $limit): string
{
    check(realpath($path) === $path && is_file($path), 'private-input-required');
    $info = stat($path);
    check(($info['mode'] & 0077) === 0 && $info['nlink'] === 1 && $info['size'] <= $limit, 'private-input-required');
    $bytes = file_get_contents($path);
    check(is_string($bytes) && strlen($bytes) === $info['size'], 'private-input-unreadable');
    return $bytes;
}

function checkedTarget(PDO $pdo, string $uuid, string $socket): void
{
    $row = $pdo->query('SELECT DATABASE(), CURRENT_USER(), @@server_uuid, @@socket, VERSION(), '
        .'@@GLOBAL.skip_networking, @@GLOBAL.read_only, @@GLOBAL.super_read_only, CURRENT_ROLE()')->fetch(PDO::FETCH_NUM);
    check(array_map('strval', $row) === ['repro_nightly_data', 'repro_compare@localhost', $uuid, $socket, '8.4.13',
        '1', '1', '1', 'NONE'], 'sealed-nightly-target-required');
    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    sort($grants);
    $literal = $pdo->query('SELECT @@partial_revokes')->fetchColumn() ? 'repro_nightly_data' : 'repro\\_nightly\\_data';
    $principal = '`repro_compare`@`localhost`';
    check($grants === ['GRANT SELECT ON `'.$literal.'`.* TO '.$principal,
        'GRANT USAGE ON *.* TO '.$principal], 'select-only-target-required');
}

function download(Kernel $kernel, User $viewer, int $fileId, bool $allowed): ?array
{
    // Inject only the signed-in principal. Normal binding, enabled flags and permission middleware still run.
    $request = Request::create('/api/crm/recruiting/files/'.$fileId, 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
    app()->instance('request', $request);
    Cache::store('array')->flush();
    Auth::forgetGuards();
    Auth::shouldUse('sanctum');
    Auth::guard('sanctum')->setUser($viewer);
    $response = $kernel->handle($request);
    if (! $allowed) {
        check($response->getStatusCode() === 403 && $response instanceof \Illuminate\Http\JsonResponse,
            'document-denial-required');
        $error = $response->getData(true);
        check(($error['resource'] ?? null) === 'crm-recruiting' && ($error['action'] ?? null) === 'documents',
            'document-permission-denial-required');
        return null;
    }
    check($response->getStatusCode() === 200 && $response instanceof StreamedResponse
        && $response->headers->hasCacheControlDirective('private') && $response->headers->hasCacheControlDirective('no-store'),
        'private-document-download-required');
    $hash = hash_init('sha256');
    $size = 0;
    ob_start(static function (string $chunk) use ($hash, &$size): string {
        hash_update($hash, $chunk);
        $size += strlen($chunk);
        return '';
    }, 65536);
    try {
        $response->sendContent();
    } finally {
        ob_end_flush();
    }
    return [$size, hash_final($hash)];
}

$phase = 'input';
try {
    check(PHP_OS_FAMILY === 'Linux' && PHP_SAPI === 'cli', 'linux-cli-required');
    check(array_values(array_diff(scandir('/sys/class/net'), ['.', '..'])) === ['lo'], 'offline-namespace-required');
    $input = getopt('', ['credentials:', 'expected-server-uuid:', 'private-root:', 'key-file:', 'allow-user-id:', 'deny-user-id:', 'composer-lock-sha256:']);
    check(count($input) === 7 && count($argv) === 8, 'runtime-inputs-required');
    $uuid = $input['expected-server-uuid'];
    check(is_string($uuid) && preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $uuid) === 1, 'invalid-uuid');
    $root = dirname(__DIR__, 2);
    $disk = $input['private-root'];
    $work = dirname($input['credentials']);
    $runtimeParent = dirname($root);
    check(dirname($runtimeParent) === $work && preg_match('/\Aapplicant-release-[a-z0-9_]+\z/', basename($runtimeParent)) === 1
        && basename($root) === 'app' && realpath($root) === $root && (fileperms($runtimeParent) & 0077) === 0
        && preg_match('/\A[a-f0-9]{64}\z/', $input['composer-lock-sha256']) === 1
        && hash_equals($input['composer-lock-sha256'], hash_file('sha256', $root.'/composer.lock')), 'reviewed-private-runtime-required');
    check(realpath($disk) === $disk && is_dir($disk) && (fileperms($disk) & 0007) === 0
        && realpath($work) === $work && (fileperms($work) & 0077) === 0
        && ! str_starts_with($root.'/', '/var/www/') && ! is_file($root.'/.env'), 'isolated-paths-required');
    $key = privateFile($input['key-file'], 32);
    check(strlen($key) === 32, 'private-key-required');
    $account = json_decode(privateFile($input['credentials'], 4096), true, flags: JSON_THROW_ON_ERROR);
    $socket = $work.'/mysql.sock';
    check(($account['unix_socket'] ?? null) === $socket && ($account['user'] ?? null) === 'repro_compare'
        && is_string($account['password'] ?? null) && filetype($socket) === 'socket', 'explicit-nightly-socket-required');
    $ids = [];
    foreach (['allow-user-id', 'deny-user-id'] as $field) {
        $id = filter_var($input[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        check(is_int($id), 'reviewed-viewer-required');
        $ids[] = $id;
    }
    check($ids[0] !== $ids[1], 'distinct-viewers-required');
    $phase = 'target';
    $pdo = new PDO('mysql:unix_socket='.$socket.';dbname=repro_nightly_data', 'repro_compare', $account['password'],
        [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    checkedTarget($pdo, $uuid, $socket);
    $pdo = null;
    $phase = 'application';
    umask(0077);
    $runtime = $work.'/applicant-runtime-'.bin2hex(random_bytes(6));
    check(mkdir($runtime, 0700), 'private-runtime-required');
    foreach (['storage/logs', 'storage/framework/views', 'storage/framework/sessions'] as $folder) {
        check(mkdir($runtime.'/'.$folder, 0700, true), 'private-runtime-required');
    }
    foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $runtime.'/config.php',
        'APP_SERVICES_CACHE' => $runtime.'/services.php', 'APP_PACKAGES_CACHE' => $runtime.'/packages.php',
        'APP_EVENTS_CACHE' => $runtime.'/events.php', 'APP_ROUTES_CACHE' => $runtime.'/routes.php'] as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->useEnvironmentPath($runtime)->loadEnvironmentFrom('.env.unused');
    $app->useStoragePath($runtime.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($uuid, $account, $socket, $disk): void {
        $app['config']->set([
            'app.env' => 'testing', 'app.debug' => false, 'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'mysql', 'database.connections' => ['mysql' => ['driver' => 'mysql',
                'database' => 'repro_nightly_data', 'username' => 'repro_compare', 'password' => $account['password'],
                'unix_socket' => $socket, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_bin', 'prefix' => '',
                'strict' => true, 'repro_require_server_identity' => true, 'repro_expected_server_uuid' => $uuid]],
            'database.redis' => [], 'services' => [], 'server-monitor.enabled' => false,
            'crm.enabled' => true, 'cache.default' => 'array', 'session.driver' => 'array',
            'filesystems.default' => 'local', 'filesystems.disks' => ['local' => ['driver' => 'local', 'root' => $disk, 'throw' => true]],
            'mail.default' => 'array', 'queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null'],
            'broadcasting.default' => 'null', 'logging.default' => 'null',
        ]);
    });
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    Http::preventStrayRequests();
    checkedTarget(DB::connection()->getPdo(), $uuid, $socket);
    [$allow, $deny] = array_map(static fn (int $id): User => User::query()->findOrFail($id), $ids);
    check($allow->isAccountEligibleForAuthentication() && $deny->isAccountEligibleForAuthentication(), 'active-viewers-required');
    $phase = 'download';
    $digest = hash_init('sha256', HASH_HMAC, $key);
    hash_update($digest, "repro.crm.applicant-files.download.v1\n");
    $count = $total = 0;
    foreach (RecruitApplicantFile::query()->select('id')->lazyById(100) as $file) {
        $id = (int) $file->getKey();
        download($kernel, $deny, $id, false);
        [$size, $sha] = download($kernel, $allow, $id, true);
        hash_update($digest, $id.':'.$size.':'.$sha."\n");
        $count++;
        $total += $size;
    }
    checkedTarget(DB::connection()->getPdo(), $uuid, $socket);
    check($count > 0, 'populated-inventory-required');
    echo json_encode(['result' => 'applicant-downloads-verified', 'server_uuid' => $uuid, 'files' => $count,
        'allowed' => $count, 'denied' => $count, 'bytes_verified' => $total, 'content_hmac_sha256' => hash_final($digest)],
        JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    // A framework or I/O exception may contain customer data, credentials or paths.
    $reason = $e instanceof ApplicantProbeRefusal ? $e->getMessage() : 'application-or-input-refused';
    echo json_encode(['result' => 'refused', 'phase' => $phase, 'reason' => $reason]).PHP_EOL;
    exit(1);
}
