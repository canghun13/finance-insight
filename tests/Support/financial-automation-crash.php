<?php

// Standalone integration check. It creates its own SQLite database and storage
// under the system temporary directory; it never reads the project's .env.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$child = ($argv[1] ?? '') === '--child';
$tmpRoot = realpath(sys_get_temp_dir());
if ($child) {
    $dir = realpath($argv[2] ?? '');
    $phase = $argv[3] ?? '';
    if (! $dir || dirname($dir) !== $tmpRoot || ! str_starts_with(basename($dir), 'fi-crash-')
        || ! in_array($phase, ['link', 'batch', 'finish'], true)) throw new RuntimeException('Invalid isolated test directory.');
} else {
    if ($argc !== 1 || ! function_exists('proc_open')) throw new RuntimeException('This check requires proc_open.');
    $dir = $tmpRoot.'/fi-crash-'.bin2hex(random_bytes(12));
    if (! mkdir($dir, 0700) || realpath($dir) !== $dir) throw new RuntimeException('Cannot create isolated test directory.');
    mkdir($dir.'/storage/framework/cache', 0700, true);
    touch($dir.'/test.sqlite');
}

$db = $dir.'/test.sqlite';
foreach (['APP_ENV' => 'testing', 'APP_URL' => 'http://localhost', 'APP_CONFIG_CACHE' => $dir.'/config.php',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '', 'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    putenv($key.'='.$value); $_ENV[$key] = $value; $_SERVER[$key] = $value;
}
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($dir);
$app->useStoragePath($dir.'/storage');
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $db
    || config('database.connections.sqlite.url') || realpath($db) !== $db || ! app()->environment('testing')) {
    throw new RuntimeException('Refusing to use a non-isolated database.');
}
config()->set('services.dart.key', 'fixture');
config()->set('financial_automation.enabled', true);
config()->set('financial_automation.quota_report_path', $dir.'/quota.json');
config()->set('financial_automation.min_filesystem_free_bytes', 1);
config()->set('financial_automation.min_quota_free_bytes', 1);
config()->set('financial_automation.quota_report_max_age_seconds', 900);
config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
Http::preventStrayRequests();
Http::fake(fn () => Http::response(['status' => '013']));

if ($child) {
    if ($phase !== 'finish') {
        DB::listen(function ($query) use ($phase) {
            $sql = strtolower($query->sql);
            $needle = $phase === 'link' ? 'insert into "financial_sync_runs"' : 'insert into "financial_sync_failures"';
            if (str_contains($sql, $needle)) {
                echo "CHECKPOINT\n"; flush();
                sleep(60);
                throw new RuntimeException('Parent did not terminate the isolated child.');
            }
        });
    }
    exit(Artisan::call('dart:automation-run'));
}

$process = null;
try {
    file_put_contents($dir.'/quota.json', json_encode(['used_bytes' => 1, 'limit_bytes' => 1000000, 'measured_at' => time()], JSON_THROW_ON_ERROR));
    if (Artisan::call('migrate', ['--force' => true]) !== 0) throw new RuntimeException('Isolated migration failed.');
    DB::table('companies')->insert(['corp_code' => '00000001', 'stock_code' => '000001', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true]);
    if (Artisan::call('dart:automation-register', ['year' => '2025', 'report' => '11013']) !== 0) throw new RuntimeException('Registration failed.');
    foreach (['link', 'batch'] as $phase) {
        $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, $phase], $root);
        $process->setTimeout(25);
        $process->start();
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getOutput(), "CHECKPOINT\n") && $process->isRunning() && microtime(true) < $deadline) usleep(50000);
        if (! str_contains($process->getOutput(), "CHECKPOINT\n") || ! $process->isRunning()) throw new RuntimeException('Child did not reach '.$phase.' checkpoint. '.$process->getErrorOutput());
        $process->signal(9);
        $process->wait();
        $process = null;
        $job = DB::table('financial_automation_jobs')->first();
        if ($phase === 'link' && ($job->run_id !== null || DB::table('financial_sync_runs')->count() !== 0)) throw new RuntimeException('Run creation was not rolled back.');
        if ($phase === 'batch' && (! $job->run_id || DB::table('financial_sync_runs')->where('id', $job->run_id)->value('processed') != 0 || DB::table('financial_sync_failures')->count() !== 0)) throw new RuntimeException('Batch was not rolled back.');
    }
    $runId = $job->run_id;
    $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, 'finish'], $root);
    $process->setTimeout(25);
    $process->mustRun();
    $process = null;
    $job = DB::table('financial_automation_jobs')->first();
    $run = DB::table('financial_sync_runs')->find($runId);
    if ($job->status !== 'completed' || $job->run_id != $runId || $run->processed != 1
        || $run->status !== 'completed' || DB::table('financial_sync_runs')->count() !== 1
        || DB::table('financial_sync_failures')->count() !== 2) throw new RuntimeException('Recovery failed.');
    echo "PASS: two SIGKILL checkpoints rolled back; same run resumed once.\n";
} finally {
    if ($process && $process->isRunning()) $process->stop(0, 9);
    DB::disconnect();
    if (realpath($dir) === $dir && dirname($dir) === $tmpRoot && str_starts_with(basename($dir), 'fi-crash-')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}
