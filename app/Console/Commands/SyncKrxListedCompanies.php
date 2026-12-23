<?php

namespace App\Console\Commands;

use App\Services\KrxListedCompanies;
use Illuminate\Console\Command;
use Throwable;

class SyncKrxListedCompanies extends Command
{
    protected $signature = 'krx:sync-listed {--dry-run : 변경 없이 결과만 확인}';
    protected $description = 'Synchronize current listed companies from KRX KIND';

    public function handle(KrxListedCompanies $service): int
    {
        try {
            $result = $service->sync((bool) $this->option('dry-run'));
            $this->info(($this->option('dry-run') ? '[dry-run] ' : '')."KRX {$result['total']}, matched {$result['matched']}, DART unmatched ".count($result['missing']));
            foreach ($result['markets'] as $market => $count) $this->line("{$market}: {$count} matched");
            foreach ($result['missing'] as $company) $this->line("DART unmatched: {$company['code']} {$company['name']} ({$company['market']})");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('KRX synchronization failed: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}
