<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$tmp = sys_get_temp_dir().'/fi-review-'.bin2hex(random_bytes(12));
mkdir($tmp.'/storage/framework/cache', 0700, true);
mkdir($tmp.'/storage/app/private', 0700, true);
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json', 'financial_automation.quota_limit_bytes' => 1000000000,
    'financial_automation.quota_correction_bytes' => 0, 'financial_automation.quota_mysql_connection' => 'mysql',
    'financial_automation.quota_mysql_databases' => 'fixture', 'financial_automation.quota_report_max_age_seconds' => 900]);
$app->instance(App\Services\FinancialAccountStorageReport::class, new class extends App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
});
$app->instance(App\Services\FinancialAutomationStorageGuard::class, new class extends App\Services\FinancialAutomationStorageGuard {
    public function check(?array $values = null): ?string { return null; }
});
$app->instance(App\Services\StorageMaintenanceRunner::class, new class extends App\Services\StorageMaintenanceRunner {
    public function run(string $command, array $options): array { return ['exit_code' => 0, 'output' => '{"actual_reclaimed_bytes":0}']; }
});
$records = new App\Services\ManagedBackupRecords;
$safe = bin2hex(random_bytes(16)); $unsafe = bin2hex(random_bytes(16));
try {
    mkdir($tmp.'/storage/app/private/managed-backups', 0700, true);
    $child = bin2hex(random_bytes(16)); $parent = bin2hex(random_bytes(16));
    $file = bin2hex(random_bytes(16)).'.sql.gz'; $path = $tmp.'/storage/app/private/managed-backups/'.$file;
    file_put_contents($path, 'verified fixture');
    $records->write(['id' => $child, 'status' => 'completed', 'verified' => true, 'report_status' => 'refreshed', 'file' => $file, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)]);
    $records->write(['id' => $parent, 'kind' => 'storage_maintenance', 'task' => 'backup', 'status' => 'failed', 'mode' => 'execute', 'child_run_id' => $child]);
    $records->write(['id' => $safe, 'kind' => 'storage_maintenance', 'task' => 'build', 'status' => 'running', 'mode' => 'dry_run']);
    $records->write(['id' => $unsafe, 'kind' => 'storage_maintenance', 'task' => 'backup', 'status' => 'failed', 'mode' => 'execute']);
    $artisan = Illuminate\Support\Facades\Artisan::class;
    $lock = fopen($tmp.'/storage/framework/cache/storage-maintenance.lock', 'c'); flock($lock, LOCK_EX | LOCK_NB);
    try { if ($artisan::call('storage:maintenance-review', ['--release' => $safe]) === 0) throw new RuntimeException('active lock bypass'); }
    finally { flock($lock, LOCK_UN); fclose($lock); }
    $buildLock = $app->make(App\Services\BuildDeploymentLock::class); $buildHandle = $buildLock->acquire();
    if (! $buildHandle) throw new RuntimeException('build lock setup');
    try { if ($artisan::call('storage:maintenance-review', ['--release' => $safe]) === 0) throw new RuntimeException('deployment lock bypass'); }
    finally { $buildLock->release($buildHandle); }
    $automationLock = $app->make(App\Services\FinancialAutomationLock::class); $automationHandle = $automationLock->acquire();
    if (! $automationHandle) throw new RuntimeException('automation lock setup');
    try { if ($artisan::call('storage:maintenance-review', ['--release' => $safe]) === 0) throw new RuntimeException('automation lock bypass'); }
    finally { $automationLock->release($automationHandle); }
    if ($artisan::call('storage:maintenance-review') !== 0) throw new RuntimeException('listing failed');
    $output = json_decode($artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    if (count($output['blocked']) !== 3) throw new RuntimeException('blocked records missing');
    if ($artisan::call('storage:maintenance-review', ['--release' => $unsafe]) === 0) throw new RuntimeException('uncertain run released');
    file_put_contents($path, 'changed'); clearstatcache(true, $path);
    if ($artisan::call('storage:maintenance-review', ['--release' => $parent]) === 0) throw new RuntimeException('changed backup released');
    file_put_contents($path, 'verified fixture'); clearstatcache(true, $path);
    if ($artisan::call('storage:maintenance-review', ['--release' => $parent]) !== 0) throw new RuntimeException('verified backup not released');
    if ($artisan::call('storage:maintenance-review', ['--release' => $safe]) !== 0) throw new RuntimeException('safe run blocked');
    if ($records->unresolvedMaintenance('build') || ! $records->unresolvedMaintenance('backup')) throw new RuntimeException('wrong release state');
    if ($artisan::call('storage:maintenance-run', ['task' => 'build', '--execute' => true]) !== 0) throw new RuntimeException('retry failed');
    $row = json_decode(file_get_contents($tmp.'/storage/app/private/managed-backup-results/'.$safe.'.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($row['recovery']['reason'] ?? '') !== 'dry_run_only' || ($row['recovery']['previous_status'] ?? '') !== 'running') throw new RuntimeException('review audit missing');
    echo "isolated maintenance review passed\n";
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
