<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use Illuminate\Console\Command;
use Throwable;

class RefreshFinancialStorageReport extends Command
{
    protected $signature = 'dart:storage-report {--worker : Internal read-only measurement worker}';
    protected $description = 'Refresh the account storage estimate without collecting financial data.';

    public function handle(FinancialAccountStorageReport $report): int
    {
        try {
            if ($this->option('worker')) $this->line(json_encode($report->measure($report->settings()), JSON_THROW_ON_ERROR));
            else { $report->refresh(); $this->info('Storage estimate refreshed.'); }
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $reason = in_array($exception->getMessage(), ['configuration', 'report_busy', 'report_path', 'report_lock', 'report_write', 'home_measurement', 'database_measurement', 'measurement_timeout'], true) ? $exception->getMessage() : 'measurement_failed';
            if ($this->option('worker')) $this->line(json_encode(['error' => $reason]));
            else $this->error('Storage estimate failed: '.$reason);
            return self::FAILURE;
        }
    }
}
