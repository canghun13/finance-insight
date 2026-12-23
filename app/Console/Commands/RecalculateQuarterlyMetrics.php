<?php

namespace App\Console\Commands;

use App\Services\QuarterlyMetrics;
use App\Services\RebuildFourthQuarter;
use App\Services\FourthQuarterMetrics;
use App\Services\QuarterlyScreenerIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecalculateQuarterlyMetrics extends Command
{
    protected $signature = 'financials:recalculate-quarterly {--year=} {--report=} {--corp-code=} {--dry-run}';
    protected $description = '저장된 분기 데이터의 지표를 재계산합니다';

    public function handle(QuarterlyMetrics $calculator): int
    {
        $year = $this->option('year'); $report = $this->option('report'); $code = $this->option('corp-code');
        if (($year !== null && (! ctype_digit($year) || (int) $year < 2015 || (int) $year > now()->year)) ||
            ($report !== null && ! in_array($report, ['11011', '11013', '11012', '11014'], true)) ||
            ($code !== null && ! preg_match('/\A[0-9]{8}\z/', $code))) {
            $this->error('옵션을 확인해 주세요.');
            return self::FAILURE;
        }
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) { $this->error('수집 잠금을 획득하지 못했습니다.'); return self::FAILURE; }
        try {
        $formatGuard = new \App\Services\FinancialSortKeyContext();
        unset($formatGuard);
        $query = DB::table('financial_snapshots as fs')->join('companies as c', 'c.id', '=', 'fs.company_id')
            ->whereIn('fs.report', ['11011', '11013', '11012', '11014']);
        if ($year !== null) $query->where('fs.year', (int) $year);
        if ($report !== null) $query->where('fs.report', $report);
        if ($code !== null) $query->where('c.corp_code', $code);
        $count = 0;
        foreach ($query->select('fs.id', 'fs.company_id', 'fs.year', 'fs.scope', 'fs.report', 'fs.currency', 'fs.period_accounts')->orderBy('fs.id')->cursor() as $row) {
            $accounts = is_string($row->period_accounts) ? json_decode($row->period_accounts, true) : null;
            $json = $row->report === '11011' || ! is_array($accounts) ? null : json_encode(['version' => QuarterlyMetrics::VERSION, 'source' => 'dart', 'metrics' => $calculator->calculate($accounts, $row->currency, $row->report)], JSON_THROW_ON_ERROR);
            if ($this->option('dry-run') && in_array($row->report, ['11011', '11014'], true)) {
                $base = DB::table('financial_snapshots')->where('company_id', $row->company_id)->where('year', $row->year)->where('scope', $row->scope);
                $annual = (clone $base)->where('report', '11011')->first();
                $third = (clone $base)->where('report', '11014')->first();
                if ($annual && $third) (new FourthQuarterMetrics)->calculate($annual, $third);
            }
            if (! $this->option('dry-run')) {
                DB::transaction(function () use ($row, $json) {
                    if ($row->report !== '11011') {
                        $updated = DB::table('financial_snapshots')->where('id', $row->id)->where('period_accounts', $row->period_accounts)
                            ->where('currency', $row->currency)->update(['period_metrics' => $json]);
                        if (! $updated && ! DB::table('financial_snapshots')->where('id', $row->id)->where('period_accounts', $row->period_accounts)->where('currency', $row->currency)->exists()) {
                            throw new \RuntimeException('재계산 중 원본 데이터가 변경되었습니다.');
                        }
                    }
                    if (in_array($row->report, ['11011', '11014'], true)) (new RebuildFourthQuarter)->update($row->company_id, $row->year, $row->scope);
                    if ($row->report !== '11011') (new QuarterlyScreenerIndex)->update($row->company_id, $row->year, $row->scope, $row->report);
                });
            }
            $count++;
        }
        $this->info("처리 대상 {$count}건".($this->option('dry-run') ? ' (dry-run)' : ''));
        return self::SUCCESS;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
}
