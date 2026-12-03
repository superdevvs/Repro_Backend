<?php

use App\Models\{Shoot, ShootFile, User};
use App\Services\LightboxAi\EditRequests;
use Illuminate\Support\Facades\{DB, Http, Queue};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('__no_lightbox_test_environment__');
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);
    exit(1);
});
[, $database, $barrier, $worker, $mode, $actor, $shoot, $file] = $argv;
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database,
    'database.connections.sqlite.url' => null, 'database.connections.sqlite.busy_timeout' => 5000,
    'database.connections.sqlite.journal_mode' => null, 'database.connections.sqlite.synchronous' => null,
    'cache.default' => 'array', 'queue.default' => 'sync', 'lightbox-ai.tools.golden-hour.enabled' => true,
    'lightbox-ai.tools.golden-hour.limits.free' => 1, 'services.fal.key' => 'fixture']);
DB::purge('sqlite');
$referenceRoot = $barrier.'-refs-'.$worker;
config(['filesystems.disks.studio_media_enhancements.root' => $referenceRoot]);
foreach (array_keys(\App\Services\LightboxAi\EditRecipes::REFERENCES) as $name) {
    \App\Services\LightboxAi\EditFiles::disk()->put(\App\Services\LightboxAi\EditRecipes::referencePath($name), 'reference fixture');
}
register_shutdown_function(fn () => \Illuminate\Support\Facades\File::deleteDirectory($referenceRoot));
Queue::fake();
Http::preventStrayRequests();
$actor = User::findOrFail($actor);
$shoot = Shoot::findOrFail($shoot);
$file = ShootFile::findOrFail($file);
// Both processes must reach the reservation transaction before the parent releases them.
DB::connection()->beforeStartingTransaction(function () use ($barrier, $worker) {
    touch($barrier.'.'.$worker);
    $deadline = microtime(true) + 30;
    while (! is_file($barrier) && microtime(true) < $deadline) usleep(10000);
    if (! is_file($barrier)) throw new RuntimeException('Timed out waiting for reservation barrier.');
});
try {
    $edit = app(EditRequests::class)->start($actor, $shoot, $file, [
        'tool' => 'golden-hour', 'source_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'variation' => $mode === 'quota',
    ]);
    echo json_encode(['status' => 202, 'id' => $edit->id], JSON_THROW_ON_ERROR);
} catch (HttpExceptionInterface $e) {
    echo json_encode(['status' => $e->getStatusCode()], JSON_THROW_ON_ERROR);
}
