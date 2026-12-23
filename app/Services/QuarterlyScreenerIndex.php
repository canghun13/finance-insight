<?php

namespace App\Services;

use App\Http\Controllers\QuarterlyTrendsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class QuarterlyScreenerIndex
{
    public function update(int $companyId, int $year, string $scope, string $report): void
    {
        $keys = new FinancialSortKeyContext();
        $this->updateWithKeys($companyId, $year, $scope, $report, $keys);
    }

    /** Caller must hold both collection and transition exclusive locks. */
    public function repairDuringTransition(int $companyId, int $year, string $scope, string $report): void
    {
        $state = DB::table('financial_sort_key_state')->where('id', 1)->first();
        if (! $state || $state->status !== 'rebuilding') throw new \RuntimeException('정렬 키 전환 상태가 아닙니다.');
        $keys = new class {
            public function amount(?string $value): ?string { return CompactFinancialSortKey::fromAmount($value); }
            public function scaled(?string $value): ?string { return CompactFinancialSortKey::fromScaled($value); }
        };
        $this->updateWithKeys($companyId, $year, $scope, $report, $keys);
    }

    private function updateWithKeys(int $companyId, int $year, string $scope, string $report, object $keys): void
    {
        $snapshot = DB::table('financial_snapshots')->where(compact('year', 'scope', 'report'))->where('company_id', $companyId)->first();
        if (! $snapshot) return;
        $company = DB::table('companies')->where('id', $companyId)->where('is_active', true)->first(['corp_code']);
        if (! $company) { DB::table('quarterly_screener_values')->where('snapshot_id', $snapshot->id)->delete(); return; }
        $request = Request::create('/', 'GET', ['scope' => $scope, 'end_year' => max(2017, $year)]);
        $response = (new QuarterlyTrendsController)($request, $company->corp_code)->getData(true);
        $quarter = ['11013' => 1, '11012' => 2, '11014' => 3, '11011' => 4][$report] ?? null;
        $point = null;
        foreach ($response['data'] as $entry) if ($entry['year'] === $year && $entry['quarter'] === $quarter) { $point = $entry; break; }
        if (! $point || ($point['status'] ?? null) === 'not_collected') {
            DB::table('quarterly_screener_values')->where('snapshot_id', $snapshot->id)->delete();
            return;
        }
        foreach (['quarter', 'cumulative'] as $basis) {
            $period = $point['period'] ?? null;
            $values = ['year' => $year, 'quarter' => $quarter, 'scope' => $scope, 'currency' => $point['currency'] ?? null,
                'status' => $point['status'], 'source' => $point['source'] ?? null,
                'period_start' => $period[$basis === 'quarter' ? 'quarter_start' : 'cumulative_start'] ?? null,
                'period_end' => $period['end'] ?? null, 'collected_at' => $point['collected_at'] ?? null];
            foreach (['revenue', 'operating', 'profit'] as $name) {
                $raw = $period ? ($point['amounts'][$basis][$name] ?? null) : null;
                $key = is_string($raw) ? $keys->amount($raw) : null;
                $values[$name.'_value'] = $key === null ? null : $raw;
                $values[$name.'_sort'] = $key;
            }
            foreach (['revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin', 'net_margin', 'roe', 'roa', 'debt_ratio', 'current_ratio'] as $name) {
                $bucket = in_array($name, ['roe', 'roa'], true) ? 'cumulative' : (in_array($name, ['debt_ratio', 'current_ratio'], true) ? 'balance' : $basis);
                $raw = $period ? ($point['ratios_scaled_100'][$bucket][$name] ?? null) : null;
                $key = is_string($raw) ? $keys->scaled($raw) : null;
                $values[$name.'_value'] = $key === null ? null : $raw;
                $values[$name.'_sort'] = $key;
            }
            DB::table('quarterly_screener_values')->updateOrInsert(['snapshot_id' => $snapshot->id, 'basis' => $basis], $values);
        }
    }
}
