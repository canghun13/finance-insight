<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app['env'] = 'testing';
$tmp = sys_get_temp_dir().'/fi-cleanup-'.bin2hex(random_bytes(12));
mkdir($tmp.'/storage/app/private/managed-backups', 0700, true);
mkdir($tmp.'/storage/framework/cache', 0700, true);
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json', 'financial_automation.quota_limit_bytes' => 1000000000,
    'financial_automation.quota_correction_bytes' => 0, 'financial_automation.quota_mysql_connection' => 'mysql',
    'financial_automation.quota_mysql_databases' => 'fixture', 'financial_automation.quota_report_max_age_seconds' => 900]);
$report = new class extends App\Services\FinancialAccountStorageReport {
    public int $calls = 0;
    public ?int $failAt = null;
    protected function runWorker(int $timeout): array {
        if (++$this->calls === $this->failAt) throw new RuntimeException('measurement_failed');
        return ['home_bytes' => 80, 'database_bytes' => 10];
    }
};
$app->instance(App\Services\FinancialAccountStorageReport::class, $report);
$app->instance(App\Services\FinancialAutomationStorageGuard::class, new class extends App\Services\FinancialAutomationStorageGuard {
    public function check(?array $values = null): ?string { return null; }
});
$records = new App\Services\ManagedBackupRecords;
try {
    $ids = [];
    for ($i = 0; $i < 5; $i++) {
        $id = bin2hex(random_bytes(16)); $ids[] = $id;
        $file = $id.'.sql.gz'; $path = $tmp.'/storage/app/private/managed-backups/'.$file;
        file_put_contents($path, gzencode('fixture '.$i));
        $records->write(['id' => $id, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => time() - (40 + $i) * 86400,
            'file' => $file, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)]);
    }
    if (Illuminate\Support\Facades\Artisan::call('storage:cleanup-managed-backups', ['--apply' => true]) !== 0) throw new RuntimeException('apply failed: '.Illuminate\Support\Facades\Artisan::output());
    $result = json_decode(Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    if ($result['report_status'] !== 'refreshed' || count($result['deleted']) !== 2 || ! file_exists($tmp.'/storage/app/private/managed-backups/'.$ids[0].'.sql.gz')) throw new RuntimeException('apply result');
    $id = bin2hex(random_bytes(16)); $file = $id.'.sql.gz'; $path = $tmp.'/storage/app/private/managed-backups/'.$file;
    file_put_contents($path, gzencode('fixture'));
    $records->write(['id' => $id, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => time() - 100 * 86400,
        'file' => $file, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)]);
    $report->failAt = $report->calls + 2;
    if (Illuminate\Support\Facades\Artisan::call('storage:cleanup-managed-backups', ['--apply' => true]) === 0) throw new RuntimeException('report failure hidden');
    $result = json_decode(Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    if ($result['status'] !== 'completed' || $result['report_status'] !== 'failed' || count($result['deleted']) !== 1) throw new RuntimeException('report failure not separated');
    $id = bin2hex(random_bytes(16)); $file = $id.'.sql.gz'; $path = $tmp.'/storage/app/private/managed-backups/'.$file;
    file_put_contents($path, gzencode('interrupted fixture'));
    $records->write(['id' => $id, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => time() - 110 * 86400,
        'file' => $file, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)]);
    $records->write(['id' => bin2hex(random_bytes(16)), 'kind' => 'backup_cleanup', 'status' => 'pending', 'target' => $id, 'file' => $file, 'actual_reclaimed_bytes' => 0]);
    $missingId = bin2hex(random_bytes(16)); $missingFile = $missingId.'.sql.gz';
    $records->write(['id' => $missingId, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => time() - 120 * 86400,
        'file' => $missingFile, 'size_bytes' => 10, 'sha256' => str_repeat('a', 64)]);
    $records->write(['id' => bin2hex(random_bytes(16)), 'kind' => 'backup_cleanup', 'status' => 'pending', 'target' => $missingId, 'file' => $missingFile, 'actual_reclaimed_bytes' => 0]);
    $report->failAt = null;
    if (Illuminate\Support\Facades\Artisan::call('storage:cleanup-managed-backups') !== 0) throw new RuntimeException('pending dry-run failed');
    $result = json_decode(Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $states = array_column($result['pending_review'], 'state');
    if (count($states) !== 2 || ! in_array('matching_retained', $states, true) || ! in_array('absent_unconfirmed', $states, true) || count($result['candidates']) !== 0) throw new RuntimeException('pending hold failed');
    echo "isolated Artisan cleanup and report failure passed\n";
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
