<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$tmp = sys_get_temp_dir().'/fi-maintenance-'.bin2hex(random_bytes(12));
mkdir($tmp.'/storage/framework/cache', 0700, true);
mkdir($tmp.'/storage/app/private', 0700, true);
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json', 'financial_automation.quota_limit_bytes' => 1000000000,
    'financial_automation.quota_correction_bytes' => 0, 'financial_automation.quota_mysql_connection' => 'mysql',
    'financial_automation.quota_mysql_databases' => 'fixture', 'financial_automation.quota_report_max_age_seconds' => 900]);
$app->instance(App\Services\FinancialAccountStorageReport::class, new class extends App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
});
$guard = new class extends App\Services\FinancialAutomationStorageGuard {
    public ?string $problem = null;
    public function check(?array $values = null): ?string { return $this->problem; }
};
$runner = new class extends App\Services\StorageMaintenanceRunner {
    public array $calls = [];
    public bool $fail = false;
    public function run(string $command, array $options): array {
        $this->calls[] = [$command, $options];
        return ['exit_code' => $this->fail ? 1 : 0, 'output' => $this->fail ? 'failure' : '{"actual_reclaimed_bytes":5,"report_status":"refreshed"}'];
    }
};
$app->instance(App\Services\FinancialAutomationStorageGuard::class, $guard);
$app->instance(App\Services\StorageMaintenanceRunner::class, $runner);
try {
    $artisan = Illuminate\Support\Facades\Artisan::class;
    if ($artisan::call('storage:maintenance-run', ['task' => 'backup']) !== 0 || count($runner->calls) !== 0) throw new RuntimeException('backup dry-run');
    if ($artisan::call('storage:maintenance-run', ['task' => 'backup-cleanup', '--execute' => true]) !== 0 || $runner->calls[0] !== ['storage:cleanup-managed-backups', ['--dry-run' => true]]) throw new RuntimeException('backup protection');
    $lock = fopen($tmp.'/storage/framework/cache/storage-maintenance.lock', 'c'); flock($lock, LOCK_EX | LOCK_NB);
    try { if ($artisan::call('storage:maintenance-run', ['task' => 'build', '--execute' => true]) === 0) throw new RuntimeException('lock bypass'); }
    finally { flock($lock, LOCK_UN); fclose($lock); }
    $guard->problem = 'quota_unknown';
    if ($artisan::call('storage:maintenance-run', ['task' => 'composer', '--execute' => true]) === 0 || count($runner->calls) !== 1) throw new RuntimeException('resource guard');
    $guard->problem = null;
    if ($artisan::call('storage:maintenance-run', ['task' => 'composer', '--execute' => true]) !== 0 || count($runner->calls) !== 2) throw new RuntimeException('retry after hold');
    $runner->fail = true;
    if ($artisan::call('storage:maintenance-run', ['task' => 'build', '--execute' => true]) === 0) throw new RuntimeException('failure');
    $runner->fail = false;
    if ($artisan::call('storage:maintenance-run', ['task' => 'build', '--execute' => true]) === 0 || count($runner->calls) !== 3) throw new RuntimeException('unsafe retry');
    $app->instance(App\Services\StorageMaintenanceRunner::class, new App\Services\StorageMaintenanceRunner);
    if ($artisan::call('storage:maintenance-run', ['task' => 'backup-cleanup']) !== 0) throw new RuntimeException('real child command failed');
    $saved = array_map(fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), glob($tmp.'/storage/app/private/managed-backup-results/*.json'));
    if (! count(array_filter($saved, fn ($row) => ($row['kind'] ?? '') === 'storage_maintenance' && ($row['task'] ?? '') === 'backup-cleanup' && ! empty($row['child_run_id']) && ($row['report_status'] ?? '') === 'refreshed'))) throw new RuntimeException('real child result or report status missing');
    echo "storage maintenance isolation passed\n";
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
