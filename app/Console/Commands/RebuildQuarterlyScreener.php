<?php

namespace App\Console\Commands;

use App\Services\QuarterlyScreenerIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RebuildQuarterlyScreener extends Command
{
    protected $signature = 'financials:rebuild-quarterly-screener {--year=} {--corp-code=} {--dry-run}';
    protected $description = '저장된 분기 스냅샷으로 스크리너 조회 자료를 재구축합니다';

    public function handle(QuarterlyScreenerIndex $index): int
    {
        $year = $this->option('year'); $code = $this->option('corp-code');
        if (($year !== null && (! ctype_digit($year) || (int) $year < 2015 || (int) $year > now()->year))
            || ($code !== null && ! preg_match('/\A[0-9]{8}\z/', $code))) {
            $this->error('옵션을 확인해 주세요.'); return self::FAILURE;
        }
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) { $this->error('수집 잠금을 획득하지 못했습니다.'); return self::FAILURE; }
        try {
            $formatGuard = new \App\Services\FinancialSortKeyContext();
            unset($formatGuard);
            $query = DB::table('financial_snapshots as fs')->join('companies as c', 'c.id', '=', 'fs.company_id')
                ->whereIn('fs.report', ['11011', '11013', '11012', '11014']);
            if ($year !== null) $query->where('fs.year', (int) $year);
            if ($code !== null) $query->where('c.corp_code', $code);
            $count = 0;
            $query->select('fs.id', 'fs.company_id', 'fs.year', 'fs.scope', 'fs.report')->orderBy('fs.id')
                ->chunkById(100, function ($rows) use (&$count, $index) {
                    foreach ($rows as $row) {
                        if (! $this->option('dry-run')) DB::transaction(fn () => $index->update($row->company_id, $row->year, $row->scope, $row->report));
                        $count++;
                    }
                }, 'fs.id', 'id');
            $this->info("처리 대상 {$count}건".($this->option('dry-run') ? ' (dry-run)' : ''));
            return self::SUCCESS;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
}
