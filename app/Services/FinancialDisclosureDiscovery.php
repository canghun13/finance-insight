<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class FinancialDisclosureDiscovery
{
    public function run(string $type, DartReadService $dart, FinancialAutomationStorageGuard $guard, FinancialDisclosureClassifier $classifier): ?string
    {
        if (! in_array($type, ['A001', 'A002', 'A003'], true)) return 'configuration';
        if (! Schema::hasColumn('financial_discovery_runs', 'response_count')) return 'configuration';
        $initial = config('financial_automation.discovery_start_date');
        $window = config('financial_automation.discovery_window_days');
        $overlap = config('financial_automation.discovery_overlap_days');
        $size = config('financial_automation.discovery_page_size');
        $calls = config('financial_automation.discovery_max_calls');
        foreach ([$window, $overlap, $size, $calls] as $v) if (! ctype_digit((string) $v)) return 'configuration';
        if ((int) $window < 1 || (int) $window > 60 || (int) $overlap >= (int) $window || (int) $size < 1 || (int) $size > 100 || (int) $calls < 1 || (int) $calls > 20) return 'configuration';
        try { $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) $initial); } catch (Throwable $e) { return 'configuration'; }
        if (! $start || $start->format('Y-m-d') !== $initial || $start->greaterThan(CarbonImmutable::yesterday())) return 'configuration';
        $lock = app(FinancialAutomationLock::class); $handle = $lock->acquire();
        if (! $handle) return 'lock_busy';
        $lease = null;
        try {
            try { $lease = app(FinancialAccountStorageReport::class)->beginExecution(); }
            catch (Throwable $exception) { return 'quota_unknown'; }
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) return 'quota_unknown';
            DB::table('financial_discovery_cursors')->insertOrIgnore(['detail_type' => $type, 'created_at' => now(), 'updated_at' => now()]);
            $cursor = DB::table('financial_discovery_cursors')->where('detail_type', $type)->first();
            if ($cursor->active_run_id) {
                $run = DB::table('financial_discovery_runs')->find($cursor->active_run_id);
                if (! $run || $run->detail_type !== $type || $run->status === 'completed') return 'run_invalid';
            } else {
                if ($cursor->completed_through) {
                    $start = CarbonImmutable::parse($cursor->completed_through)->subDays((int) $overlap)->addDay();
                    $minimum = CarbonImmutable::createFromFormat('!Y-m-d', $initial);
                    if ($start->lessThan($minimum)) $start = $minimum;
                }
                $end = $start->addDays((int) $window - 1)->min(CarbonImmutable::yesterday());
                if ($start->greaterThan($end)) return app(FinancialFiscalReview::class)->run($dart, $guard, $classifier);
                $run = DB::transaction(function () use ($type, $start, $end) {
                    $id = DB::table('financial_discovery_runs')->insertGetId(['window_start' => $start->toDateString(), 'window_end' => $end->toDateString(), 'detail_type' => $type, 'response_count' => 0, 'duplicate_count' => 0, 'mismatch_count' => 0, 'candidate_count' => 0, 'held_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('financial_discovery_cursors')->where('detail_type', $type)->update(['active_run_id' => $id, 'updated_at' => now()]);
                    return DB::table('financial_discovery_runs')->find($id);
                });
            }
            for ($i = 0; $i < (int) $calls; $i++) {
                try {
                    if (Schema::hasTable('financial_discovery_provider_state') && DB::table('financial_discovery_provider_state')->where('id', 1)->where('available_at', '>', now())->exists()) return 'upstream_limit';
                    if (DB::table('financial_automation_jobs')->where('error_code', 'limit')->where(fn ($q) => $q->where('status', 'failed')->orWhere(fn ($w) => $w->where('status', 'waiting')->where('available_at', '>', now())))->exists()) return 'upstream_limit';
                    if (DB::table('financial_auto_targets')->where('reason', 'limit')->where(fn ($q) => $q->where('status', 'held')->orWhere('available_at', '>', now()))->exists()) return 'upstream_limit';
                    if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                    $page = $dart->discoveryDisclosures(['bgn_de' => str_replace('-', '', $run->window_start), 'end_de' => str_replace('-', '', $run->window_end), 'pblntf_ty' => 'A', 'pblntf_detail_ty' => $type, 'last_reprt_at' => 'N', 'sort' => 'date', 'sort_mth' => 'asc', 'page_no' => (string) $run->next_page, 'page_count' => (string) $size]);
                    if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                    if ($page !== null && ((int) $page['pagination']['page_no'] !== (int) $run->next_page || (int) $page['pagination']['page_count'] !== (int) $size || (int) $page['pagination']['total_page'] < (int) $run->next_page)) throw new DartReadException('invalid_response');
                    DB::transaction(function () use ($page, $run, $type, $dart, $classifier, $guard) {
                        $counts = ['response_count' => 0, 'duplicate_count' => 0, 'mismatch_count' => 0, 'candidate_count' => 0, 'held_count' => 0];
                        foreach ($page['items'] ?? [] as $row) {
                            $counts['response_count']++;
                            $date = CarbonImmutable::createFromFormat('!Ymd', $row['rcept_dt']);
                            if (! $date || $date->format('Ymd') !== $row['rcept_dt'] || $date->toDateString() < $run->window_start || $date->toDateString() > $run->window_end) throw new DartReadException('invalid_response');
                            $existing = DB::table('financial_disclosure_events')->where('receipt', $row['rcept_no'])->lockForUpdate()->first();
                            if ($existing) $counts['duplicate_count']++;
                            $titleType = $classifier->titleType($row['report_nm']);
                            if ($titleType !== null && $titleType !== $type) {
                                $counts['mismatch_count']++;
                                continue;
                            }
                            if ($existing) {
                                if ($existing->reason === 'receipt_conflict') { $counts['held_count']++; continue; }
                                // A receipt belongs to one filing. Never transfer ownership across types,
                                // companies, dates or titles; remarks may change on a later observation.
                                if ($existing->detail_type !== $type || $existing->corp_code !== $row['corp_code'] ||
                                    str_replace('-', '', $existing->received_on) !== $row['rcept_dt'] || $existing->report_name !== $row['report_nm']) {
                                    DB::table('financial_disclosure_events')->where('id', $existing->id)->update(['status' => 'held', 'reason' => 'receipt_conflict', 'updated_at' => now()]);
                                    DB::table('financial_auto_targets')->where('event_id', $existing->id)->whereNull('run_id')->whereIn('status', ['ready', 'held'])->update(['status' => 'held', 'reason' => 'receipt_conflict', 'updated_at' => now()]);
                                    $counts['held_count']++;
                                    continue;
                                }
                            }
                            $company = $row['corp_code'] ? DB::table('companies')->where('corp_code', $row['corp_code'])->first() : null;
                            $classification = $classifier->classify($type, $row['report_nm'], $row['rm'], $existing && $company ? app(FinancialFiscalReview::class)->closingMonth($existing) : null);
                            if (! $company) $classification = ['status' => 'held', 'reason' => 'company_missing'];
                            elseif (! $company->is_active || ! $company->is_krx_listed) $classification = ['status' => 'held', 'reason' => 'not_listed'];
                            DB::table('financial_disclosure_events')->updateOrInsert(['receipt' => $row['rcept_no']], ['discovery_run_id' => $existing->discovery_run_id ?? $run->id, 'corp_code' => $row['corp_code'], 'company_id' => $company->id ?? null, 'detail_type' => $type, 'report_name' => $row['report_nm'], 'remarks' => $row['rm'], 'received_on' => $date->toDateString(), 'year' => $classification['year'] ?? null, 'report' => $classification['report'] ?? null, 'status' => $classification['status'], 'reason' => $classification['reason'] ?? null, 'updated_at' => now()]);
                            $eventId = DB::table('financial_disclosure_events')->where('receipt', $row['rcept_no'])->value('id');
                            app(FinancialAutoTargetAssessment::class)->assess((int) $eventId, $dart, $classifier);
                            $counts[DB::table('financial_disclosure_events')->where('id', $eventId)->value('status') === 'candidate' ? 'candidate_count' : 'held_count']++;
                        }
                        if ($problem = $guard->check()) throw new FinancialAutomationResourceException($problem);
                        $done = $page === null || (int) $run->next_page >= (int) $page['pagination']['total_page'];
                        $updates = ['next_page' => $run->next_page + 1, 'status' => $done ? 'completed' : 'running', 'error_code' => null, 'completed_at' => $done ? now() : null, 'updated_at' => now()];
                        foreach ($counts as $column => $count) $updates[$column] = DB::raw($column.' + '.(int) $count);
                        DB::table('financial_discovery_runs')->where('id', $run->id)->update($updates);
                        if ($done) DB::table('financial_discovery_cursors')->where('detail_type', $type)->update(['completed_through' => $run->window_end, 'active_run_id' => null, 'updated_at' => now()]);
                    });
                    $run = DB::table('financial_discovery_runs')->find($run->id);
                    if ($run->status === 'completed') break;
                } catch (Throwable $exception) {
                    $reason = $exception instanceof FinancialAutomationResourceException || $exception instanceof DartReadException ? $exception->reason : 'unexpected';
                    DB::table('financial_discovery_runs')->where('id', $run->id)->update(['status' => 'paused', 'error_code' => $reason, 'updated_at' => now()]);
                    return $reason;
                }
            }
            return app(FinancialFiscalReview::class)->run($dart, $guard, $classifier);
        } finally { if ($lease) $lease->release(); $lock->release($handle); }
    }
}
