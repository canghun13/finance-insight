<?php

// Isolated Linux integration check; does not read .env or real backups.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$child = ($argv[1] ?? '') === '--child';
$tmp = realpath(sys_get_temp_dir());
if ($child) {
    $dir = realpath($argv[2] ?? '');
    if (! $dir || dirname($dir) !== $tmp || ! str_starts_with(basename($dir), 'fi-backup-crash-')) throw new RuntimeException('Invalid isolated directory.');
} else {
    if ($argc !== 1 || ! function_exists('proc_open')) throw new RuntimeException('proc_open required.');
    $dir = $tmp.'/fi-backup-crash-'.bin2hex(random_bytes(12));
    mkdir($dir, 0700);
    mkdir($dir.'/storage/framework/cache', 0700, true);
    mkdir($dir.'/finance-insight-db-backups', 0700, true);
    touch($dir.'/test.sqlite');
}
$db = $dir.'/test.sqlite';
foreach (['HOME' => $dir, 'APP_ENV' => 'testing', 'APP_URL' => 'http://localhost', 'APP_CONFIG_CACHE' => $dir.'/config.php', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    putenv($key.'='.$value); $_ENV[$key] = $value; $_SERVER[$key] = $value;
}
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($dir);
$app->useStoragePath($dir.'/storage');
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $db || config('database.connections.sqlite.url')) throw new RuntimeException('Unsafe database configuration.');
foreach (['quota_report_path' => $dir.'/quota.json', 'quota_report_max_age_seconds' => 900, 'quota_limit_bytes' => 1000000000, 'quota_correction_bytes' => 0, 'quota_mysql_connection' => 'mysql', 'quota_mysql_databases' => 'fixture', 'min_quota_free_bytes' => 1, 'min_filesystem_free_bytes' => 1, 'max_database_bytes' => PHP_INT_MAX, 'max_memory_bytes' => PHP_INT_MAX] as $key => $value) config()->set('financial_automation.'.$key, $value);
if ($child && ($argv[3] ?? '') === 'expiry') config()->set('financial_automation.quota_report_max_age_seconds', 2);
$app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
});
if ($child) exit(Artisan::call('storage:compress-backup', ['target' => 'shared-financial-export']));

$process = null;
try {
    $path = $dir.'/finance-insight-db-backups/financial-export.json';
    foreach (['parent', 'worker', 'expiry'] as $mode) {
        $file = fopen($path, 'wb');
        for ($i = 0; $i < 16; $i++) fwrite($file, random_bytes(1048576));
        fclose($file);
        $expected = hash_file('sha256', $path);
        $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, $mode], $root);
        $process->setTimeout(30);
        $process->start();
        $pid = $process->getPid();
        $deadline = microtime(true) + 15;
        $worker = 0;
        do {
            $children = @file_get_contents('/proc/'.$pid.'/task/'.$pid.'/children');
            foreach (preg_split('/\s+/', trim((string) $children)) as $candidate) {
                if (ctype_digit($candidate) && str_contains((string) @file_get_contents('/proc/'.$candidate.'/cmdline'), 'compress-backup.py')) $worker = (int) $candidate;
            }
            if ($worker) break;
            usleep(1000);
        } while ($process->isRunning() && microtime(true) < $deadline);
        if (! $worker) throw new RuntimeException('Compression worker not observed.');
        $target = $mode === 'parent' ? $pid : $worker;
        (new Process(['kill', $mode === 'expiry' ? '-STOP' : '-KILL', (string) $target]))->mustRun();
        try { $process->wait(); }
        catch (\Symfony\Component\Process\Exception\ProcessSignaledException $exception) {
            if ($mode !== 'parent') throw $exception;
        }
        if ($mode !== 'parent' && $process->isSuccessful()) throw new RuntimeException('Worker failure was not reported.');
        $process = null;
        $deadline = microtime(true) + 5;
        while (is_dir('/proc/'.$worker) && microtime(true) < $deadline) {
            $status = (string) @file_get_contents('/proc/'.$worker.'/stat');
            if (preg_match('/\) Z /', $status)) break;
            usleep(10000);
        }
        if (is_dir('/proc/'.$worker) && ! preg_match('/\) Z /', (string) @file_get_contents('/proc/'.$worker.'/stat'))) throw new RuntimeException('Worker remained alive.');
        if (! is_file($path) || hash_file('sha256', $path) !== $expected) throw new RuntimeException('Original was not preserved.');
        foreach ([$dir.'/storage/framework/cache/financial-automation.lock', $dir.'/quota.json.lock'] as $lockPath) {
            $lock = fopen($lockPath, 'c');
            if (! flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Lock was not released.');
            flock($lock, LOCK_UN); fclose($lock);
        }
        $retry = new Process([PHP_BINARY, __FILE__, '--child', $dir], $root);
        $retry->setTimeout(60);
        $retry->mustRun();
        if (is_file($path) || ! is_file($path.'.gz')) throw new RuntimeException('Retry failed.');
        $archive = gzopen($path.'.gz', 'rb'); $hash = hash_init('sha256');
        while (! gzeof($archive)) hash_update($hash, gzread($archive, 1048576));
        gzclose($archive);
        if (hash_final($hash) !== $expected) throw new RuntimeException('Restored hash mismatch.');
        unlink($path.'.gz');
        echo 'PASS: '.$mode." interruption, locks released, original preserved, retry verified.\n";
    }
} finally {
    if ($process && $process->isRunning()) $process->stop(0, 9);
    if (realpath($dir) === $dir && dirname($dir) === $tmp && str_starts_with(basename($dir), 'fi-backup-crash-')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        rmdir($dir);
    }
}
