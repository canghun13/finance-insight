<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class FinancialAutoTargetAssessment
{
    /** Caller must hold FinancialAutomationLock and wrap this in a transaction. */
    public function assess(int $eventId, DartReadService $dart, FinancialDisclosureClassifier $classifier): void
    {
        $event = DB::table('financial_disclosure_events')->where('id', $eventId)->lockForUpdate()->first();
        if (! $event) return;
        // Conflicting identities require investigation; the retained row alone cannot resolve them.
        if ($event->reason === 'receipt_conflict') return;
        $company = $event->corp_code ? DB::table('companies')->where('corp_code', $event->corp_code)->first() : null;
        $classification = $classifier->classify($event->detail_type, $event->report_name, $event->remarks, $company ? app(FinancialFiscalReview::class)->closingMonth($event) : null);
        if (! $company) $classification = ['status' => 'held', 'reason' => 'company_missing'];
        elseif (! $company->is_active || ! $company->is_krx_listed) $classification = ['status' => 'held', 'reason' => 'not_listed'];
        DB::table('financial_disclosure_events')->where('id', $eventId)->update(['company_id' => $company->id ?? null, 'year' => $classification['year'] ?? null, 'report' => $classification['report'] ?? null, 'status' => $classification['status'], 'reason' => $classification['reason'] ?? null, 'updated_at' => now()]);
        // A changed filing can invalidate an existing pending target; never change an attached run.
        if ($classification['status'] !== 'candidate') {
            DB::table('financial_auto_targets')->where('event_id', $eventId)->whereNull('run_id')->whereIn('status', ['ready', 'held'])->update(['status' => 'held', 'reason' => $classification['reason'], 'updated_at' => now()]);
            return;
        }
        $year = $classification['year']; $report = $classification['report'];
        $where = ['company_id' => $company->id, 'year' => $year, 'report' => $report];
        $target = DB::table('financial_auto_targets')->where($where)->lockForUpdate()->first();
        if ($target && ($target->run_id !== null || ! in_array($target->status, ['ready', 'held'], true) || (int) $target->event_id !== $eventId)) return;
        $reason = $this->reason($company, $year, $report);
        if (! $target) {
            DB::table('financial_auto_targets')->insertOrIgnore($where + ['event_id' => $eventId, 'status' => $reason ? 'held' : 'ready', 'reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table('financial_auto_targets')->where('id', $target->id)->whereNull('run_id')->update(['status' => $reason ? 'held' : 'ready', 'reason' => $reason, 'updated_at' => now()]);
        }
    }

    /** Reuse immediately before execution while holding the same lock. */
    public function reason(object $company, int $year, string $report, ?int $excludeRunId = null): ?string
    {
        if (DB::table('financial_automation_jobs')->where('year', $year)->where('report', $report)->whereIn('status', ['ready', 'waiting', 'running', 'paused', 'failed'])->exists()) return 'manual_conflict';
        $runs = DB::table('financial_sync_runs')->where('year', $year)->where('report', $report)->whereIn('status', ['running', 'paused', 'interrupted'])->where(function ($q) use ($company) { $q->whereNull('corp_code')->orWhere('corp_code', $company->corp_code); });
        if ($excludeRunId !== null) $runs->where('id', '!=', $excludeRunId);
        if ($runs->exists()) return 'manual_conflict';
        $snapshots = DB::table('financial_snapshots')->where('company_id', $company->id)->where('year', $year)->where('report', $report)->get()->keyBy('scope');
        foreach ($snapshots as $snapshot) if (! $snapshot->complete || ! $snapshot->receipt) return 'incomplete';
        $failures = DB::table('financial_sync_failures as f')->join('financial_sync_runs as r', 'r.id', '=', 'f.run_id')->where('f.company_id', $company->id)->where('r.year', $year)->where('r.report', $report)->orderByDesc('r.id')->orderByDesc('f.id')->get(['f.scope', 'f.reason'])->unique('scope')->keyBy('scope');
        foreach (['CFS', 'OFS'] as $scope) {
            if (isset($snapshots[$scope])) continue;
            if (isset($failures[$scope])) return $failures[$scope]->reason === 'missing' ? 'normal_missing' : 'incomplete';
            if ($snapshots->isNotEmpty()) return 'scope_unknown';
        }
        return $snapshots->count() === 2 ? 'already_collected' : null;
    }
}
