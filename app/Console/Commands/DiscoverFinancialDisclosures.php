<?php

namespace App\Console\Commands;

use App\Services\DartReadService;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\FinancialDisclosureClassifier;
use App\Services\FinancialDisclosureDiscovery;
use Illuminate\Console\Command;

class DiscoverFinancialDisclosures extends Command
{
    protected $signature = 'dart:discover-financials {type : A001, A002 or A003}';
    protected $description = 'Record new financial disclosure events without collecting financials.';

    public function handle(FinancialDisclosureDiscovery $discovery, DartReadService $dart, FinancialAutomationStorageGuard $guard, FinancialDisclosureClassifier $classifier): int
    {
        if (! config('financial_automation.discovery_enabled')) { $this->info('Financial discovery is disabled.'); return self::SUCCESS; }
        $reason = $discovery->run((string) $this->argument('type'), $dart, $guard, $classifier);
        if ($reason !== null) { $this->error($reason); return self::FAILURE; }
        return self::SUCCESS;
    }
}
