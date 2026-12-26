<?php

namespace App\Console\Commands;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use App\Services\KrxListedCompanies;
use App\Services\OpenDartService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class SyncCompaniesAutomation extends Command
{
    // Maximum ZIP and XML sizes, plus a conservative allowance for database growth.
    private const TEMP_RESERVE = 180_000_000;
    private const DATABASE_RESERVE = 128_000_000;
    protected $signature = 'dart:automation-sync-companies';
    protected $description = 'Synchronize DART companies and KRX listings under automation resource protection.';

    public function handle(FinancialAutomationLock $lock, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, OpenDartService $dart, KrxListedCompanies $krx): int
    {
        if (! config('financial_automation.enabled')) {
            $this->info('Financial automation is disabled.');
            return self::SUCCESS;
        }
        $seconds = config('financial_automation.company_sync_max_seconds');
        if (! ctype_digit((string) $seconds) || (int) $seconds < 1 || (int) $seconds > 3600) {
            $this->error('Invalid company synchronization time limit.');
            return self::FAILURE;
        }
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Automation is busy.'); return self::FAILURE; }
        $lease = null;
        $started = hrtime(true);
        try {
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new RuntimeException('quota_unknown');
            $baseline = null;
            $check = static function (int $temporaryBytes = 0) use ($guard, $started, $seconds, &$baseline): void {
                if (hrtime(true) - $started >= (int) $seconds * 1_000_000_000) throw new RuntimeException('time_limit');
                $values = $guard->measurements();
                if (($problem = $guard->check($values)) !== null) throw new RuntimeException($problem);
                if ($baseline === null) {
                    if ($values['filesystem_free_bytes'] - (int) config('financial_automation.min_filesystem_free_bytes') < self::TEMP_RESERVE
                        || $values['quota_free_bytes'] - (int) config('financial_automation.min_quota_free_bytes') < self::TEMP_RESERVE + self::DATABASE_RESERVE) {
                        throw new RuntimeException('insufficient_reserve');
                    }
                    $baseline = $values['database_bytes'];
                }
                $growth = max(0, $values['database_bytes'] - $baseline);
                $available = $values['quota_free_bytes'] - (int) config('financial_automation.min_quota_free_bytes');
                if ($temporaryBytes > $available || $growth > $available - $temporaryBytes) throw new RuntimeException('quota_full');
                if (hrtime(true) - $started >= (int) $seconds * 1_000_000_000) throw new RuntimeException('time_limit');
            };
            $check();
            $dart->syncCompanies($check);
            $check();
            $krx->sync(false, $check);
            $this->info('Company synchronization completed.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            // The provider exception can contain credentials; do not expose it.
            $this->error('Company automation failed; inspect resource status and server logs.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            $lock->release($handle);
        }
    }
}
