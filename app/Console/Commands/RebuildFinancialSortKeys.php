<?php

namespace App\Console\Commands;

use App\Services\CompactFinancialSortKey;
use App\Services\FinancialSortKey;
use App\Services\QuarterlyScreenerIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RebuildFinancialSortKeys extends Command
{
    protected $signature = 'financials:rebuild-sort-keys {--dry-run : 점검만 수행} {--repair : 전환 중 파생 스크리너 행 복구} {--format=2 : 대상 키 형식 1 또는 2}';
    protected $description = '분기 스크리너 정렬 키를 축약 형식으로 재구축합니다';

    private const AMOUNTS = ['revenue', 'operating', 'profit'];
    private const RATIOS = ['revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin', 'net_margin', 'roe', 'roa', 'debt_ratio', 'current_ratio'];
    private int $targetVersion;

    public function handle(): int
    {
        $format = $this->option('format');
        if (! in_array($format, ['1', '2'], true)) { $this->error('대상 형식은 1 또는 2여야 합니다.'); return self::FAILURE; }
        $this->targetVersion = (int) $format;
        $collection = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        if (! $collection || ! flock($collection, LOCK_EX | LOCK_NB)) { $this->error('수집 잠금을 획득하지 못했습니다.'); return self::FAILURE; }
        $transition = null;
        $companies = null;
        try {
            $companies = fopen(storage_path('framework/cache/dart-companies.lock'), 'c');
            if (! $companies || ! flock($companies, LOCK_EX | LOCK_NB)) { $this->error('기업 동기화 잠금이 사용 중입니다.'); return self::FAILURE; }
            $transition = fopen(storage_path('framework/cache/financial-sort-key-transition.lock'), 'c+');
            if (! $transition || ! flock($transition, LOCK_EX | LOCK_NB)) { $this->error('조회 또는 전환 잠금이 사용 중입니다.'); return self::FAILURE; }
            $state = DB::table('financial_sort_key_state')->where('id', 1)->first();
            if (! $state || ! in_array((int) $state->format_version, [1, 2], true) || ! in_array($state->status, ['ready', 'rebuilding'], true)) throw new \RuntimeException('잘못된 정렬 키 상태입니다.');
            $count = DB::table('quarterly_screener_values')->count();
            if ($this->option('dry-run')) { $this->verifyCoverage(); $this->info("재구축 대상 {$count}행, 형식 {$this->targetVersion} (dry-run)"); return self::SUCCESS; }
            DB::table('financial_sort_key_state')->where('id', 1)->update(['status' => 'rebuilding', 'updated_at' => now()]);
            if ($this->option('repair')) {
                $this->repairCoverage();
                $count = DB::table('quarterly_screener_values')->count();
            }
            $this->verifyCoverage();
            $done = 0;
            DB::table('quarterly_screener_values')->orderBy('id')->chunkById(100, function ($rows) use (&$done) {
                DB::transaction(function () use ($rows) {
                    foreach ($rows as $row) DB::table('quarterly_screener_values')->where('id', $row->id)->update($this->keys($row));
                });
                $done += count($rows);
                $this->line("재구축 {$done}행");
            });
            $verified = 0;
            DB::table('quarterly_screener_values')->orderBy('id')->chunkById(100, function ($rows) use (&$verified) {
                foreach ($rows as $row) {
                    foreach ($this->keys($row) as $field => $expected) {
                        if ($row->$field !== $expected) throw new \RuntimeException("정렬 키 검증 실패: 행 {$row->id}, {$field}");
                    }
                    $verified++;
                }
            });
            if ($count !== $done || $count !== $verified || DB::table('quarterly_screener_values')->count() !== $count) throw new \RuntimeException('재구축 대상 행 수가 변경되었습니다.');
            $this->verifyCoverage();
            DB::table('financial_sort_key_state')->where('id', 1)->update(['format_version' => $this->targetVersion, 'status' => 'ready', 'updated_at' => now()]);
            $this->info("재구축과 검증 완료: {$verified}행");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('정렬 키 재구축 실패: '.$exception->getMessage());
            return self::FAILURE;
        } finally {
            if (is_resource($transition)) { flock($transition, LOCK_UN); fclose($transition); }
            if (is_resource($companies)) { flock($companies, LOCK_UN); fclose($companies); }
            flock($collection, LOCK_UN); fclose($collection);
        }
    }

    private function repairCoverage(): void
    {
        $index = new QuarterlyScreenerIndex();
        DB::table('financial_snapshots as s')->leftJoin('companies as c', 'c.id', '=', 's.company_id')
            ->select('s.id', 's.company_id', 's.year', 's.scope', 's.report', 'c.is_active')
            ->orderBy('s.id')->chunkById(100, function ($snapshots) use ($index) {
                foreach ($snapshots as $snapshot) {
                    DB::transaction(function () use ($snapshot, $index) {
                        $eligible = $snapshot->is_active && in_array($snapshot->report, ['11011', '11013', '11012', '11014'], true)
                            && $snapshot->year >= 2015 && $snapshot->year <= now()->year;
                        if (! $eligible) { DB::table('quarterly_screener_values')->where('snapshot_id', $snapshot->id)->delete(); return; }
                        // Derived rows are regenerated atomically from the unchanged snapshot.
                        DB::table('quarterly_screener_values')->where('snapshot_id', $snapshot->id)->delete();
                        $index->repairDuringTransition($snapshot->company_id, $snapshot->year, $snapshot->scope, $snapshot->report);
                    });
                }
                $this->line('스크리너 행 복구: 스냅샷 '.$snapshots->last()->id.'까지');
            }, 's.id', 'id');
        DB::table('quarterly_screener_values')->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('financial_snapshots')->whereColumn('financial_snapshots.id', 'quarterly_screener_values.snapshot_id');
        })->orderBy('id')->chunkById(100, function ($rows) {
            $ids = $rows->pluck('id')->all();
            DB::transaction(fn () => DB::table('quarterly_screener_values')->whereIn('id', $ids)->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('financial_snapshots')->whereColumn('financial_snapshots.id', 'quarterly_screener_values.snapshot_id');
            })->delete());
            $this->line('고아 스크리너 행 복구: '.count($ids).'행');
        });
    }

    private function verifyCoverage(): void
    {
        if (DB::table('quarterly_screener_values as q')->leftJoin('financial_snapshots as s', 's.id', '=', 'q.snapshot_id')->whereNull('s.id')->exists()) throw new \RuntimeException('스냅샷이 없는 스크리너 행이 있습니다.');
        DB::table('financial_snapshots as s')->leftJoin('companies as c', 'c.id', '=', 's.company_id')
            ->select('s.id', 's.year', 's.scope', 's.report', 'c.is_active')
            ->orderBy('s.id')->chunkById(100, function ($snapshots) {
                $rows = DB::table('quarterly_screener_values')->whereIn('snapshot_id', $snapshots->pluck('id'))->get(['snapshot_id', 'basis', 'year', 'quarter', 'scope'])->groupBy('snapshot_id');
                $quarters = ['11013' => 1, '11012' => 2, '11014' => 3, '11011' => 4];
                foreach ($snapshots as $snapshot) {
                    $existing = $rows->get($snapshot->id, collect());
                    $quarter = $quarters[$snapshot->report] ?? null;
                    $eligible = $snapshot->is_active && $quarter !== null && $snapshot->year >= 2015 && $snapshot->year <= now()->year;
                    if (! $eligible) {
                        if ($existing->isNotEmpty()) throw new \RuntimeException("불필요한 스크리너 행: 스냅샷 {$snapshot->id}");
                        continue;
                    }
                    if ($existing->count() !== 2 || $existing->pluck('basis')->sort()->values()->all() !== ['cumulative', 'quarter']) throw new \RuntimeException("스크리너 행 누락 또는 중복: 스냅샷 {$snapshot->id}");
                    foreach ($existing as $row) if ((int) $row->year !== (int) $snapshot->year || (int) $row->quarter !== $quarter || $row->scope !== $snapshot->scope) throw new \RuntimeException("스크리너 기간 불일치: 스냅샷 {$snapshot->id}");
                }
            }, 's.id', 'id');
    }

    private function keys(object $row): array
    {
        $keys = [];
        foreach (array_merge(self::AMOUNTS, self::RATIOS) as $field) {
            $value = $row->{$field.'_value'};
            $class = $this->targetVersion === 1 ? FinancialSortKey::class : CompactFinancialSortKey::class;
            $key = in_array($field, self::AMOUNTS, true) ? $class::fromAmount($value) : $class::fromScaled($value);
            if ($value !== null && $key === null) throw new \RuntimeException("잘못된 원문 값: 행 {$row->id}, {$field}");
            $keys[$field.'_sort'] = $key;
        }
        return $keys;
    }
}
