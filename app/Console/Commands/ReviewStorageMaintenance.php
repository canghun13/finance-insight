<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\ManagedBackupRecords;
use App\Services\BuildDeploymentLock;
use App\Services\FinancialAutomationLock;
use Illuminate\Console\Command;
use Throwable;

class ReviewStorageMaintenance extends Command
{
    protected $signature = 'storage:maintenance-review {--release= : Release a safely reviewable run ID}';
    protected $description = 'Inspect blocked storage maintenance runs and release safe dry-run failures.';

    public function handle(ManagedBackupRecords $records, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, BuildDeploymentLock $build, FinancialAutomationLock $automation): int
    {
        $id = $this->option('release');
        if ($id !== null && (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id))) { $this->error('Invalid run ID.'); return self::FAILURE; }
        $path = storage_path('framework/cache/storage-maintenance.lock');
        if (is_link($path) || ! ($lock = @fopen($path, PHP_OS_FAMILY === 'Windows' ? 'c+' : 'c+e'))) { $this->error('Maintenance lock unavailable.'); return self::FAILURE; }
        $opened = fstat($lock); $current = @lstat($path);
        if (! $opened || ! $current || ($opened['mode'] & 0170000) !== 0100000 || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino'] || ! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock); $this->error('Maintenance is busy.'); return self::FAILURE;
        }
        $lease = null;
        $buildHandle = null; $automationHandle = null;
        try {
            $buildHandle = $build->acquire();
            if (! $buildHandle) throw new \RuntimeException('deployment_busy');
            $automationHandle = $automation->acquire();
            if (! $automationHandle) throw new \RuntimeException('automation_busy');
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path')) || $guard->check() !== null) throw new \RuntimeException('resource_guard');
            $rows = $records->maintenanceRecords();
            $view = [];
            foreach ($rows as $row) {
                $dry = ($row['mode'] ?? null) === 'dry_run' && in_array($row['task'] ?? null, ['backup-cleanup', 'build', 'composer'], true);
                $backup = ($row['mode'] ?? null) === 'execute' && ($row['task'] ?? null) === 'backup' && $records->completedBackupEvidence($row['child_run_id'] ?? null);
                $safe = $dry || $backup;
                $view[] = ['id' => $row['id'], 'task' => $row['task'] ?? null, 'status' => $row['status'], 'mode' => $row['mode'] ?? null,
                    'reason' => $dry ? 'dry_run_only' : ($backup ? 'completed_backup_verified' : 'effect_unconfirmed'), 'release_allowed' => $safe];
            }
            if ($id !== null) {
                $matching = array_values(array_filter($rows, fn ($row) => $row['id'] === $id));
                $decision = array_values(array_filter($view, fn ($row) => $row['id'] === $id));
                if (count($matching) !== 1 || count($decision) !== 1 || ! $decision[0]['release_allowed']) throw new \RuntimeException('release_not_proven');
                $row = $matching[0];
                $reason = $decision[0]['reason'];
                $row['recovery'] = ['reviewed_at' => time(), 'previous_status' => $row['status'], 'reason' => $reason, 'report_status' => 'refreshed'];
                $row['status'] = 'reviewed';
                $records->write($row);
                $this->line(json_encode(['id' => $id, 'status' => 'reviewed', 'reason' => $reason], JSON_THROW_ON_ERROR));
            } else $this->line(json_encode(['blocked' => $view], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Review failed or release is not proven safe.'); return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            if ($automationHandle) $automation->release($automationHandle);
            if ($buildHandle) $build->release($buildHandle);
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
