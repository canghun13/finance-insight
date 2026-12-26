<?php
// Integration test: temporary storage and the dedicated restore-test database only.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$original = Illuminate\Support\Facades\DB::connection()->getConfig();
$tmp = sys_get_temp_dir().'/fi-managed-'.bin2hex(random_bytes(12));
mkdir($tmp.'/storage/framework/cache', 0700, true);
mkdir($tmp.'/storage/app/private', 0700, true);
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json', 'financial_automation.quota_report_max_age_seconds' => 900,
    'financial_automation.quota_limit_bytes' => 1000000000, 'financial_automation.quota_correction_bytes' => 0,
    'financial_automation.quota_mysql_connection' => 'mysql', 'financial_automation.quota_mysql_databases' => 'fixture',
    'financial_automation.min_quota_free_bytes' => 1, 'financial_automation.min_filesystem_free_bytes' => 1,
    'financial_automation.max_database_bytes' => PHP_INT_MAX, 'financial_automation.max_memory_bytes' => PHP_INT_MAX]);
$fakeReport = new class extends App\Services\FinancialAccountStorageReport {
    public int $calls = 0;
    public ?int $failAt = null;
    protected function runWorker(int $timeout): array {
        if (++$this->calls === $this->failAt) throw new RuntimeException('measurement_failed');
        return ['home_bytes' => 80, 'database_bytes' => 10];
    }
};
$app->instance(App\Services\FinancialAccountStorageReport::class, $fakeReport);
$mysql = $original;
$mysql['database'] = 'canghun13_finance_insight_restore_test';
config(['database.connections.backup_test_mysql' => $mysql]);
$db = Illuminate\Support\Facades\DB::connection('backup_test_mysql');
if ((int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->n !== 0) throw new RuntimeException('restore database not empty');
$table = 'fixture_'.bin2hex(random_bytes(8));
try {
    $source = $tmp.'/source.sqlite';
    $sqlite = new PDO('sqlite:'.$source);
    $sqlite->exec('CREATE TABLE fixture (value INTEGER); INSERT INTO fixture VALUES (42)');
    $sqlite = null;
    config(['database.default' => 'backup_test_sqlite', 'database.connections.backup_test_sqlite' => ['driver' => 'sqlite', 'database' => $source, 'prefix' => '']]);
    $protected = $tmp.'/storage/app/private/existing-backup.gz';
    file_put_contents($protected, 'existing backup');
    $lock = $app->make(App\Services\FinancialAutomationLock::class);
    $handle = $lock->acquire();
    if (! $handle) throw new RuntimeException('test lock failed');
    try {
        if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') === 0) throw new RuntimeException('lock was bypassed');
    } finally { $lock->release($handle); }
    config(['financial_automation.max_memory_bytes' => 1]);
    if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') === 0) throw new RuntimeException('resource guard was bypassed');
    config(['financial_automation.max_memory_bytes' => PHP_INT_MAX]);
    if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') !== 0) throw new RuntimeException('SQLite command failed: '.Illuminate\Support\Facades\Artisan::output());
    $files = glob($tmp.'/storage/app/private/managed-backups/*.sqlite.gz');
    if (count($files) !== 1 || ! gzdecode(file_get_contents($files[0]))) throw new RuntimeException('SQLite archive missing');
    $db->statement("CREATE TABLE `$table` (value INT NOT NULL) ENGINE=InnoDB");
    $db->statement("INSERT INTO `$table` VALUES (42)");
    config(['database.default' => 'backup_test_mysql']);
    if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') !== 0) throw new RuntimeException('MariaDB command failed: '.Illuminate\Support\Facades\Artisan::output());
    $files = glob($tmp.'/storage/app/private/managed-backups/*.sql.gz');
    if (count($files) !== 1 || ! str_contains(gzdecode(file_get_contents($files[0])), $table)) throw new RuntimeException('MariaDB archive missing');
    if (file_get_contents($protected) !== 'existing backup') throw new RuntimeException('existing backup changed');
    $results = array_map(fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), glob($tmp.'/storage/app/private/managed-backup-results/*.json'));
    $completed = array_values(array_filter($results, fn ($row) => $row['status'] === 'completed'));
    if (count($completed) !== 2 || count(array_filter($completed, fn ($row) => $row['report_status'] === 'refreshed' && $row['verified'] === true)) !== 2) throw new RuntimeException('records or report refresh missing');
    if (! count(array_filter($results, fn ($row) => $row['status'] === 'pending' && $row['error'] === 'resource_guard'))) throw new RuntimeException('resource hold missing');
    $recordService = $app->make(App\Services\ManagedBackupRecords::class);
    $policy = $app->make(App\Services\BackupRetentionPolicy::class);
    $now = time();
    $ids = [];
    for ($i = 0; $i < 4; $i++) {
        $id = bin2hex(random_bytes(16)); $ids[] = $id;
        $filename = $id.'.sql.gz'; $fixture = $tmp.'/storage/app/private/managed-backups/'.$filename;
        file_put_contents($fixture, gzencode('fixture '.$i));
        $recordService->write(['id' => $id, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => $now - (40 + $i) * 86400,
            'file' => $filename, 'size_bytes' => filesize($fixture), 'sha256' => hash_file('sha256', $fixture)]);
    }
    $candidates = $recordService->candidates($policy, $now);
    if (! in_array($ids[3], $candidates, true) || in_array($ids[0], $candidates, true)) throw new RuntimeException('retention policy failed');
    file_put_contents($tmp.'/storage/app/private/managed-backups/'.$ids[3].'.sql.gz', 'changed');
    if (in_array($ids[3], $recordService->candidates($policy, $now), true)) throw new RuntimeException('changed archive was candidate');
    config(['database.default' => 'backup_test_sqlite']);
    $fakeReport->failAt = $fakeReport->calls + 2;
    if (Illuminate\Support\Facades\Artisan::call('storage:create-managed-backup') === 0) throw new RuntimeException('report failure was hidden');
    $results = array_map(fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), glob($tmp.'/storage/app/private/managed-backup-results/*.json'));
    if (! count(array_filter($results, fn ($row) => ($row['status'] ?? '') === 'completed' && ($row['report_status'] ?? '') === 'failed' && ($row['verified'] ?? false)))) throw new RuntimeException('backup and report statuses not separated');
    $fakeReport->failAt = null;
    if (Illuminate\Support\Facades\Artisan::call('storage:cleanup-managed-backups') !== 0) throw new RuntimeException('cleanup dry-run failed');
    $dryRun = json_decode(Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    if (($dryRun['mode'] ?? null) !== 'dry_run' || ($dryRun['deletion_enabled'] ?? null) !== false) throw new RuntimeException('cleanup dry-run invalid');
    if (Illuminate\Support\Facades\Artisan::call('storage:cleanup-managed-backups', ['--apply' => true]) === 0) throw new RuntimeException('cleanup apply was enabled');
    if (file_get_contents($protected) !== 'existing backup') throw new RuntimeException('protected backup changed');
    echo "Artisan SQLite and MariaDB backup integration passed\n";
} finally {
    $db->statement("DROP TABLE IF EXISTS `$table`");
    Illuminate\Support\Facades\DB::purge('backup_test_sqlite');
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
