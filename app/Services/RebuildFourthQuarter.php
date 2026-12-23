<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class RebuildFourthQuarter
{
    public function update(int $companyId, int $year, string $scope): void
    {
        $formatGuard = new FinancialSortKeyContext();
        $base = DB::table('financial_snapshots')->where('company_id', $companyId)->where('year', $year)->where('scope', $scope);
        $annual = (clone $base)->where('report', '11011')->first();
        if (! $annual) return;
        $third = (clone $base)->where('report', '11014')->first();
        $result = $third ? (new FourthQuarterMetrics)->calculate($annual, $third) : null;
        DB::table('financial_snapshots')->where('id', $annual->id)->update([
            'period_metrics' => $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR),
        ]);
        (new QuarterlyScreenerIndex)->update($companyId, $year, $scope, '11011');
    }
}
