<?php

namespace App\Console\Commands;

use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\FinancialSnapshotMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunFinancialAutomation extends Command
{
    protected $signature = 'dart:automation-run';
    protected $description = 'Run at most one eligible financial automation job.';

    public function handle(FinancialAutomationLock $lock, FinancialAutomationStorageGuard $guard, FinancialSnapshotMapper $mapper): int
    {
        if (! config('financial_automation.enabled')) { $this->info('Financial automation is disabled.'); return self::SUCCESS; }
        $config = [];
        foreach (['max_batches', 'max_attempts', 'retry_seconds', 'limit_wait_seconds'] as $name) {
            $value = config('financial_automation.'.$name);
            if (! ctype_digit((string) $value) || (int) $value < 1 || (int) $value > 604800) {
                $this->error('Invalid automation configuration.'); return self::FAILURE;
            }
            $config[$name] = (int) $value;
        }
        // Bound one invocation even if a configuration value is accidentally too large.
        if ($config['max_batches'] > 10 || $config['max_attempts'] > 20) return self::FAILURE;
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Automation is busy.'); return self::FAILURE; }
        try {
            $job = DB::table('financial_automation_jobs')->whereIn('status', ['ready', 'waiting', 'running'])
                ->where(function ($query) { $query->whereNull('available_at')->orWhere('available_at', '<=', now()); })
                ->orderBy('id')->first();
            if (! $job) return self::SUCCESS;
            $run = $job->run_id === null ? null : DB::table('financial_sync_runs')->find($job->run_id);
            if ($job->run_id !== null && ! $run) return $this->finish($job->id, 'failed', 'run_missing');
            if ($run && $run->status === 'completed') return $this->finishCompletedRun($job->id, $run);
            if ($job->attempts >= $config['max_attempts']) return $this->finish($job->id, 'failed', 'recovery_exhausted');
            if (($problem = $guard->check()) !== null) return $this->finish($job->id, 'paused', $problem);
            if (! is_string(config('services.dart.key')) || trim(config('services.dart.key')) === '') return $this->finish($job->id, 'failed', 'configuration');
            DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                'status' => 'running', 'attempts' => $job->attempts + 1, 'available_at' => null, 'updated_at' => now(),
            ]);
            try {
                $result = app(SyncFinancialSnapshots::class)->runManaged($job->id, $config['max_batches'], $mapper, $this->output, $guard);
            } catch (Throwable $exception) {
                return $this->finish($job->id, 'failed', 'unexpected');
            }
            if ($result === 2) {
                DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                    'status' => 'ready', 'attempts' => $job->attempts, 'error_code' => 'lock_busy', 'updated_at' => now(),
                ]);
                $this->error('Collector is busy.'); return self::FAILURE;
            }
            $job = DB::table('financial_automation_jobs')->find($job->id);
            $run = $job->run_id === null ? null : DB::table('financial_sync_runs')->find($job->run_id);
            if ($result === self::SUCCESS && $run && $run->status === 'completed') return $this->finishCompletedRun($job->id, $run);
            if ($result === self::SUCCESS && $run && $run->status === 'paused') return $this->finish($job->id, 'ready', null);
            $error = $run->error_code ?? 'unexpected';
            if (in_array($error, ['quota_unknown', 'quota_full', 'filesystem_unknown', 'filesystem_full', 'database_unknown', 'database_full', 'memory_limit'], true)) return $this->finish($job->id, 'paused', $error);
            if (in_array($error, ['unavailable', 'limit'], true) && $job->attempts < $config['max_attempts']) {
                $delay = $error === 'limit' ? $config['limit_wait_seconds'] : $config['retry_seconds'];
                DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                    'status' => 'waiting', 'error_code' => $error, 'available_at' => now()->addSeconds($delay), 'updated_at' => now(),
                ]);
                return self::FAILURE;
            }
            return $this->finish($job->id, 'failed', $error);
        } finally { $lock->release($handle); }
    }

    private function finishCompletedRun(int $jobId, object $run): int
    {
        // Per-company data errors remain in financial_sync_failures for inspection.
        if ((int) $run->failed > 0) return $this->finish($jobId, 'failed', 'data_error');
        return $this->finish($jobId, 'completed', null);
    }

    private function finish(int $id, string $status, ?string $error): int
    {
        DB::table('financial_automation_jobs')->where('id', $id)->update([
            'status' => $status, 'error_code' => $error, 'available_at' => null,
            'attempts' => in_array($status, ['ready', 'completed'], true) ? 0 : DB::raw('attempts'), 'updated_at' => now(),
        ]);
        return in_array($status, ['ready', 'completed'], true) ? self::SUCCESS : self::FAILURE;
    }
}
