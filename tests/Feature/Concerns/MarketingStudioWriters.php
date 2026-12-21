<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/** Independent SQLite connections with WAL and the real credit ledger schema. */
trait MarketingStudioWriters
{
    private function raceSaves(array $payload): void
    {
        $root = sys_get_temp_dir().'/marketing-studio-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $database = $root.'/database.sqlite';
        $connection = new \PDO('sqlite:'.$database);
        $children = [];
        try {
            $connection->exec('PRAGMA journal_mode=WAL');
            foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL") as $row) {
                $connection->exec($row->sql);
            }
            foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL") as $row) {
                $connection->exec($row->sql);
            }
            foreach (['users', 'listing_studio_subscriptions', 'listing_studio_credit_entries', 'marketing_projects', 'marketing_design_edits'] as $table) {
                foreach (DB::table($table)->get() as $row) {
                    $data = (array) $row;
                    $columns = implode(',', array_map(fn ($key) => '"'.$key.'"', array_keys($data)));
                    $values = implode(',', array_fill(0, count($data), '?'));
                    $connection->prepare("INSERT INTO $table ($columns) VALUES ($values)")->execute(array_values($data));
                }
            }
            $script = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $argv[2].'/database.sqlite',
    'database.connections.sqlite.busy_timeout' => 5000, 'listing-studio.stripe_mode' => 'test',
    'cache.default' => 'array', 'queue.default' => 'sync']);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\Queue::fake();
Illuminate\Support\Facades\Http::preventStrayRequests();
$client = App\Models\User::findOrFail($argv[3]);
$save = json_decode($argv[4], true, 64, JSON_THROW_ON_ERROR);
$projects = app(App\Services\MarketingStudio\StudioProjects::class);
// Resolve the same classes as a warm worker before timing lock contention.
app(App\Services\ListingStudio\ListingStudioCreditReservationService::class)->selection($client);
app(App\Services\MarketingStudio\ProjectMedia::class)->authorize($client, $save['format'], $save['document']);
touch($argv[2].'/'.$argv[5]);
$deadline = microtime(true)+60;
while (!is_file($argv[2].'/release')) {
    if (microtime(true)>$deadline) throw new RuntimeException('Writer never released.');
    usleep(10000);
    clearstatcache();
}
echo $projects->save($client, $save)['receipt_id'];
PHP;
            $payload['document'] = json_encode($payload['document'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            for ($i = 0; $i < 2; $i++) {
                $children[] = $child = new Process([PHP_BINARY, '-r', $script, base_path(), $root,
                    (string) $this->client->id, json_encode($payload, JSON_THROW_ON_ERROR), (string) $i]);
                $child->setTimeout(120);
                $child->start();
            }
            $deadline = microtime(true) + 90;
            while (! is_file($root.'/0') || ! is_file($root.'/1')) {
                if (microtime(true) > $deadline || ! $children[0]->isRunning() || ! $children[1]->isRunning()) {
                    $this->fail('Save workers did not start. '.$children[0]->getErrorOutput().$children[1]->getErrorOutput());
                }
                usleep(10000);
                clearstatcache();
            }
            $connection->beginTransaction();
            $connection->exec('UPDATE users SET updated_at=updated_at');
            touch($root.'/release');
            // Simulate an unrelated job holding the WAL writer beyond the application retry budget.
            usleep(2000000);
            $connection->commit();
            $receipts = [];
            foreach ($children as $child) {
                $child->wait();
                $this->assertSame(0, $child->getExitCode(), $child->getErrorOutput().$child->getOutput());
                $receipts[] = $child->getOutput();
            }
            $this->assertSame($receipts[0], $receipts[1]);
            $this->assertSame($receipts[0], $connection->query('SELECT receipt_id FROM marketing_project_versions')->fetchColumn());
            $this->assertSame(1, (int) $connection->query('SELECT COUNT(*) FROM marketing_project_versions')->fetchColumn());
            $this->assertSame(-100, (int) $connection->query("SELECT SUM(amount_cents) FROM listing_studio_credit_entries WHERE source_type='usage'")->fetchColumn());
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            foreach ($children as $child) {
                if ($child->isRunning()) {
                    $child->stop(1);
                }
            }
            $connection = null;
            File::deleteDirectory($root);
        }
    }
}
