<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class RegisterFinancialAutomation extends Command
{
    protected $signature = 'dart:automation-register {year} {report} {--krx-listed}';
    protected $description = 'Register one financial collection job for a year and report.';

    public function handle(): int
    {
        $year = (string) $this->argument('year');
        $report = (string) $this->argument('report');
        if (! ctype_digit($year) || (int) $year < 2015 || (int) $year > (int) now()->year
            || ! in_array($report, ['11011', '11013', '11012', '11014'], true)) {
            $this->error('Invalid year or report.');
            return self::FAILURE;
        }
        try {
            $id = DB::table('financial_automation_jobs')->insertGetId([
                'year' => (int) $year, 'report' => $report, 'krx_listed_only' => $this->option('krx-listed'),
                'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (! DB::table('financial_automation_jobs')->where('year', (int) $year)->where('report', $report)->exists()) throw $exception;
            $this->error('A job for this year and report already exists.');
            return self::FAILURE;
        }
        $this->info("Registered job {$id}.");
        return self::SUCCESS;
    }
}
