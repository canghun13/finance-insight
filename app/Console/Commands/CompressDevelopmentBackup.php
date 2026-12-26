<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

class CompressDevelopmentBackup extends Command
{
    protected $signature = 'storage:compress-backup {target : Explicit backup identifier}';
    protected $description = 'Compress an explicitly allowed backup under the automation lock and storage report lease.';

    public function handle(FinancialAutomationLock $lock, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard): int
    {
        $home = getenv('HOME');
        $targets = [
            'production-pre-v2' => 'finance-insight/storage/app/private/db-backups/finance-insight-production-pre-v2-20261223-063536-d4b2126f.sqlite',
            'development-pre-email-auth' => 'finance-insight-dev/storage/app/private/backups/pre-email-auth-20261224-072237-3f4b7441.sql',
            'shared-financial-export' => 'finance-insight-db-backups/financial-export.json',
            'shared-production-snapshot' => 'finance-insight-db-backups/production-20261221-071032.sqlite',
        ];
        $target = $this->argument('target');
        if (! is_string($home) || $home === '' || realpath($home) !== $home || ! is_string($target) || ! isset($targets[$target])) {
            $this->error('Invalid backup target.');
            return self::FAILURE;
        }
        $path = $home.'/'.$targets[$target];
        $directory = dirname($path);
        if (realpath($directory) !== $directory || (file_exists($path) && (realpath($path) !== $path || ! is_file($path))) || is_link($path)
            || (! file_exists($path) && (realpath($path.'.gz') !== $path.'.gz' || ! is_file($path.'.gz')))) {
            $this->error('Backup path is missing or unsafe.');
            return self::FAILURE;
        }
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Automation is busy.'); return self::FAILURE; }
        $lease = null;
        try {
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $values = $guard->measurements();
            $problem = $guard->check($values);
            // Reclaiming space must remain possible when the quota threshold is crossed.
            if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
            $size = file_exists($path) ? filesize($path) : 0;
            if ($size === false || $values['quota_free_bytes'] === null || $size > PHP_INT_MAX - 1048576
                || $values['quota_free_bytes'] < $size + 1048576 || $values['filesystem_free_bytes'] < $size + 1048576) {
                throw new \RuntimeException('insufficient_temporary_space');
            }
            // The lease has no expiry; the report itself does. Stop the worker
            // before its measurement can become stale, leaving a recovery margin.
            $age = (int) config('financial_automation.quota_report_max_age_seconds');
            $measured = $values['quota_report']['measured_at'] ?? null;
            if (! is_int($measured)) throw new \RuntimeException('quota_unknown');
            $remaining = $age - (time() - $measured) - 1;
            if ($remaining < 1) throw new \RuntimeException('quota_unknown');
            $process = new Process(['python3', base_path('scripts/compress-backup.py'), $path], base_path());
            $process->setTimeout(min(300, $remaining));
            $process->run();
            if (! $process->isSuccessful()) throw new \RuntimeException('compression_failed');
            $lease->release();
            $lease = null;
            $lease = $report->beginExecution();
            $this->info('Backup compressed and storage estimate refreshed.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Backup maintenance failed; check the backup and storage report before retrying.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            $lock->release($handle);
        }
    }
}
