<?php

namespace App\Console\Commands;

use App\Services\DartReadService;
use App\Services\FinancialAutoTargetAssessment;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\FinancialDisclosureClassifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReassessFinancialDisclosures extends Command
{
    protected $signature = 'dart:reassess-financial-events {--after=0} {--limit=100}';
    protected $description = 'Reassess recorded disclosure events without collecting financials.';

    public function handle(FinancialAutomationLock $lock, FinancialAutoTargetAssessment $assessment, DartReadService $dart, FinancialDisclosureClassifier $classifier, FinancialAutomationStorageGuard $guard): int
    {
        if (! config('financial_automation.discovery_enabled')) { $this->info('Financial discovery is disabled.'); return self::SUCCESS; }
        $after = (string) $this->option('after'); $limit = (string) $this->option('limit');
        if (! ctype_digit($after) || ! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 500) return self::FAILURE;
        $handle = $lock->acquire(); if (! $handle) return self::FAILURE;
        try {
            $ids = DB::table('financial_disclosure_events')->where('id', '>', (int) $after)->orderBy('id')->limit((int) $limit)->pluck('id');
            foreach ($ids as $id) {
                if ($problem = $guard->check()) { $this->error($problem); return self::FAILURE; }
                DB::transaction(fn () => $assessment->assess((int) $id, $dart, $classifier));
            }
            if ($ids->isNotEmpty()) $this->line('Last event: '.$ids->last());
            return self::SUCCESS;
        } finally { $lock->release($handle); }
    }
}
