<?php

namespace App\Console\Commands;

use App\Services\BuildDeploymentLock;
use App\Services\BuildCleanupAudit;
use App\Services\BuildCleanupContext;
use App\Services\ComposerCacheInspector;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

class InspectComposerCache extends Command
{
    protected $signature = 'storage:composer-cache {--dry-run : Inspect without deleting cache} {--apply : Clear the project cache}';
    protected $description = 'Inspect or clear the isolated project Composer cache.';

    public function handle(BuildDeploymentLock $lock, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, ComposerCacheInspector $inspector, BuildCleanupAudit $audit, BuildCleanupContext $context): int
    {
        if ((bool) $this->option('dry-run') === (bool) $this->option('apply')) {
            $this->error('Specify exactly one of --dry-run or --apply.');
            return self::FAILURE;
        }
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Build deployment or maintenance is busy.'); return self::FAILURE; }
        $lease = null;
        $started = false;
        $record = null;
        try {
            $project = $context->project();
            if (realpath($project) !== $project || realpath($project.'/storage') === false || realpath($project.'/storage') !== realpath(storage_path())) throw new \RuntimeException('unsafe_project');
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $values = $guard->measurements();
            $problem = $guard->check($values);
            if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
            $result = $inspector->inspect($project);
            $result['mode'] = $this->option('apply') ? 'apply' : 'dry_run';
            $result['reclaimed_bytes'] = 0;
            $record = ['version' => 1, 'id' => bin2hex(random_bytes(16)), 'kind' => 'composer_cache',
                'status' => $this->option('apply') ? 'running' : 'dry_run', 'started_at' => gmdate('c'),
                'attempts' => [], 'actual_reclaimed_bytes' => 0, 'before_bytes' => $result['size_bytes']];
            $audit->write($record);
            if ($this->option('apply') && $result['cache_exists']) {
                $problem = $guard->check();
                if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
                $measured = $values['quota_report']['measured_at'] ?? null;
                $remaining = is_int($measured) ? (int) config('financial_automation.quota_report_max_age_seconds') - (time() - $measured) - 1 : 0;
                if ($remaining < 1) throw new \RuntimeException('quota_unknown');
                $reportPath = config('financial_automation.quota_report_path');
                if (! is_string($reportPath) || is_link($reportPath.'.lock')) throw new \RuntimeException('unsafe_report_lock');
                $buildLock = storage_path('framework/cache/build-deployment.lock');
                if (is_link($buildLock)) throw new \RuntimeException('unsafe_build_lock');
                $env = $inspector->environment($project);
                // Transfer both locks to flock in the same order. If another
                // operation wins the handoff, this command fails without clearing.
                $lease->release(); $lease = null;
                $lock->release($handle); $handle = null;
                $clear = new Process(['flock', '-n', $buildLock, 'flock', '-n', $reportPath.'.lock', 'composer', 'clear-cache', '--no-interaction', '--no-plugins', '--no-scripts'], $project, $env);
                $clear->setTimeout(min(120, $remaining));
                $started = true;
                $clear->run();
                if (! $clear->isSuccessful()) throw new \RuntimeException('composer_clear_failed');
                $handle = $lock->acquire();
                if (! $handle) throw new \RuntimeException('build_lock_busy');
                $lease = $report->beginExecution();
                if (! $lease->isActiveFor($reportPath)) throw new \RuntimeException('quota_unknown');
                $after = $inspector->inspect($project);
                $result['after_bytes'] = $after['size_bytes'];
                $result['reclaimed_bytes'] = max(0, $result['size_bytes'] - $after['size_bytes']);
            }
            if ($this->option('apply') && ! $started) {
                $lease->release(); $lease = null;
                $lease = $report->beginExecution();
                if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            }
            $record['status'] = $this->option('apply') ? 'completed' : 'dry_run';
            $record['after_bytes'] = $result['after_bytes'] ?? $result['size_bytes'];
            $record['actual_reclaimed_bytes'] = $result['reclaimed_bytes'];
            $record['finished_at'] = gmdate('c');
            $audit->write($record);
            $result['run_id'] = $record['id'];
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $allowed = ['unsafe_project', 'quota_unknown', 'filesystem_unknown', 'filesystem_full', 'database_unknown', 'database_full', 'memory_limit', 'configuration', 'unsafe_cache_parent', 'unsafe_cache', 'unsafe_cache_entry', 'composer_config_command_failed', 'composer_config_cache_dir', 'composer_config_cache_files_dir', 'composer_config_cache_repo_dir', 'composer_config_cache_vcs_dir', 'cache_measurement', 'composer_home', 'unsafe_composer_home', 'composer_clear_failed', 'build_lock_busy', 'unsafe_report_lock', 'unsafe_build_lock', 'audit_write', 'audit_sync', 'unsafe_private_directory'];
            $reason = in_array($exception->getMessage(), $allowed, true) ? $exception->getMessage() : 'unexpected_error';
            // A failed or timed-out clear may have removed some cache entries.
            // Refresh and record only if both locks can be reacquired safely.
            if (is_array($record)) {
                try {
                    if (! $handle) $handle = $lock->acquire();
                    if ($handle && ! $lease) $lease = $report->beginExecution();
                    if ($handle && $lease && $lease->isActiveFor(config('financial_automation.quota_report_path'))) {
                        $record['status'] = 'interrupted';
                        $record['failure_reason'] = $reason;
                        $record['finished_at'] = gmdate('c');
                        $audit->write($record);
                    }
                } catch (Throwable $recoveryException) { /* The existing running record remains for inspection. */ }
            }
            $this->error(($started ? 'Composer cache cleanup stopped; it may be partial.' : 'Composer cache operation failed; no files were removed.').' ('.$reason.')');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            if ($handle) $lock->release($handle);
        }
    }
}
