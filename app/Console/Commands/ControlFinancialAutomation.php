<?php

namespace App\Console\Commands;

use App\Services\FinancialAutomationLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ControlFinancialAutomation extends Command
{
    protected $signature = 'dart:automation-control {action : pause or resume} {job}';
    protected $description = 'Pause or explicitly resume a financial automation job.';

    public function handle(FinancialAutomationLock $lock): int
    {
        $action = $this->argument('action');
        $id = (string) $this->argument('job');
        if (! in_array($action, ['pause', 'resume'], true) || ! ctype_digit($id) || (int) $id < 1) return self::FAILURE;
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Automation is busy.'); return self::FAILURE; }
        try {
            $job = DB::table('financial_automation_jobs')->find((int) $id);
            if (! $job || ($action === 'pause' && ! in_array($job->status, ['ready', 'waiting', 'running'], true))
                || ($action === 'resume' && ! in_array($job->status, ['paused', 'failed'], true))) {
                $this->error('Job cannot be changed in its current state.'); return self::FAILURE;
            }
            if ($action === 'resume' && $job->run_id !== null
                && DB::table('financial_sync_runs')->where('id', $job->run_id)->where('status', 'completed')->exists()) {
                $this->error('The linked collection is already complete; inspect its failures.'); return self::FAILURE;
            }
            DB::table('financial_automation_jobs')->where('id', $job->id)->update([
                'status' => $action === 'pause' ? 'paused' : 'ready', 'attempts' => 0,
                'available_at' => null, 'error_code' => null, 'updated_at' => now(),
            ]);
            return self::SUCCESS;
        } finally { $lock->release($handle); }
    }
}
