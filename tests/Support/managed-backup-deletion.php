<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app['env'] = 'testing';
$child = ($argv[1] ?? '') === '--child';
$tmp = $child ? $argv[2] : sys_get_temp_dir().'/fi-delete-'.bin2hex(random_bytes(12));
if (! $child) {
    mkdir($tmp.'/storage/app/private/managed-backups', 0700, true);
    mkdir($tmp.'/storage/framework/cache', 0700, true);
}
$app->useStoragePath($tmp.'/storage');
config(['financial_automation.quota_report_path' => $tmp.'/quota.json', 'financial_automation.quota_limit_bytes' => 1000000000,
    'financial_automation.quota_correction_bytes' => 0, 'financial_automation.quota_mysql_connection' => 'mysql',
    'financial_automation.quota_mysql_databases' => 'fixture', 'financial_automation.quota_report_max_age_seconds' => 900]);
$report = new class extends App\Services\FinancialAccountStorageReport {
    protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
};
$guard = new class extends App\Services\FinancialAutomationStorageGuard {
    public function check(?array $values = null): ?string { return null; }
};
$records = new App\Services\ManagedBackupRecords;
$policy = new App\Services\BackupRetentionPolicy;
$deletion = new App\Services\ManagedBackupDeletion;
$build = new App\Services\BuildDeploymentLock;
$automation = new App\Services\FinancialAutomationLock;
$buildHandle = $build->acquire(); $automationHandle = $automation->acquire();
if (! $buildHandle || ! $automationHandle) throw new RuntimeException('locks');
$lease = $report->beginExecution();
if ($child) {
    $deletion->delete($argv[3], $lease, $records, $policy, $guard, function () {
        $process = proc_open(['/bin/kill', '-KILL', (string) getmypid()], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (! is_resource($process)) throw new RuntimeException('kill failed');
        proc_close($process);
    });
    exit(1);
}
try {
    $ids = [];
    for ($i = 0; $i < 6; $i++) {
        $id = bin2hex(random_bytes(16)); $ids[] = $id; $file = $id.'.sql.gz';
        $path = $tmp.'/storage/app/private/managed-backups/'.$file;
        file_put_contents($path, gzencode('fixture '.$i));
        $records->write(['id' => $id, 'status' => 'completed', 'verified' => true, 'type' => 'development_mariadb', 'completed_at' => time() - (40 + $i) * 86400,
            'file' => $file, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)]);
    }
    $result = $deletion->delete($ids[5], $lease, $records, $policy, $guard);
    if ($result['status'] !== 'completed' || file_exists($tmp.'/storage/app/private/managed-backups/'.$ids[5].'.sql.gz')) throw new RuntimeException('delete');
    $saved = json_decode(file_get_contents($tmp.'/storage/app/private/managed-backup-results/'.$result['id'].'.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($saved !== $result || ($saved['actual_reclaimed_bytes'] ?? null) !== 0 || ($saved['deleted_bytes'] ?? 0) < 1) throw new RuntimeException('completed audit mismatch');
    try { $deletion->delete($ids[0], $lease, $records, $policy, $guard); throw new RuntimeException('protected deleted'); }
    catch (RuntimeException $e) { if ($e->getMessage() !== 'not_candidate') throw $e; }
    $lease->release(); $automation->release($automationHandle); $build->release($buildHandle);
    $automationHandle = null; $buildHandle = null;
    $process = new Symfony\Component\Process\Process([PHP_BINARY, __FILE__, '--child', $tmp, $ids[4]]);
    $process->setTimeout(30);
    try { $process->run(); } catch (Symfony\Component\Process\Exception\ProcessSignaledException $exception) {}
    if (! $process->hasBeenSignaled() || $process->getTermSignal() !== 9 || file_exists($tmp.'/storage/app/private/managed-backups/'.$ids[4].'.sql.gz')) throw new RuntimeException('kill test: '.$process->getOutput().$process->getErrorOutput());
    $audits = array_map(fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), glob($tmp.'/storage/app/private/managed-backup-results/*.json'));
    if (! count(array_filter($audits, fn ($row) => ($row['kind'] ?? '') === 'backup_cleanup' && ($row['target'] ?? '') === $ids[4] && ($row['status'] ?? '') === 'pending' && ($row['actual_reclaimed_bytes'] ?? null) === 0))) throw new RuntimeException('interrupted audit missing');
    $buildHandle = $build->acquire(); $automationHandle = $automation->acquire();
    if (! $buildHandle || ! $automationHandle) throw new RuntimeException('lock recovery');
    $lease = $report->beginExecution();
    try { $deletion->delete($ids[4], $lease, $records, $policy, $guard); throw new RuntimeException('repeated delete'); }
    catch (RuntimeException $e) { if ($e->getMessage() !== 'not_candidate') throw $e; }
    echo "isolated deletion and SIGKILL retry passed\n";
} finally {
    $lease->release(); if ($automationHandle) $automation->release($automationHandle); if ($buildHandle) $build->release($buildHandle);
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($tmp);
}
