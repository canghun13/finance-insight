<?php
// Isolated SQLite backup and report file, using actual account measurements.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$tmp = sys_get_temp_dir().'/fi-real-measure-'.bin2hex(random_bytes(12));
mkdir($tmp.'/storage/framework/cache', 0700, true);
mkdir($tmp.'/storage/app/private', 0700, true);
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json']);
$app->instance(App\Services\FinancialAccountStorageReport::class, new class extends App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return $this->measure($this->settings()); }
});
try {
    $source = $tmp.'/fixture.sqlite';
    $sqlite = new PDO('sqlite:'.$source);
    $sqlite->exec('CREATE TABLE fixture (value INTEGER); INSERT INTO fixture VALUES (42)');
    $sqlite = null;
    config(['database.default' => 'backup_real_sqlite', 'database.connections.backup_real_sqlite' => ['driver' => 'sqlite', 'database' => $source, 'prefix' => '']]);
    if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') !== 0) throw new RuntimeException('command failed: '.Illuminate\Support\Facades\Artisan::output());
    $rows = array_map(fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), glob($tmp.'/storage/app/private/managed-backup-results/*.json'));
    if (count($rows) !== 1 || $rows[0]['report_status'] !== 'refreshed' || $rows[0]['status'] !== 'completed') throw new RuntimeException('report refresh missing');
    $report = json_decode(file_get_contents($tmp.'/quota.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($report['status'] ?? '') !== 'ok') throw new RuntimeException('report invalid');
    echo "Artisan backup with actual account measurement passed\n";
} finally {
    Illuminate\Support\Facades\DB::purge('backup_real_sqlite');
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
