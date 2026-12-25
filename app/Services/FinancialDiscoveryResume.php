<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinancialDiscoveryResume
{
    public function resume(int $id, ?callable $audit = null): bool
    {
        if (! config('financial_automation.enabled') || $id < 1 || ! Schema::hasColumn('financial_sync_runs', 'target_mode') || ! Schema::hasTable('financial_auto_targets')) return false;
        $lock = app(FinancialAutomationLock::class); $handle = $lock->acquire();
        if (! $handle) return false;
        try {
            return DB::transaction(function () use ($id, $audit) {
                $run = DB::table('financial_sync_runs')->where('id', $id)->where('target_mode', 'discovery')->where('status', 'interrupted')->lockForUpdate()->first();
                if (! $run) return false;
                $count = DB::table('financial_auto_targets')->where('run_id', $run->id)->where('company_id', '>', $run->last_company_id)->where('status', 'held')->update(['status' => 'running', 'reason' => null, 'attempts' => 0, 'available_at' => null, 'updated_at' => now()]);
                if (! $count) return false;
                DB::table('financial_sync_runs')->where('id', $run->id)->update(['status' => 'paused', 'error_code' => null, 'updated_at' => now()]);
                if ($audit) $audit();
                return true;
            });
        } finally { $lock->release($handle); }
    }
}
