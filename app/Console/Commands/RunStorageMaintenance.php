<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\ManagedBackupRecords;
use App\Services\StorageMaintenanceRunner;
use Illuminate\Console\Command;
use Throwable;

class RunStorageMaintenance extends Command
{
    protected $signature = 'storage:maintenance-run {task : backup, backup-cleanup, build, or composer} {--execute : Execute the selected task}';
    protected $description = 'Run one storage maintenance task; defaults to a safe inspection.';

    public function handle(FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, ManagedBackupRecords $records, StorageMaintenanceRunner $runner): int
    {
        $task = $this->argument('task');
        $commands = ['backup' => 'storage:create-managed-backup', 'backup-cleanup' => 'storage:cleanup-managed-backups', 'build' => 'build:cleanup', 'composer' => 'storage:composer-cache'];
        if (! is_string($task) || ! isset($commands[$task])) { $this->error('Invalid maintenance task.'); return self::FAILURE; }
        $path = storage_path('framework/cache/storage-maintenance.lock');
        if (is_link($path)) { $this->error('Maintenance lock unavailable.'); return self::FAILURE; }
        $lock = @fopen($path, PHP_OS_FAMILY === 'Windows' ? 'c+' : 'c+e');
        if (! $lock) { $this->error('Maintenance lock unavailable.'); return self::FAILURE; }
        $opened = fstat($lock); $current = @lstat($path);
        if (! $opened || ! $current || ($opened['mode'] & 0170000) !== 0100000 || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino'] || ! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            try {
                $records->write(['id' => bin2hex(random_bytes(16)), 'kind' => 'storage_maintenance', 'task' => $task, 'status' => 'pending',
                    'mode' => $this->option('execute') ? 'execute' : 'dry_run', 'started_at' => time(), 'finished_at' => time(),
                    'actual_reclaimed_bytes' => null, 'report_status' => 'not_checked', 'reason' => 'maintenance_busy']);
            } catch (Throwable $ignored) {}
            $this->error('Maintenance is busy; retry later.'); return self::FAILURE;
        }
        $record = ['id' => bin2hex(random_bytes(16)), 'kind' => 'storage_maintenance', 'task' => $task, 'status' => 'pending', 'started_at' => time(), 'mode' => $this->option('execute') ? 'execute' : 'dry_run', 'actual_reclaimed_bytes' => null, 'report_status' => 'not_checked', 'reason' => null];
        $lease = null;
        try {
            if ($this->option('execute') && $records->unresolvedMaintenance($task)) throw new \RuntimeException('unresolved_previous_run');
            $records->write($record);
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $problem = $guard->check();
            if ($problem !== null) {
                $record['reason'] = in_array($problem, ['quota_unknown', 'quota_full', 'filesystem_unknown', 'filesystem_full', 'database_unknown', 'database_full', 'memory_limit', 'configuration'], true) ? $problem : 'resource_guard';
                $record['report_status'] = 'refreshed';
                $record['finished_at'] = time(); $records->write($record);
                $this->line(json_encode($record, JSON_THROW_ON_ERROR));
                return self::FAILURE;
            }
            $record['report_status'] = 'refreshed';
            $lease->release(); $lease = null;
            if ($task === 'backup' && ! $this->option('execute')) {
                $record['status'] = 'dry_run';
                $record['reason'] = 'backup_not_started';
            } else {
                $options = $task === 'backup' ? [] : (($task === 'backup-cleanup' || ! $this->option('execute')) ? ['--dry-run' => true] : ['--apply' => true]);
                $record['status'] = 'running'; $records->write($record);
                $result = $runner->run($commands[$task], $options);
                $data = json_decode(trim($result['output']), true);
                if ($result['exit_code'] !== 0) {
                    $record['status'] = 'failed';
                    $record['reason'] = 'task_failed_check_task_record';
                    $record['child_run_id'] = is_array($data) && is_string($data['run_id'] ?? null) ? $data['run_id'] : null;
                    $record['report_status'] = is_array($data) && in_array($data['report_status'] ?? null, ['refreshed', 'failed'], true) ? $data['report_status'] : 'unknown';
                } else {
                    $record['status'] = $this->option('execute') && $task !== 'backup-cleanup' ? 'completed' : 'dry_run';
                    $value = $data['actual_reclaimed_bytes'] ?? $data['reclaimed_bytes'] ?? null;
                    if (is_int($value) && $value >= 0) $record['actual_reclaimed_bytes'] = $value;
                    // Each successful child command acquires a lease, which refreshes the report.
                    $record['report_status'] = is_array($data) && in_array($data['report_status'] ?? null, ['refreshed', 'failed'], true) ? $data['report_status'] : 'refreshed';
                    $record['child_run_id'] = is_array($data) && is_string($data['run_id'] ?? null) ? $data['run_id'] : null;
                }
            }
            $record['finished_at'] = time(); $records->write($record);
            $this->line(json_encode($record, JSON_THROW_ON_ERROR));
            return $record['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $exception) {
            $record['reason'] = $exception->getMessage() === 'unresolved_previous_run' ? 'unresolved_previous_run' : 'preflight_or_execution_failed';
            $record['status'] = $record['status'] === 'running' ? 'failed' : 'pending';
            $record['finished_at'] = time();
            try { $records->write($record); } catch (Throwable $ignored) {}
            $this->error('Maintenance stopped; inspect the task record before retrying.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
