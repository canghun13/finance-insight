<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class FinancialAutomationControl
{
    /** Hold the automation lock until the state change and optional audit commit. */
    public function change(string $action, int $id, ?callable $audit = null): bool
    {
        if (! in_array($action, ['pause', 'resume'], true) || $id < 1) return false;
        $lock = app(FinancialAutomationLock::class);
        $handle = $lock->acquire();
        if (! $handle) return false;
        try {
            return DB::transaction(function () use ($action, $id, $audit) {
                $job = DB::table('financial_automation_jobs')->find($id);
                if (! $job || ($action === 'pause' && ! in_array($job->status, ['ready', 'waiting', 'running'], true))
                    || ($action === 'resume' && ! in_array($job->status, ['paused', 'failed'], true))) return false;
                if ($action === 'resume' && $job->run_id !== null
                    && DB::table('financial_sync_runs')->where('id', $job->run_id)->where('status', 'completed')->exists()) return false;
                DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                    'status' => $action === 'pause' ? 'paused' : 'ready', 'attempts' => 0,
                    'available_at' => null, 'error_code' => null, 'updated_at' => now(),
                ]);
                if ($audit) $audit();
                return true;
            });
        } finally { $lock->release($handle); }
    }
}
