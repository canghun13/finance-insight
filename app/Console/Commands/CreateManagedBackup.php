<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\ManagedBackupRecords;
use App\Services\BackupRetentionPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

class CreateManagedBackup extends Command
{
    protected $signature = 'storage:create-managed-backup';
    protected $description = 'Create and verify a managed database backup.';

    public function handle(FinancialAutomationLock $lock, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, ManagedBackupRecords $records, BackupRetentionPolicy $policy): int
    {
        $handle = $lock->acquire();
        if (! $handle) {
            try {
                $records->write(['id' => bin2hex(random_bytes(16)), 'status' => 'pending', 'started_at' => time(), 'finished_at' => time(),
                    'type' => null, 'verified' => false, 'file' => null, 'size_bytes' => null, 'sha256' => null,
                    'error' => 'automation_busy', 'report_status' => 'not_refreshed']);
            } catch (Throwable $ignored) { /* Lock failure still prevents execution if audit storage is unavailable. */ }
            $this->error('Automation is busy.'); return self::FAILURE;
        }
        $lease = null;
        $record = ['id' => bin2hex(random_bytes(16)), 'status' => 'pending', 'started_at' => time(), 'type' => null, 'verified' => false, 'file' => null, 'size_bytes' => null, 'sha256' => null, 'error' => null, 'report_status' => 'not_refreshed'];
        $started = false;
        try {
            $records->write($record);
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $values = $guard->measurements();
            if ($guard->check($values) !== null) throw new \RuntimeException('resource_guard');
            $databaseBytes = $values['database_bytes'];
            $available = min($values['quota_free_bytes'], $values['filesystem_free_bytes']);
            if (! is_int($databaseBytes) || $databaseBytes < 0 || $available < 2097152 || $databaseBytes > intdiv($available - 2097152, 2)) throw new \RuntimeException('space');
            $measured = $values['quota_report']['measured_at'] ?? null;
            $remaining = is_int($measured) ? (int) config('financial_automation.quota_report_max_age_seconds') - (time() - $measured) - 1 : 0;
            if ($remaining < 2) throw new \RuntimeException('quota_unknown');
            $connection = DB::connection();
            $driver = $connection->getDriverName();
            if (! in_array($driver, ['sqlite', 'mysql'], true)) throw new \RuntimeException('driver');
            $record['type'] = $driver === 'mysql' && ! app()->environment('production') ? 'development_mariadb'
                : ($driver === 'sqlite' && app()->environment('production') ? 'production_sqlite' : 'unknown');
            if ($driver === 'mysql') {
                $bad = $connection->selectOne("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND (engine IS NULL OR UPPER(engine) <> 'INNODB')");
                if (! $bad || (int) $bad->n !== 0) throw new \RuntimeException('non_transactional_tables');
            }
            $parent = storage_path('app/private');
            if (realpath($parent) !== $parent) throw new \RuntimeException('path');
            $directory = $parent.'/managed-backups';
            if (! file_exists($directory) && ! mkdir($directory, 0700)) throw new \RuntimeException('path');
            if (realpath($directory) !== $directory || is_link($directory)) throw new \RuntimeException('path');
            $path = $directory.'/'.bin2hex(random_bytes(16)).($driver === 'sqlite' ? '.sqlite' : '.sql');
            $record['file'] = basename($path).'.gz';
            $records->write($record);
            $timeout = min(300, $remaining);
            $request = ['path' => $path, 'driver' => $driver, 'timeout' => $timeout - 1, 'max_bytes' => intdiv($available - 1048576, 2)];
            if ($driver === 'sqlite') $request['database'] = $connection->getDatabaseName();
            else {
                $config = $connection->getConfig();
                if (! empty($config['unix_socket']) || ! empty($config['url']) || ! empty($config['options'])) throw new \RuntimeException('unsupported_connection');
                $request['connection'] = array_intersect_key($config, array_flip(['host', 'port', 'username', 'password', 'database']));
            }
            $process = new Process(['python3', base_path('scripts/managed-backup.py')], base_path());
            $process->setInput(json_encode($request, JSON_THROW_ON_ERROR));
            $process->setTimeout($timeout);
            $started = true;
            $process->run();
            if (! $process->isSuccessful()) throw new \RuntimeException('backup_failed');
            $archive = $path.'.gz';
            if (realpath($archive) !== $archive || is_link($archive) || ! is_file($archive) || (lstat($archive)['nlink'] ?? 0) !== 1) throw new \RuntimeException('unsafe_archive');
            $record['size_bytes'] = filesize($archive);
            $record['sha256'] = hash_file('sha256', $archive);
            if (! is_int($record['size_bytes']) || ! is_string($record['sha256'])) throw new \RuntimeException('unsafe_archive');
            $record['completed_at'] = time();
            $record['verified'] = true;
            $record['status'] = 'completed';
            $records->write($record);
            $lease->release(); $lease = null;
            try {
                $lease = $report->beginExecution();
                if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
                $record['report_status'] = 'refreshed';
            } catch (Throwable $exception) { $record['report_status'] = 'failed'; }
            $records->write($record);
            $candidates = $records->candidates($policy, time());
            $this->line(json_encode(['run_id' => $record['id'], 'backup_status' => 'completed', 'report_status' => $record['report_status'], 'retention_candidates' => $candidates], JSON_THROW_ON_ERROR));
            if ($record['report_status'] !== 'refreshed') return self::FAILURE;
            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($record['status'] !== 'completed') {
                $record['status'] = $started ? 'failed' : 'pending';
                $allowed = ['quota_unknown', 'resource_guard', 'space', 'driver', 'non_transactional_tables', 'path', 'unsupported_connection', 'backup_failed', 'unsafe_archive'];
                $record['error'] = in_array($exception->getMessage(), $allowed, true) ? $exception->getMessage() : 'unexpected_error';
                $record['finished_at'] = time();
                if ($started) {
                    if ($lease) { $lease->release(); $lease = null; }
                    try {
                        $lease = $report->beginExecution();
                        $record['report_status'] = $lease->isActiveFor(config('financial_automation.quota_report_path')) ? 'refreshed' : 'failed';
                    } catch (Throwable $ignored) { $record['report_status'] = 'failed'; }
                }
                try { $records->write($record); } catch (Throwable $ignored) {}
            }
            $this->error($record['status'] === 'completed' ? 'Backup completed; result recording or retention evaluation failed.' : 'Managed backup failed; inspect any retained snapshot before retrying.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            $lock->release($handle);
        }
    }
}
