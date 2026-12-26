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
$discovery = $child ? (($argv[4] ?? '') === 'discovery') : (($argv[1] ?? '') === '--discovery');
$tmpRoot = realpath(sys_get_temp_dir());
if ($child) {
    $dir = realpath($argv[2] ?? '');
    $phase = $argv[3] ?? '';
    if (! $dir || dirname($dir) !== $tmpRoot || ! str_starts_with(basename($dir), 'fi-crash-')
        || ! in_array($phase, ['link', 'batch', 'finish'], true)) throw new RuntimeException('Invalid isolated test directory.');
} else {
    if ((! $discovery && $argc !== 1) || ($discovery && $argc !== 2) || ! function_exists('proc_open')) throw new RuntimeException('This check requires proc_open.');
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
config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
config()->set('financial_automation.min_quota_free_bytes', 1);
config()->set('financial_automation.quota_report_max_age_seconds', 900);
config()->set('financial_automation.quota_limit_bytes', 1000000);
config()->set('financial_automation.quota_correction_bytes', 0);
config()->set('financial_automation.quota_mysql_connection', 'mysql');
config()->set('financial_automation.quota_mysql_databases', 'fixture');
config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
$app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 1, 'database_bytes' => 0]; }
});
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
    file_put_contents($dir.'/quota.json', json_encode(['status' => 'ok', 'method' => 'home_du_plus_mariadb_estimate', 'used_bytes' => 1, 'home_bytes' => 1, 'database_bytes' => 0, 'correction_bytes' => 0, 'limit_bytes' => 1000000, 'database_connection' => 'mysql', 'databases' => ['fixture'], 'measured_at' => time()], JSON_THROW_ON_ERROR));
    if (Artisan::call('migrate', ['--force' => true]) !== 0) throw new RuntimeException('Isolated migration failed.');
    $company = DB::table('companies')->insertGetId(['corp_code' => '00000001', 'stock_code' => '000001', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
    if ($discovery) {
        $scan = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-01-01', 'window_end' => '2025-01-02', 'detail_type' => 'A003']);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20250101000001', 'discovery_run_id' => $scan, 'company_id' => $company, 'corp_code' => '00000001', 'detail_type' => 'A003', 'report_name' => '분기보고서 (2025.03)', 'received_on' => '2025-01-01', 'year' => 2025, 'report' => '11013', 'status' => 'candidate']);
        $observation = DB::table('financial_fiscal_observations')->insertGetId(['corp_code' => '00000001', 'closing_month' => 12, 'source' => 'dart_company', 'observed_at' => now()]);
        DB::table('financial_fiscal_reviews')->insert(['event_id' => $event, 'status' => 'verified', 'observation_id' => $observation, 'verified_at' => now(), 'period_source' => 'dart_multi_accounts', 'period_start' => '2025-01-01', 'period_end' => '2025-03-31', 'evidence_receipt' => '20250101000001']);
        DB::table('financial_auto_targets')->insert(['company_id' => $company, 'year' => 2025, 'report' => '11013', 'event_id' => $event, 'status' => 'ready']);
    } elseif (Artisan::call('dart:automation-register', ['year' => '2025', 'report' => '11013']) !== 0) throw new RuntimeException('Registration failed.');
    foreach (['link', 'batch'] as $phase) {
        $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, $phase, $discovery ? 'discovery' : 'standard'], $root);
        $process->setTimeout(25);
        $process->start();
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getOutput(), "CHECKPOINT\n") && $process->isRunning() && microtime(true) < $deadline) usleep(50000);
        if (! str_contains($process->getOutput(), "CHECKPOINT\n") || ! $process->isRunning()) throw new RuntimeException('Child did not reach '.$phase.' checkpoint. '.$process->getErrorOutput());
        $process->signal(9);
        $process->wait();
        $process = null;
        $job = DB::table($discovery ? 'financial_auto_targets' : 'financial_automation_jobs')->first();
        if ($phase === 'link' && ($job->run_id !== null || DB::table('financial_sync_runs')->count() !== 0)) throw new RuntimeException('Run creation was not rolled back.');
        if ($phase === 'batch' && (! $job->run_id || DB::table('financial_sync_runs')->where('id', $job->run_id)->value('processed') != 0 || DB::table('financial_sync_failures')->count() !== 0)) throw new RuntimeException('Batch was not rolled back.');
    }
    $runId = $job->run_id;
    $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, 'finish', $discovery ? 'discovery' : 'standard'], $root);
    $process->setTimeout(25);
    $process->mustRun();
    $process = null;
    $job = DB::table($discovery ? 'financial_auto_targets' : 'financial_automation_jobs')->first();
    $run = DB::table('financial_sync_runs')->find($runId);
    if ($job->status !== ($discovery ? 'missing' : 'completed') || $job->run_id != $runId || $run->processed != 1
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
