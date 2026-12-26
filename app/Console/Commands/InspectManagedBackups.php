<?php

namespace App\Console\Commands;

use App\Services\BackupRetentionPolicy;
use App\Services\BuildDeploymentLock;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\ManagedBackupRecords;
use Illuminate\Console\Command;
use Throwable;

class InspectManagedBackups extends Command
{
    protected $signature = 'storage:cleanup-managed-backups {--dry-run : Inspect eligible backups} {--apply : Delete eligible backups after policy approval}';
    protected $description = 'Inspect managed backup retention candidates.';

    public function handle(BuildDeploymentLock $build, FinancialAutomationLock $automation, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, ManagedBackupRecords $records, BackupRetentionPolicy $policy): int
    {
        if ($this->option('apply')) { $this->error('Deletion is disabled until the retention policy is approved.'); return self::FAILURE; }
        $buildHandle = $build->acquire();
        if (! $buildHandle) { $this->error('Deployment is busy.'); return self::FAILURE; }
        $automationHandle = null;
        $lease = null;
        try {
            $automationHandle = $automation->acquire();
            if (! $automationHandle) throw new \RuntimeException('automation_busy');
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $problem = $guard->check();
            if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException('resource_guard');
            $candidates = $records->candidateDetails($policy, time());
            $bytes = array_sum(array_column($candidates, 'size_bytes'));
            $id = bin2hex(random_bytes(16));
            $records->write(['id' => $id, 'kind' => 'backup_cleanup', 'status' => 'dry_run', 'started_at' => time(), 'finished_at' => time(), 'candidates' => $candidates, 'estimated_bytes' => $bytes, 'actual_reclaimed_bytes' => 0]);
            $this->line(json_encode(['mode' => 'dry_run', 'run_id' => $id, 'candidates' => $candidates, 'estimated_bytes' => $bytes, 'deletion_enabled' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Backup inspection failed; no backups were deleted.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            if ($automationHandle) $automation->release($automationHandle);
            $build->release($buildHandle);
        }
    }
}
