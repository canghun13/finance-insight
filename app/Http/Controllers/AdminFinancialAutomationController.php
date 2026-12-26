<?php

namespace App\Http\Controllers;

use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationControl;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\FinancialDiscoveryResume;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminFinancialAutomationController extends Controller
{
    public function index(Request $request, FinancialAutomationStorageGuard $guard)
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'between:2015,'.now()->year],
            'report' => ['nullable', Rule::in(['11011', '11013', '11012', '11014'])],
            'status' => ['nullable', Rule::in(['ready', 'running', 'waiting', 'paused', 'completed', 'failed'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = DB::table('financial_automation_jobs as jobs')->leftJoin('financial_sync_runs as runs', 'runs.id', '=', 'jobs.run_id')
            ->select('jobs.*', 'runs.processed', 'runs.success', 'runs.missing', 'runs.failed', 'runs.updated_at as last_run_at', 'runs.status as run_status');
        foreach (['year', 'report', 'status'] as $key) if (! empty($data[$key])) $query->where('jobs.'.$key, $data[$key]);
        return response()->json([
            'enabled' => (bool) config('financial_automation.enabled'),
            'schedule' => 'unknown',
            'resources' => $guard->measurements(),
            'thresholds' => [
                'filesystem_free_bytes' => config('financial_automation.min_filesystem_free_bytes'),
                'database_bytes' => config('financial_automation.max_database_bytes'),
                'memory_bytes' => config('financial_automation.max_memory_bytes'),
                'quota_free_bytes' => config('financial_automation.min_quota_free_bytes'),
            ],
            'resource_error' => $guard->check(),
            'jobs' => $query->orderByDesc('jobs.id')->paginate(20),
            'discovery' => $this->discoverySummary(),
        ]);
    }

    private function discoverySummary(): ?array
    {
        if (! Schema::hasTable('financial_discovery_runs') || ! Schema::hasTable('financial_disclosure_events') || ! Schema::hasTable('financial_auto_targets') || ! Schema::hasColumn('financial_sync_runs', 'target_mode')) return null;
        return [
            'runs' => DB::table('financial_discovery_runs')->orderByDesc('id')->limit(10)->get(),
            'events' => DB::table('financial_disclosure_events as e')->leftJoin('companies as c', 'c.id', '=', 'e.company_id')
                ->select('e.id', 'e.receipt', 'e.report_name', 'e.received_on', 'e.status', 'e.reason', 'c.corp_name')
                ->orderByDesc('e.id')->limit(20)->get(),
            'targets' => DB::table('financial_auto_targets as t')->join('companies as c', 'c.id', '=', 't.company_id')
                ->leftJoin('financial_sync_runs as r', 'r.id', '=', 't.run_id')
                ->select('t.id', 't.year', 't.report', 't.status', 't.reason', 't.run_id', 't.available_at', 'c.corp_name', 'r.processed', 'r.target_limit', 'r.status as run_status')
                ->orderByDesc('t.id')->limit(20)->get(),
        ];
    }

    public function event(Request $request)
    {
        $data = $request->validate(['receipt' => ['required', 'string', 'regex:/\A[0-9]{14}\z/']]);
        abort_unless(Schema::hasTable('financial_disclosure_events') && Schema::hasTable('financial_auto_targets') && Schema::hasColumn('financial_sync_runs', 'target_mode'), 404);
        $event = DB::table('financial_disclosure_events as e')->leftJoin('companies as c', 'c.id', '=', 'e.company_id')
            ->where('e.receipt', $data['receipt'])->first(['e.id', 'e.receipt', 'e.report_name', 'e.received_on', 'e.status', 'e.reason', 'e.company_id', 'e.year', 'e.report', 'c.corp_name']);
        abort_unless($event, 404);
        $target = null;
        if ($event->company_id !== null && $event->year !== null && $event->report !== null) {
            $target = DB::table('financial_auto_targets as t')->leftJoin('financial_sync_runs as r', 'r.id', '=', 't.run_id')
                ->where('t.company_id', $event->company_id)->where('t.year', $event->year)->where('t.report', $event->report)->where('t.event_id', $event->id)
                ->first(['t.status', 't.reason', 't.run_id', 'r.status as run_status', 'r.processed', 'r.target_limit']);
        }
        return response()->json(compact('event', 'target'));
    }

    public function resumeDiscovery(Request $request, int $id, FinancialDiscoveryResume $resume)
    {
        if (! $resume->resume($id, fn () => $this->audit($request, $id, 'financial_discovery_resume'))) {
            throw ValidationException::withMessages(['run' => '현재 상태에서는 재개할 수 없거나 작업이 사용 중입니다.']);
        }
        return response()->json(['message' => '기업별 수집을 재개 대기 상태로 변경했습니다.']);
    }

    public function show(int $id)
    {
        $job = DB::table('financial_automation_jobs')->where('id', $id)->first();
        abort_unless($job, 404);
        $run = $job->run_id === null ? null : DB::table('financial_sync_runs')->where('id', $job->run_id)->first();
        $failures = $run ? DB::table('financial_sync_failures')->where('run_id', $run->id)->orderBy('id')->paginate(20) : null;
        return response()->json(compact('job', 'run', 'failures'));
    }

    public function store(Request $request, FinancialAutomationLock $lock)
    {
        $data = $request->validate(['year' => ['required', 'integer', 'between:2015,'.now()->year],
            'report' => ['required', Rule::in(['11011', '11013', '11012', '11014'])], 'krx_listed_only' => ['required', 'boolean']]);
        $handle = $lock->acquire();
        if (! $handle) throw ValidationException::withMessages(['job' => '수집 작업이 사용 중입니다. 잠시 후 다시 시도해 주세요.']);
        try {
            DB::transaction(function () use ($request, $data) {
                if (DB::table('financial_sync_runs')->where('year', $data['year'])->where('report', $data['report'])->where('status', 'completed')->exists()) {
                    throw ValidationException::withMessages(['report' => '이미 완료된 수집 이력이 있습니다.']);
                }
                $arguments = ['year' => $data['year'], 'report' => $data['report']];
                if ($data['krx_listed_only']) $arguments['--krx-listed'] = true;
                if (Artisan::call('dart:automation-register', $arguments) !== 0) throw ValidationException::withMessages(['report' => '이미 등록된 작업이거나 등록할 수 없습니다.']);
                $job = DB::table('financial_automation_jobs')->where('year', $data['year'])->where('report', $data['report'])->first();
                $this->audit($request, $job->id, 'financial_register');
            });
        } finally { $lock->release($handle); }
        return response()->json(['message' => '수집 작업을 등록했습니다.']);
    }

    public function control(Request $request, int $id, FinancialAutomationControl $control)
    {
        $data = $request->validate(['action' => ['required', Rule::in(['pause', 'resume'])]]);
        abort_unless(DB::table('financial_automation_jobs')->where('id', $id)->exists(), 404);
        if (! $control->change($data['action'], $id, fn () => $this->audit($request, $id, 'financial_'.$data['action']))) {
            throw ValidationException::withMessages(['action' => '현재 상태에서는 처리할 수 없거나 수집 작업이 사용 중입니다.']);
        }
        return response()->json(['message' => $data['action'] === 'pause' ? '작업을 일시정지했습니다.' : '작업을 재개 대기 상태로 변경했습니다.']);
    }

    private function audit(Request $request, int $jobId, string $action): void
    {
        DB::table('admin_activities')->insert(['actor_id' => $request->user()->id, 'target_id' => $jobId,
            'action' => $action, 'reason' => null, 'created_at' => now()]);
    }
}
