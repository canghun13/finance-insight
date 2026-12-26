<?php

namespace App\Console\Commands;

use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\FinancialSnapshotMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $lease = null;
        try {
            try { $lease = app(\App\Services\FinancialAccountStorageReport::class)->beginExecution(); }
            catch (Throwable $exception) { $this->error('quota_unknown'); return self::FAILURE; }
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) return self::FAILURE;
            if (Schema::hasTable('financial_discovery_provider_state') && DB::table('financial_discovery_provider_state')->where('id', 1)->where('available_at', '>', now())->exists()) return self::SUCCESS;
            // A provider-wide rate limit must not be bypassed by switching queues.
            if (DB::table('financial_automation_jobs')->where('error_code', 'limit')->where(function ($q) { $q->where('status', 'failed')->orWhere(function ($w) { $w->where('status', 'waiting')->where('available_at', '>', now()); }); })->exists()) return self::SUCCESS;
            if (Schema::hasTable('financial_auto_targets') && DB::table('financial_auto_targets')->where('reason', 'limit')->where(function ($q) { $q->where('status', 'held')->orWhere('available_at', '>', now()); })->exists()) return self::SUCCESS;
            $job = DB::table('financial_automation_jobs')->whereIn('status', ['ready', 'waiting', 'running'])
                ->where(function ($query) { $query->whereNull('available_at')->orWhere('available_at', '<=', now()); })
                ->orderBy('updated_at')->orderBy('id')->first();
            $discoveryReadyAt = null;
            if (Schema::hasColumn('financial_sync_runs', 'target_mode') && Schema::hasTable('financial_auto_targets')) {
                $eligibleRun = DB::table('financial_sync_runs as r')->where('r.target_mode', 'discovery')->whereIn('r.status', ['running', 'paused', 'interrupted'])
                    ->whereNotExists(function ($q) {
                        $q->selectRaw('1')->from('financial_auto_targets as t')->whereColumn('t.run_id', 'r.id')->whereColumn('t.company_id', '>', 'r.last_company_id')
                            ->where(function ($blocked) { $blocked->where('t.status', 'held')->orWhere('t.available_at', '>', now()); });
                    })->orderBy('r.updated_at')->orderBy('r.id')->first(['r.updated_at']);
                $readyTarget = DB::table('financial_auto_targets')->where('status', 'ready')->whereNull('run_id')->orderBy('updated_at')->orderBy('id')->first(['updated_at']);
                $discoveryReadyAt = $eligibleRun->updated_at ?? $readyTarget->updated_at ?? null;
            }
            $chooseDiscovery = false;
            if ($job && $discoveryReadyAt !== null && $job->updated_at !== null) {
                if ($discoveryReadyAt === $job->updated_at) {
                    try { $chooseDiscovery = app(\App\Services\FinancialQueueTieBreaker::class)->choose($handle); }
                    catch (Throwable $exception) {
                        $this->error('Unable to persist queue selection.'); return self::FAILURE;
                    }
                } else {
                    $chooseDiscovery = $discoveryReadyAt < $job->updated_at;
                }
            }
            if ($chooseDiscovery) {
                if (($problem = $guard->check()) !== null) { $this->error($problem); return self::FAILURE; }
                return $this->runDiscoveryTargets($guard, $mapper, $config, $lease);
            }
            if (! $job) {
                if (! Schema::hasColumn('financial_sync_runs', 'target_mode') || ! Schema::hasTable('financial_auto_targets')) return self::SUCCESS;
                return $this->runDiscoveryTargets($guard, $mapper, $config, $lease);
            }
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
                $result = app(SyncFinancialSnapshots::class)->runManaged($job->id, $config['max_batches'], $mapper, $this->output, $guard, $lease);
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
            if ($error === 'configuration' && $guard->check() === 'configuration') return $this->finish($job->id, 'paused', $error);
            if (in_array($error, ['quota_unknown', 'quota_full', 'filesystem_unknown', 'filesystem_full', 'database_unknown', 'database_full', 'memory_limit'], true)) return $this->finish($job->id, 'paused', $error);
            if (in_array($error, ['unavailable', 'limit'], true) && $job->attempts < $config['max_attempts']) {
                $delay = $error === 'limit' ? $config['limit_wait_seconds'] : $config['retry_seconds'];
                DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                    'status' => 'waiting', 'error_code' => $error, 'available_at' => now()->addSeconds($delay), 'updated_at' => now(),
                ]);
                return self::FAILURE;
            }
            return $this->finish($job->id, 'failed', $error);
        } finally { if ($lease) $lease->release(); $lock->release($handle); }
    }

    private function runDiscoveryTargets(FinancialAutomationStorageGuard $guard, FinancialSnapshotMapper $mapper, array $config, \App\Services\FinancialStorageReportLease $lease): int
    {
        $run = DB::table('financial_sync_runs as r')->where('r.target_mode', 'discovery')->whereIn('r.status', ['running', 'paused', 'interrupted'])
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('financial_auto_targets as t')->whereColumn('t.run_id', 'r.id')->whereColumn('t.company_id', '>', 'r.last_company_id')
                    ->where(function ($blocked) { $blocked->where('t.status', 'held')->orWhere('t.available_at', '>', now()); });
            })->orderBy('r.updated_at')->orderBy('r.id')->select('r.*')->first();
        if (! $run) {
            if (($problem = $guard->check()) !== null) { $this->error($problem); return self::FAILURE; }
            $run = DB::transaction(function () {
                $first = DB::table('financial_auto_targets')->where('status', 'ready')->whereNull('run_id')->orderBy('id')->lockForUpdate()->first();
                if (! $first) return null;
                $targets = DB::table('financial_auto_targets')->where('year', $first->year)->where('report', $first->report)->where('status', 'ready')->whereNull('run_id')->orderBy('id')->limit(1000)->lockForUpdate()->get();
                $ids = [];
                foreach ($targets as $target) {
                    $company = DB::table('companies')->find($target->company_id);
                    $event = DB::table('financial_disclosure_events')->find($target->event_id);
                    $reason = ! $company || ! $company->is_active || ! $company->is_krx_listed ? 'company_unavailable' : (! $event || $event->status !== 'candidate' ? 'event_unavailable' : (app(\App\Services\FinancialFiscalReview::class)->closingMonth($event) !== 12 ? 'fiscal_period_unknown' : app(\App\Services\FinancialAutoTargetAssessment::class)->reason($company, (int) $target->year, $target->report)));
                    if ($reason) DB::table('financial_auto_targets')->where('id', $target->id)->update(['status' => 'held', 'reason' => $reason, 'updated_at' => now()]);
                    else $ids[] = $target->id;
                }
                if (! $ids) return null;
                $id = DB::table('financial_sync_runs')->insertGetId(['year' => $first->year, 'report' => $first->report, 'status' => 'running', 'target_mode' => 'discovery', 'target_limit' => count($ids), 'krx_listed_only' => true, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('financial_auto_targets')->whereIn('id', $ids)->whereNull('run_id')->update(['run_id' => $id, 'status' => 'running', 'updated_at' => now()]);
                return DB::table('financial_sync_runs')->find($id);
            });
        }
        if (! $run) return self::SUCCESS;
        if (($problem = $guard->check()) !== null) { $this->error($problem); return self::FAILURE; }
        $pending = DB::table('financial_auto_targets')->where('run_id', $run->id)->where('company_id', '>', $run->last_company_id);
        if ((clone $pending)->where('status', 'held')->exists()) return self::SUCCESS;
        if ((clone $pending)->whereNotNull('available_at')->where('available_at', '>', now())->exists()) return self::SUCCESS;
        if ((clone $pending)->where('attempts', '>=', $config['max_attempts'])->exists()) {
            (clone $pending)->update(['status' => 'held', 'reason' => 'recovery_exhausted', 'available_at' => null, 'updated_at' => now()]);
            DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => 'recovery_exhausted', 'updated_at' => now()]);
            return self::FAILURE;
        }
        (clone $pending)->increment('attempts', 1, ['available_at' => null, 'updated_at' => now()]);
        try { $result = app(SyncFinancialSnapshots::class)->runDiscovery($run->id, $config['max_batches'], $mapper, $this->output, $guard, $lease); }
        catch (Throwable $exception) {
            DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => 'unexpected', 'updated_at' => now()]);
            $result = self::FAILURE;
        }
        $current = DB::table('financial_sync_runs')->find($run->id);
        $remaining = DB::table('financial_auto_targets')->where('run_id', $run->id)->where('company_id', '>', $current->last_company_id);
        if ($result === 2) {
            (clone $remaining)->where('attempts', '>', 0)->decrement('attempts');
            $this->error('Collector is busy.');
            return self::FAILURE;
        }
        if ($result === self::SUCCESS) {
            $remaining->update(['attempts' => 0, 'available_at' => null, 'reason' => null, 'updated_at' => now()]);
            return self::SUCCESS;
        }
        $error = $current->error_code ?? 'unexpected';
        if (in_array($error, ['unavailable', 'limit'], true) && ! (clone $remaining)->where('attempts', '>=', $config['max_attempts'])->exists()) {
            $delay = $error === 'limit' ? $config['limit_wait_seconds'] : $config['retry_seconds'];
            $remaining->update(['reason' => $error, 'available_at' => now()->addSeconds($delay), 'updated_at' => now()]);
        } else {
            $remaining->update(['status' => 'held', 'reason' => $error, 'available_at' => null, 'updated_at' => now()]);
        }
        return self::FAILURE;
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
