<?php

namespace App\Services;

use App\Console\Commands\SyncFinancialSnapshots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Bounded work performed only while the discovery lock and quota lease are held. */
class FinancialFiscalReview
{
    public function closingMonth(object $event): ?int
    {
        if (! Schema::hasTable('financial_fiscal_reviews')) return null;
        $review = DB::table('financial_fiscal_reviews')->where('event_id', $event->id)->where('status', 'verified')->whereNotNull('verified_at')->first();
        if (! $review) return null;
        $classification = app(FinancialDisclosureClassifier::class)->classify($event->detail_type, $event->report_name, $event->remarks, 12);
        if ($classification['status'] !== 'candidate') return null;
        $months = ['11013' => 3, '11012' => 6, '11014' => 9, '11011' => 12];
        $end = CarbonImmutable::create($classification['year'], $months[$classification['report']], 1)->endOfMonth()->toDateString();
        if ($review->period_source !== 'dart_multi_accounts' || $review->evidence_receipt !== $event->receipt || $review->period_start !== sprintf('%04d-01-01', $classification['year']) || $review->period_end !== $end) return null;
        $observation = DB::table('financial_fiscal_observations')->where('id', $review->observation_id)->where('corp_code', $event->corp_code)->first();
        $latest = DB::table('financial_fiscal_observations')->where('corp_code', $event->corp_code)->orderByDesc('id')->first();
        $age = config('financial_automation.discovery_fiscal_max_age_days');
        if (! ctype_digit((string) $age) || (int) $age < 1 || (int) $age > 365 || ! $observation || ! $latest ||
            $observation->source !== 'dart_company' || $latest->source !== 'dart_company' || (int) $observation->closing_month !== 12 || (int) $latest->closing_month !== 12 ||
            CarbonImmutable::parse($latest->observed_at)->lt(now()->subDays((int) $age))) return null;
        return 12;
    }

    /** Returns an error on provider/resource failure; no more than the configured calls are made. */
    public function run(DartReadService $dart, FinancialAutomationStorageGuard $guard, FinancialDisclosureClassifier $classifier): ?string
    {
        if (! Schema::hasTable('financial_fiscal_reviews') || ! Schema::hasTable('financial_discovery_provider_state')) return 'configuration';
        $calls = config('financial_automation.discovery_review_calls');
        $limit = config('financial_automation.discovery_review_limit');
        $age = config('financial_automation.discovery_fiscal_max_age_days');
        $maxAttempts = config('financial_automation.max_attempts');
        $delay = config('financial_automation.retry_seconds');
        $limitDelay = config('financial_automation.limit_wait_seconds');
        foreach ([$calls, $limit, $age, $maxAttempts, $delay, $limitDelay] as $v) if (! ctype_digit((string) $v)) return 'configuration';
        if ((int) $calls < 1 || (int) $calls > 20 || (int) $limit < 1 || (int) $limit > 100 || (int) $age < 1 || (int) $age > 365 || (int) $maxAttempts < 1 || (int) $maxAttempts > 20 || (int) $delay < 1 || (int) $delay > 604800 || (int) $limitDelay < 1 || (int) $limitDelay > 604800) return 'configuration';
        if (DB::table('financial_discovery_provider_state')->where('id', 1)->where('available_at', '>', now())->exists()) return null;
        if (DB::table('financial_automation_jobs')->where('error_code', 'limit')->where(fn ($q) => $q->where('status', 'failed')->orWhere(fn ($w) => $w->where('status', 'waiting')->where('available_at', '>', now())))->exists()) return null;
        if (DB::table('financial_auto_targets')->where('reason', 'limit')->where(fn ($q) => $q->where('status', 'held')->orWhere('available_at', '>', now()))->exists()) return null;

        $events = DB::table('financial_disclosure_events as e')
            ->join('companies as c', 'c.corp_code', '=', 'e.corp_code')
            ->leftJoin('financial_fiscal_reviews as v', 'v.event_id', '=', 'e.id')
            ->where('c.is_active', true)->where('c.is_krx_listed', true)
            ->where(fn ($q) => $q->whereIn('e.reason', ['fiscal_period_unknown', 'company_missing'])->orWhere(fn ($candidate) => $candidate->where('e.status', 'candidate')->whereExists(fn ($target) => $target->selectRaw('1')->from('financial_auto_targets as t')->whereColumn('t.event_id', 'e.id')->whereIn('t.status', ['ready', 'held', 'running']))))
            ->where(fn ($q) => $q->whereNull('v.event_id')->orWhere(fn ($v) => $v->where('v.status', 'pending')->where(fn ($a) => $a->whereNull('v.available_at')->orWhere('v.available_at', '<=', now())))
                ->orWhere(fn ($v) => $v->where('v.status', 'verified')->whereNotExists(function ($o) use ($age) {
                    $o->selectRaw('1')->from('financial_fiscal_observations as o')->whereColumn('o.corp_code', 'e.corp_code')->where('o.closing_month', 12)->where('o.observed_at', '>=', now()->subDays((int) $age))
                        ->whereRaw('o.id = (select max(i.id) from financial_fiscal_observations i where i.corp_code = e.corp_code)');
                })))
            ->orderBy('e.id')->limit((int) $limit)->get(['e.*']);
        $remaining = (int) $calls;
        foreach ($events as $event) {
            if ($remaining < 1) break;
            if ($problem = $guard->check()) return $problem;
            $classification = $classifier->classify($event->detail_type, $event->report_name, $event->remarks, 12);
            if ($classification['status'] !== 'candidate') {
                $this->save($event->id, 0, 'exhausted', null);
                DB::transaction(fn () => app(FinancialAutoTargetAssessment::class)->assess($event->id, $dart, $classifier));
                continue;
            }
            $observation = DB::table('financial_fiscal_observations')->where('corp_code', $event->corp_code)->where('observed_at', '>=', now()->subDays((int) $age))->orderByDesc('id')->first();
            $review = DB::table('financial_fiscal_reviews')->where('event_id', $event->id)->first();
            $attempt = (int) ($review->attempts ?? 0) + 1;
            try {
                if (! $observation) {
                    $remaining--;
                    $info = $dart->discoveryCompany($event->corp_code);
                    if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                    $month = $info['acc_mt'] ?? null;
                    if (! is_string($month) || ! preg_match('/\A(?:0[1-9]|1[0-2])\z/', $month)) throw new DartReadException('invalid_response');
                    $id = DB::table('financial_fiscal_observations')->insertGetId(['corp_code' => $event->corp_code, 'closing_month' => (int) $month, 'source' => 'dart_company', 'observed_at' => now()]);
                    $observation = DB::table('financial_fiscal_observations')->find($id);
                }
                if ((int) $observation->closing_month !== 12) {
                    $this->save($event->id, $attempt, 'exhausted', $observation->id);
                    DB::transaction(fn () => app(FinancialAutoTargetAssessment::class)->assess($event->id, $dart, $classifier));
                    continue;
                }
                if ($remaining < 1) break;
                if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                $remaining--;
                $key = config('services.dart.key');
                if (! is_string($key) || trim($key) === '') throw new DartReadException('configuration');
                $rows = app(SyncFinancialSnapshots::class)->fetch($key, [$event->corp_code], $classification['year'], $classification['report'], 1);
                if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                if (! $this->matchesPeriod($rows, $event, $classification['year'], $classification['report'])) {
                    $this->save($event->id, $attempt, $attempt >= (int) $maxAttempts ? 'exhausted' : 'pending', $observation->id, now()->addSeconds((int) $delay));
                    continue;
                }
                DB::transaction(function () use ($event, $dart, $classifier, $attempt, $observation, $guard, $classification) {
                    $this->save($event->id, $attempt, 'verified', $observation->id, null, now());
                    $months = ['11013' => 3, '11012' => 6, '11014' => 9, '11011' => 12];
                    DB::table('financial_fiscal_reviews')->where('event_id', $event->id)->update(['period_source' => 'dart_multi_accounts', 'period_start' => sprintf('%04d-01-01', $classification['year']), 'period_end' => CarbonImmutable::create($classification['year'], $months[$classification['report']], 1)->endOfMonth()->toDateString(), 'evidence_receipt' => $event->receipt]);
                    app(FinancialAutoTargetAssessment::class)->assess($event->id, $dart, $classifier);
                    if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                });
            } catch (Throwable $exception) {
                $reason = $exception instanceof FinancialAutomationResourceException || $exception instanceof DartReadException ? $exception->reason : $exception->getMessage();
                if ($exception instanceof FinancialAutomationResourceException) return $reason;
                if (! in_array($reason, ['limit', 'upstream_limit', 'unavailable', 'upstream_unavailable', 'timeout', 'invalid_response', 'configuration'], true)) $reason = 'unexpected';
                $isLimit = in_array($reason, ['limit', 'upstream_limit'], true);
                $this->save($event->id, $attempt, $attempt >= (int) $maxAttempts ? 'exhausted' : 'pending', $observation->id ?? null, now()->addSeconds($isLimit ? (int) $limitDelay : (int) $delay));
                if ($isLimit) DB::table('financial_discovery_provider_state')->updateOrInsert(['id' => 1], ['available_at' => now()->addSeconds((int) $limitDelay)]);
                return $reason;
            }
        }
        return null;
    }

    private function save(int $eventId, int $attempts, string $status, ?int $observationId, $availableAt = null, $verifiedAt = null): void
    {
        DB::table('financial_fiscal_reviews')->updateOrInsert(['event_id' => $eventId], ['attempts' => $attempts, 'status' => $status, 'observation_id' => $observationId, 'available_at' => $availableAt, 'verified_at' => $verifiedAt, 'updated_at' => now()]);
    }

    /** The source rows must identify this receipt and its actual calendar-year period. */
    public function matchesPeriod(array $rows, object $event, int $year, string $report): bool
    {
        $months = ['11013' => 3, '11012' => 6, '11014' => 9, '11011' => 12];
        if (! isset($months[$report])) return false;
        $periodEnd = CarbonImmutable::create($year, $months[$report], 1)->endOfMonth();
        if (! is_string($event->received_on) || $event->received_on < $periodEnd->toDateString() || substr($event->receipt, 0, 8) !== str_replace('-', '', $event->received_on)) return false;
        $end = $periodEnd->format('Y.m.d');
        $period = sprintf('%04d.01.01 ~ %s', $year, $end);
        $matched = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ($row['corp_code'] ?? null) !== $event->corp_code || (string) ($row['bsns_year'] ?? '') !== (string) $year || ($row['reprt_code'] ?? null) !== $report || ($row['rcept_no'] ?? null) !== $event->receipt || ! in_array($row['fs_div'] ?? null, ['CFS', 'OFS'], true)) return false;
            $name = $row['account_nm'] ?? null;
            $scope = $row['fs_div'];
            if ($name === '매출액' && in_array($row['sj_div'] ?? null, ['IS', 'CIS'], true)) {
                if (trim((string) ($row['thstrm_dt'] ?? '')) !== $period) return false;
                $matched[$scope]['income'] = true;
            }
            if ($name === '자산총계' && ($row['sj_div'] ?? null) === 'BS') {
                if (trim((string) ($row['thstrm_dt'] ?? '')) !== $end.' 현재') return false;
                $matched[$scope]['balance'] = true;
            }
        }
        foreach ($matched as $scope) if (! empty($scope['income']) && ! empty($scope['balance'])) return true;
        return false;
    }
}
