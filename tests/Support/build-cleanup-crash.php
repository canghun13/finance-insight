<?php

// Standalone test: isolated project, fake storage report, isolated SQLite.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$child = ($argv[1] ?? '') === '--child';
$tmp = realpath(sys_get_temp_dir());
if ($child) {
    $dir = realpath($argv[2] ?? '');
    if (! $dir || dirname($dir) !== $tmp || ! str_starts_with(basename($dir), 'fi-cleanup-')) throw new RuntimeException('Invalid isolated directory.');
} else {
    $dir = $tmp.'/fi-cleanup-'.bin2hex(random_bytes(12));
    mkdir($dir, 0700); mkdir($dir.'/storage/framework/cache', 0700, true);
    touch($dir.'/test.sqlite');
}
foreach (['APP_ENV' => 'testing', 'APP_URL' => 'http://localhost', 'APP_CONFIG_CACHE' => $dir.'/config.php', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dir.'/test.sqlite', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    putenv($key.'='.$value); $_ENV[$key] = $value; $_SERVER[$key] = $value;
}
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($dir); $app->useStoragePath($dir.'/storage'); $app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $dir.'/test.sqlite' || config('database.connections.sqlite.url')) throw new RuntimeException('Unsafe database configuration.');
foreach (['quota_report_path' => $dir.'/quota.json', 'quota_report_max_age_seconds' => 900, 'quota_limit_bytes' => 1000000000, 'quota_correction_bytes' => 0, 'quota_mysql_connection' => 'mysql', 'quota_mysql_databases' => 'fixture', 'min_quota_free_bytes' => 1, 'min_filesystem_free_bytes' => 1, 'max_database_bytes' => PHP_INT_MAX, 'max_memory_bytes' => PHP_INT_MAX] as $key => $value) config()->set('financial_automation.'.$key, $value);
$app->instance(\App\Services\BuildCleanupContext::class, new class($dir) extends \App\Services\BuildCleanupContext {
    public function __construct(private string $dir) {}
    public function project(): string { return $this->dir; }
});
$app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
});
if ($child) {
    if (in_array($argv[3] ?? '', ['before', 'after'], true)) {
        $app->instance(\App\Services\BuildCleanupAudit::class, new class($argv[3]) extends \App\Services\BuildCleanupAudit {
            public function __construct(private string $phase) {}
            public function write(array $record): void {
                if ($this->phase === 'after' && ($record['attempts'][0]['state'] ?? null) === 'removed') { echo "CHECKPOINT\n"; flush(); sleep(30); }
                parent::write($record);
                if ($this->phase === 'before' && ($record['attempts'][0]['state'] ?? null) === 'pending') { echo "CHECKPOINT\n"; flush(); sleep(30); }
            }
        });
    }
    exit(Artisan::call('build:cleanup', ['--apply' => true]));
}
$process = null;
try {
    (new Process(['node', $root.'/tests/Support/build-cleanup-fixture.mjs', $dir], $root))->mustRun();
    $asset = $dir.'/public/build/assets/a.js'; $expected = hash_file('sha256', $asset);
    foreach (['before', 'after'] as $phase) {
    if ($phase === 'after') file_put_contents($asset, 'data-build-recovery-version:a');
    $process = new Process([PHP_BINARY, __FILE__, '--child', $dir, $phase], $root);
    $process->setTimeout(40); $process->start();
    $deadline = microtime(true) + 30;
    while (! str_contains($process->getOutput(), "CHECKPOINT\n") && $process->isRunning() && microtime(true) < $deadline) usleep(10000);
    if (! str_contains($process->getOutput(), "CHECKPOINT\n")) throw new RuntimeException('Cleanup checkpoint not reached.');
    $process->signal(9);
    try { $process->wait(); } catch (ProcessSignaledException $exception) { /* Expected. */ }
    $process = null;
    if ($phase === 'before' && (! is_file($asset) || hash_file('sha256', $asset) !== $expected)) throw new RuntimeException('Interrupted cleanup changed the asset.');
    if ($phase === 'after' && file_exists($asset)) throw new RuntimeException('Expected isolated deletion before interruption.');
    $retry = new Process([PHP_BINARY, __FILE__, '--child', $dir, 'retry'], $root);
    $retry->setTimeout(60); $retry->mustRun();
    if (file_exists($asset) || ! is_file($dir.'/public/build/assets/e.js')) throw new RuntimeException('Cleanup recovery failed.');
    echo 'PASS: SIGKILL '.$phase." deletion; locks released, audit recovered, eligible asset absent and current asset retained.\n";
    }
} finally {
    if ($process && $process->isRunning()) $process->stop(0, 9);
    if (realpath($dir) === $dir && dirname($dir) === $tmp && str_starts_with(basename($dir), 'fi-cleanup-')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        rmdir($dir);
    }
}
