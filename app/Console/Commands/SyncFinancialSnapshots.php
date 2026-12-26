<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\FinancialSnapshotMapper;
use App\Services\FinancialAutomationResourceException;
use App\Services\QuarterlyMetrics;
use App\Services\RebuildFourthQuarter;
use App\Services\QuarterlyScreenerIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncFinancialSnapshots extends Command
{
    protected $signature = 'dart:sync-financials {--year=* : 사업연도, 기본 2025 및 2024} {--report= : 보고서 코드, 기본 11011} {--limit= : 최대 기업 수} {--corp-code= : 특정 기업의 고유번호} {--resume= : 중단된 수집 실행 번호} {--krx-listed : KRX 현재 상장기업만 수집} {--max-batches= : 이번 실행의 최대 배치 수}';
    protected $description = '순차적으로 연간·분기 주요계정을 수집합니다';

    public function handle(FinancialSnapshotMapper $mapper): int
    {
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) { $this->error('수집 잠금을 획득하지 못했습니다.'); return self::FAILURE; }
        try {
            $formatGuard = new \App\Services\FinancialSortKeyContext();
            unset($formatGuard);
            $key = config('services.dart.key');
            if (! is_string($key) || trim($key) === '') { $this->error('DART 인증키 설정이 필요합니다.'); return self::FAILURE; }
            $years = $this->option('year') ?: [2025, 2024];
            $limit = $this->option('limit'); $code = $this->option('corp-code'); $resume = $this->option('resume');
            $report = $this->option('report') ?? '11011';
            $maxBatches = $this->option('max-batches');
            if (($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1 || (int) $limit > 100000)) ||
                ($maxBatches !== null && (! ctype_digit((string) $maxBatches) || (int) $maxBatches < 1 || (int) $maxBatches > 100000)) ||
                ($code !== null && ! preg_match('/\A\d{8}\z/', $code)) ||
                ($resume !== null && (! ctype_digit((string) $resume) || (int) $resume < 1)) ||
                ! in_array($report, ['11011', '11013', '11012', '11014'], true) ||
                array_filter($years, fn ($year) => ! ctype_digit((string) $year) || (int) $year < 2015 || (int) $year > (int) now()->year)) {
                $this->error('수집 옵션을 확인해 주세요.'); return self::FAILURE;
            }
            if ($resume !== null) {
                if ($this->option('year') || $this->option('report') !== null || $limit !== null || $code !== null || $this->option('krx-listed')) { $this->error('재개 시 다른 수집 옵션은 지정할 수 없습니다.'); return self::FAILURE; }
                $run = DB::table('financial_sync_runs')->find((int) $resume);
                if (! $run || ! in_array($run->status, ['interrupted', 'running', 'paused'], true)) { $this->error('재개할 수 없는 수집 번호입니다.'); return self::FAILURE; }

                if (($run->target_mode ?? 'standard') !== 'standard') {
                    $this->error('기업별 자동 수집 실행은 수동으로 재개할 수 없습니다.');
                    return self::FAILURE;
                }

                if (Schema::hasTable('financial_automation_jobs') && DB::table('financial_automation_jobs')->where('run_id', $run->id)->exists()) {
                    $this->error('자동 작업에 연결된 실행은 자동 작업 명령으로 관리해야 합니다.'); return self::FAILURE;
                }
                return $this->collect($mapper, $key, $run, $maxBatches === null ? null : (int) $maxBatches);
            }
            if ($maxBatches !== null && count(array_unique($years)) !== 1) { $this->error('--max-batches 사용 시 사업연도 하나를 명시해야 합니다.'); return self::FAILURE; }
            foreach (array_unique($years) as $year) {
                $id = DB::table('financial_sync_runs')->insertGetId(['year' => (int) $year, 'report' => $report, 'status' => 'running', 'target_limit' => $limit === null ? null : (int) $limit, 'corp_code' => $code, 'krx_listed_only' => (bool) $this->option('krx-listed'), 'created_at' => now(), 'updated_at' => now()]);
                if ($this->collect($mapper, $key, DB::table('financial_sync_runs')->find($id), $maxBatches === null ? null : (int) $maxBatches) !== self::SUCCESS) return self::FAILURE;
            }
            return self::SUCCESS;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Called only by the automation worker; 2 means the shared collector lock is busy. */
    public function runManaged(int $jobId, int $maxBatches, FinancialSnapshotMapper $mapper, \Illuminate\Console\OutputStyle $output, \App\Services\FinancialAutomationStorageGuard $guard, ?\App\Services\FinancialStorageReportLease $lease = null): int
    {
        if (! $lease || ! $lease->isActiveFor(config('financial_automation.quota_report_path'))) return self::FAILURE;
        $this->output = $output;
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $lock) return 2;
        if (! flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return 2; }
        try {
            $formatGuard = new \App\Services\FinancialSortKeyContext();
            unset($formatGuard);
            $key = config('services.dart.key');
            if (! is_string($key) || trim($key) === '') return self::FAILURE;
            $run = DB::transaction(function () use ($jobId) {
                $job = DB::table('financial_automation_jobs')->where('id', $jobId)->lockForUpdate()->first();
                if (! $job || $job->status !== 'running') throw new \RuntimeException('job_state');
                if ($job->run_id === null) {
                    $id = DB::table('financial_sync_runs')->insertGetId([
                        'year' => $job->year, 'report' => $job->report, 'status' => 'running',
                        'krx_listed_only' => $job->krx_listed_only, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('financial_automation_jobs')->where('id', $jobId)->update(['run_id' => $id, 'updated_at' => now()]);
                } else {
                    $id = $job->run_id;
                }
                return DB::table('financial_sync_runs')->find($id);
            });
            if (! $run) throw new \RuntimeException('run_missing');
            if (($run->target_mode ?? 'standard') !== 'standard') throw new \RuntimeException('run_target_mode');
            if ($run->status === 'completed') return self::SUCCESS;
            if (! in_array($run->status, ['running', 'paused', 'interrupted'], true)) return self::FAILURE;
            return $this->collect($mapper, $key, $run, $maxBatches, $guard);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Caller holds the automation lock; the collector lock also excludes manual runs. */
    public function runDiscovery(int $runId, int $maxBatches, FinancialSnapshotMapper $mapper, \Illuminate\Console\OutputStyle $output, \App\Services\FinancialAutomationStorageGuard $guard, ?\App\Services\FinancialStorageReportLease $lease = null): int
    {
        if (! $lease || ! $lease->isActiveFor(config('financial_automation.quota_report_path'))) return self::FAILURE;
        $this->output = $output;
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $lock) return 2;
        if (! flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return 2; }
        try {
            $formatGuard = new \App\Services\FinancialSortKeyContext(); unset($formatGuard);
            $key = config('services.dart.key');
            $run = DB::table('financial_sync_runs')->find($runId);
            if (! $run || ($run->target_mode ?? null) !== 'discovery' || ! is_string($key) || trim($key) === '') return self::FAILURE;
            if ($run->status === 'completed') return self::SUCCESS;
            if (! in_array($run->status, ['running', 'paused', 'interrupted'], true)) return self::FAILURE;
            foreach (DB::table('financial_auto_targets')->where('run_id', $runId)->where('company_id', '>', $run->last_company_id)->get() as $target) {
                $company = DB::table('companies')->find($target->company_id);
                $event = DB::table('financial_disclosure_events')->find($target->event_id);
                $problem = ! $company || ! $company->is_active || ! $company->is_krx_listed ? 'company_unavailable' : (! $event || $event->status !== 'candidate' ? 'event_unavailable' : (app(\App\Services\FinancialFiscalReview::class)->closingMonth($event) !== 12 ? 'fiscal_period_unknown' : app(\App\Services\FinancialAutoTargetAssessment::class)->reason($company, (int) $run->year, $run->report, $runId)));
                if ($problem) {
                    DB::table('financial_auto_targets')->where('id', $target->id)->update(['status' => 'held', 'reason' => $problem, 'updated_at' => now()]);
                    DB::table('financial_sync_runs')->where('id', $runId)->update(['status' => 'interrupted', 'error_code' => $problem, 'updated_at' => now()]);
                    return self::FAILURE;
                }
            }
            DB::table('financial_auto_targets')->where('run_id', $runId)->where('company_id', '>', $run->last_company_id)->where('status', 'held')->update(['status' => 'running', 'reason' => null, 'updated_at' => now()]);
            return $this->collect($mapper, $key, $run, $maxBatches, $guard);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function collect(FinancialSnapshotMapper $mapper, string $key, object $run, ?int $maxBatches, ?\App\Services\FinancialAutomationStorageGuard $guard = null): int
    {
        // The target mode migration is optional for existing standard runs.
        if (! property_exists($run, 'target_mode')) $run->target_mode = 'standard';
        if (! in_array($run->report, ['11011', '11013', '11012', '11014'], true)) { $this->error('실행 이력의 보고서 코드가 잘못되었습니다.'); return self::FAILURE; }

        if (! in_array($run->target_mode, ['standard', 'discovery'], true)) {
            $this->error('실행 이력의 수집 유형이 잘못되었습니다.');
            return self::FAILURE;
        }

        if ($run->target_mode === 'discovery') {
            if (! $guard || ! $this->validDiscoveryTargets($run)) {
                DB::table('financial_sync_runs')->where('id', $run->id)->update([
                    'status' => 'interrupted',
                    'error_code' => 'invalid_discovery_targets',
                    'updated_at' => now(),
                ]);
                $this->error('기업별 자동 수집 대상이 유효하지 않습니다.');
                return self::FAILURE;
            }
        }

        $this->info("수집 번호 {$run->id}, {$run->year}년, 보고서 {$run->report}");
        DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'running', 'updated_at' => now()]);
        $batches = 0;
        while (true) {
            if ($guard && ($problem = $guard->check()) !== null) {
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => $problem, 'updated_at' => now()]);
                return self::FAILURE;
            }

            if ($run->target_mode === 'discovery' && ! $this->validDiscoveryTargets($run)) {
                DB::table('financial_sync_runs')->where('id', $run->id)->update([
                    'status' => 'interrupted',
                    'error_code' => 'invalid_discovery_targets',
                    'updated_at' => now(),
                ]);
                return self::FAILURE;
            }

            $remaining = $run->target_limit === null ? 100 : min(100, $run->target_limit - $run->processed);
            if ($remaining <= 0) break;
            $query = $this->companyQuery($run)->orderBy('id')->limit($remaining);
            $companies = $query->get(['id', 'corp_code']);
            if ($companies->isEmpty()) {
                if ($run->target_mode === 'discovery' && $run->processed < $run->target_limit) {
                    DB::table('financial_sync_runs')->where('id', $run->id)->update([
                        'status' => 'interrupted',
                        'error_code' => 'discovery_targets_missing',
                        'updated_at' => now(),
                    ]);
                    $this->error('확정된 기업별 수집 대상을 찾을 수 없습니다.');
                    return self::FAILURE;
                }

                if ($run->corp_code && ! $run->processed) {
                    DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => 'company_missing', 'updated_at' => now()]);
                    $this->error('활성 기업을 찾을 수 없습니다.'); return self::FAILURE;
                }
                break;
            }
            $codes = $companies->pluck('corp_code')->all();
            try { $rows = $this->fetch($key, $codes, $run->year, $run->report); }
            catch (Throwable $exception) {
                $reason = in_array($exception->getMessage(), ['configuration', 'limit', 'unavailable', 'invalid_response'], true) ? $exception->getMessage() : 'unavailable';
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => $reason, 'updated_at' => now()]);

                if ($run->target_mode === 'discovery') {
                    $this->error("기업별 자동 수집 중단: {$reason}. 자동 수집 작업에서 재개해야 합니다.");
                } else {
                    $this->error("수집 중단: {$reason}. --resume={$run->id} 으로 재개할 수 있습니다.");
                }

                return self::FAILURE;
            }
            if ($guard && ($problem = $guard->check()) !== null) {
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => $problem, 'updated_at' => now()]);
                return self::FAILURE;
            }
            $groups = [];
            $yearMismatches = [];

            foreach ($rows as $row) {
                $responseYear = is_array($row) ? ($row['bsns_year'] ?? null) : null;

                if (
                    ! is_array($row) ||
                    ! in_array($row['corp_code'] ?? null, $codes, true) ||
                    (! is_string($responseYear) && ! is_int($responseYear)) ||
                    ! preg_match('/\A\d{4}\z/', (string) $responseYear) ||
                    ($row['reprt_code'] ?? null) !== $run->report ||
                    ! in_array($row['fs_div'] ?? null, ['CFS', 'OFS'], true) ||
                    ! is_string($row['account_nm'] ?? null) ||
                    ! is_string($row['sj_div'] ?? null) ||
                    ! is_string($row['rcept_no'] ?? null) ||
                    ! is_string($row['currency'] ?? null) ||
                    (isset($row['thstrm_amount']) && ! is_string($row['thstrm_amount'])) ||
                    (isset($row['frmtrm_amount']) && ! is_string($row['frmtrm_amount']))
                ) {
                    DB::table('financial_sync_runs')->where('id', $run->id)->update([
                        'status' => 'interrupted',
                        'error_code' => 'invalid_response',
                        'updated_at' => now()
                    ]);

                    $this->error('수집 중단: invalid_response');
                    return self::FAILURE;
                }

                if ((string) $responseYear !== (string) $run->year) {
                    $yearMismatches[$row['corp_code']] = true;
                    continue;
                }

                $groups[$row['corp_code']][$row['fs_div']][] = $row;
            }

            try {
            DB::transaction(function () use ($mapper, $companies, $groups, $yearMismatches, &$run, $guard) {
                foreach ($companies as $index => $company) {
                    if ($guard && $index % 10 === 0 && ($problem = $guard->check()) !== null) {
                        throw new FinancialAutomationResourceException($problem);
                    }
                    foreach (['CFS', 'OFS'] as $scope) {
                        if (isset($yearMismatches[$company->corp_code])) {
                            DB::table('financial_sync_failures')->updateOrInsert(
                                [
                                    'run_id' => $run->id,
                                    'company_id' => $company->id,
                                    'scope' => $scope
                                ],
                                [
                                    'reason' => 'year_mismatch',
                                    'created_at' => now(),
                                    'updated_at' => now()
                                ]
                            );

                            $run->failed++;
                            continue;
                        }

                        $rows = $groups[$company->corp_code][$scope] ?? [];
                        $snapshot = $rows ? $mapper->map($rows, $run->report) : null;
                        if (! $snapshot || ! $snapshot['valid']) {
                            $reason = $rows ? 'invalid_accounts' : 'missing';
                            DB::table('financial_sync_failures')->updateOrInsert(['run_id' => $run->id, 'company_id' => $company->id, 'scope' => $scope], ['reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
                            $reason === 'missing' ? $run->missing++ : $run->failed++;
                            continue;
                        }
                        if ($run->target_mode === 'discovery') {
                            $receipt = DB::table('financial_auto_targets as t')->join('financial_disclosure_events as e', 'e.id', '=', 't.event_id')->where('t.run_id', $run->id)->where('t.company_id', $company->id)->value('e.receipt');
                            if ($receipt !== $snapshot['receipt']) {
                                DB::table('financial_sync_failures')->updateOrInsert(['run_id' => $run->id, 'company_id' => $company->id, 'scope' => $scope], ['reason' => 'receipt_mismatch', 'created_at' => now(), 'updated_at' => now()]);
                                $run->failed++;
                                continue;
                            }
                        }
                        $where = ['company_id' => $company->id, 'year' => $run->year, 'report' => $run->report, 'scope' => $scope];
                        $existing = DB::table('financial_snapshots')->where($where)->first();
                        if ($existing && $existing->receipt && strcmp($snapshot['receipt'], $existing->receipt) < 0) {
                            DB::table('financial_sync_failures')->updateOrInsert(['run_id' => $run->id, 'company_id' => $company->id, 'scope' => $scope], ['reason' => 'older_report', 'created_at' => now(), 'updated_at' => now()]);
                            $run->failed++;
                            continue;
                        }
                        if (! $existing || $snapshot['complete'] || ! $existing->complete) {
                            $periodMetrics = $run->report === '11011' ? null : json_encode(['version' => QuarterlyMetrics::VERSION, 'source' => 'dart', 'metrics' => (new QuarterlyMetrics)->calculate($snapshot['period_accounts'], $snapshot['currency'], $run->report)], JSON_THROW_ON_ERROR);
                            DB::table('financial_snapshots')->updateOrInsert($where, ['currency' => $snapshot['currency'], 'receipt' => $snapshot['receipt'], 'accounts' => json_encode($snapshot['accounts'], JSON_THROW_ON_ERROR), 'period_accounts' => json_encode($snapshot['period_accounts'], JSON_THROW_ON_ERROR), 'period_metrics' => $periodMetrics, 'complete' => $snapshot['complete'], 'calculation_version' => 1, 'collected_at' => now(), 'updated_at' => now(), 'created_at' => $existing->created_at ?? now()] + $snapshot['amounts'] + $snapshot['ratios']);
                            if (in_array($run->report, ['11011', '11014'], true)) {
                                (new RebuildFourthQuarter)->update($company->id, $run->year, $scope);
                            }
                        } elseif ($run->report !== '11011') {
                            // The new response is incomplete: preserve its complete predecessor
                            // and repair only missing or older derived metrics from stored data.
                            $storedMetrics = is_string($existing->period_metrics) ? json_decode($existing->period_metrics, true) : null;
                            $needsMetrics = $existing->period_metrics === null
                                || (is_array($storedMetrics) && is_int($storedMetrics['version'] ?? null)
                                    && $storedMetrics['version'] >= 0 && $storedMetrics['version'] < QuarterlyMetrics::VERSION);
                            $storedAccounts = is_string($existing->period_accounts) ? json_decode($existing->period_accounts, true) : null;
                            if ($needsMetrics && is_array($storedAccounts) && $storedAccounts !== [] && is_string($existing->currency) && trim($existing->currency) !== '') {
                                $calculated = (new QuarterlyMetrics)->calculate($storedAccounts, $existing->currency, $run->report);
                                if ($calculated['quarter'] !== [] && $calculated['cumulative'] !== [] && $calculated['balance'] !== []) {
                                    DB::table('financial_snapshots')->where('id', $existing->id)
                                        ->where('period_accounts', $existing->period_accounts)
                                        ->where('currency', $existing->currency)
                                        ->where('period_metrics', $existing->period_metrics)
                                        ->update(['period_metrics' => json_encode(['version' => QuarterlyMetrics::VERSION, 'source' => 'dart', 'metrics' => $calculated], JSON_THROW_ON_ERROR)]);
                                }
                            }
                        }
                        if ($run->report !== '11011') (new QuarterlyScreenerIndex)->update($company->id, $run->year, $scope, $run->report);
                        if ($snapshot['complete']) $run->success++;
                        else {
                            DB::table('financial_sync_failures')->updateOrInsert(['run_id' => $run->id, 'company_id' => $company->id, 'scope' => $scope], ['reason' => 'incomplete', 'created_at' => now(), 'updated_at' => now()]);
                            $run->missing++;
                        }
                    }
                    if ($run->target_mode === 'discovery') {
                        $failures = DB::table('financial_sync_failures')->where('run_id', $run->id)->where('company_id', $company->id)->pluck('reason')->all();
                        $state = ! $failures ? 'completed' : (count(array_diff($failures, ['missing'])) === 0 ? 'missing' : 'failed');
                        $updated = DB::table('financial_auto_targets')->where('run_id', $run->id)->where('company_id', $company->id)->where('status', 'running')->update(['status' => $state, 'reason' => $failures ? $failures[0] : null, 'updated_at' => now()]);
                        if ($updated !== 1) throw new \RuntimeException('discovery_target_state');
                    }
                    $run->processed++; $run->last_company_id = $company->id;
                }
                if ($guard && ($problem = $guard->check()) !== null) throw new FinancialAutomationResourceException($problem);
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['last_company_id' => $run->last_company_id, 'processed' => $run->processed, 'success' => $run->success, 'missing' => $run->missing, 'failed' => $run->failed, 'updated_at' => now()]);
            });
            } catch (FinancialAutomationResourceException $exception) {
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'interrupted', 'error_code' => $exception->reason, 'updated_at' => now()]);
                return self::FAILURE;
            }
            $this->line("처리 {$run->processed}개 기업 / 성공 {$run->success}, 누락 {$run->missing}, 실패 {$run->failed} (연결·별도 기준)");
            $batches++;
            if ($maxBatches !== null && $batches >= $maxBatches && ($run->target_limit === null || $run->processed < $run->target_limit)) {
                $next = $this->companyQuery($run);
                if ($next->exists()) {
                    DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'paused', 'error_code' => null, 'updated_at' => now()]);

                    if ($run->target_mode === 'discovery') {
                        $this->info("기업별 자동 수집 일시정지: 수집 번호 {$run->id}, 누적 {$run->processed}개 기업.");
                    } else {
                        $this->info("일시정지: 수집 번호 {$run->id}, 누적 {$run->processed}개 기업. 재개: php artisan dart:sync-financials --resume={$run->id} --max-batches={$maxBatches}");
                    }

                    return self::SUCCESS;
                }
            }
            if (! app()->environment('testing')) usleep(250000);
        }

        if ($run->target_mode === 'discovery' && (
            ! $this->validDiscoveryTargets($run) ||
            (int) $run->processed !== (int) $run->target_limit
        )) {
            DB::table('financial_sync_runs')->where('id', $run->id)->update([
                'status' => 'interrupted',
                'error_code' => 'discovery_targets_incomplete',
                'updated_at' => now(),
            ]);
            return self::FAILURE;
        }

        DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'completed', 'error_code' => null, 'updated_at' => now()]);
        return self::SUCCESS;
    }

    private function companyQuery(object $run): \Illuminate\Database\Eloquent\Builder
    {
        $query = Company::where('is_active', true)
            ->where('id', '>', $run->last_company_id);

        if ($run->krx_listed_only) {
            $query->where('is_krx_listed', true);
        }

        if ($run->corp_code) {
            $query->where('corp_code', $run->corp_code);
        }

        if ($run->target_mode === 'discovery') {
            $query->where('is_krx_listed', true)
                ->whereIn('id', function ($targets) use ($run) {
                    $targets->select('company_id')
                        ->from('financial_auto_targets')
                        ->where('run_id', $run->id)
                        ->where('year', $run->year)
                        ->where('report', $run->report);
                });
        } elseif ($run->target_mode !== 'standard') {
            throw new \RuntimeException('run_target_mode');
        }

        return $query;
    }

    private function validDiscoveryTargets(object $run): bool
    {
        if (
            $run->target_mode !== 'discovery' ||
            ! $run->krx_listed_only ||
            $run->corp_code !== null ||
            $run->target_limit === null ||
            (int) $run->target_limit < 1 ||
            (int) $run->processed < 0 ||
            (int) $run->processed > (int) $run->target_limit
        ) {
            return false;
        }

        $targets = DB::table('financial_auto_targets')
            ->where('run_id', $run->id);

        if ((clone $targets)->count() !== (int) $run->target_limit) {
            return false;
        }

        $periodTargets = (clone $targets)
            ->where('year', $run->year)
            ->where('report', $run->report);

        if ((clone $periodTargets)->count() !== (int) $run->target_limit) {
            return false;
        }

        if ((clone $periodTargets)->distinct()->count('company_id') !== (int) $run->target_limit) {
            return false;
        }

        if ((clone $periodTargets)->where(function ($query) use ($run) {
            $query->where(function ($q) use ($run) { $q->where('company_id', '<=', $run->last_company_id)->whereNotIn('status', ['completed', 'missing', 'failed']); })
                ->orWhere(function ($q) use ($run) { $q->where('company_id', '>', $run->last_company_id)->where('status', '!=', 'running'); });
        })->exists()) return false;

        $processed = (clone $periodTargets)
            ->where('company_id', '<=', $run->last_company_id)
            ->count();

        if ($processed !== (int) $run->processed) {
            return false;
        }

        $remaining = (clone $periodTargets)
            ->where('company_id', '>', $run->last_company_id)
            ->count();

        return $this->companyQuery($run)->count() === $remaining;
    }

    public function fetch(string $key, array $codes, int $year, string $report, int $attemptLimit = 3): array
    {
        for ($attempt = 0; $attempt < $attemptLimit; $attempt++) {
            try {
                $response = Http::connectTimeout(3)->timeout(12)->withOptions(['stream' => true, 'allow_redirects' => false])->get('https://opendart.fss.or.kr/api/fnlttMultiAcnt.json', ['crtfc_key' => $key, 'corp_code' => implode(',', $codes), 'bsns_year' => $year, 'reprt_code' => $report]);
                if ($response->status() === 429) throw new \RuntimeException('limit');
                if ($response->serverError()) throw new \RuntimeException('unavailable');
                if (! $response->successful()) throw new \RuntimeException('invalid_response');
                $stream = $response->toPsrResponse()->getBody(); $body = '';
                while (! $stream->eof()) {
                    $chunk = $stream->read(16384);
                    if ($chunk === '' && ! $stream->eof()) throw new \RuntimeException('invalid_response');
                    $body .= $chunk;
                    if (strlen($body) > 8000000) throw new \RuntimeException('invalid_response');
                }
                try {
                    $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (\JsonException $exception) {
                    throw new \RuntimeException('invalid_response');
                }
                $status = $json['status'] ?? null;
                if (in_array($status, ['010', '011', '012', '021', '100', '101', '901'], true)) throw new \RuntimeException('configuration');
                if ($status === '020') throw new \RuntimeException('limit');
                if ($status === '013') return [];
                if (in_array($status, ['800', '900'], true)) throw new \RuntimeException('unavailable');
                if ($status !== '000' || ! isset($json['list']) || ! is_array($json['list']) || ! array_is_list($json['list'])) throw new \RuntimeException('invalid_response');
                return $json['list'];
            } catch (Throwable $exception) {
                $reason = $exception instanceof \RuntimeException && in_array($exception->getMessage(), ['limit', 'configuration', 'invalid_response'], true) ? $exception->getMessage() : 'unavailable';
                if ($reason !== 'unavailable' || $attempt === $attemptLimit - 1) throw new \RuntimeException($reason);
                if (! app()->environment('testing')) usleep(($attempt + 1) * 500000);
            }
        }
        throw new \RuntimeException('unavailable');
    }
}
