<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\FinancialInteger;
use App\Services\QuarterlyMetrics;
use App\Services\FourthQuarterMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class QuarterlyTrendsController extends Controller
{
    private function decimal(mixed $value, bool $scaled = false): ?string
    {
        if (! is_string($value)) return null;
        if ($scaled) {
            if (! preg_match('/\A-?\d{1,131}\z/', $value)) return null;
            $negative = str_starts_with($value, '-'); $digits = str_pad(ltrim($value, '-'), 31, '0', STR_PAD_LEFT);
            $whole = ltrim(substr($digits, 0, -30), '0'); $whole = $whole === '' ? '0' : $whole;
            $fraction = rtrim(substr($digits, -30), '0');
            $result = $whole.($fraction === '' ? '' : '.'.$fraction);
            return $negative && $result !== '0' ? '-'.$result : $result;
        }
        $value = trim($value);
        if (! preg_match('/\A-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?\z/', $value)) return null;
        return str_replace(',', '', $value);
    }

    public function __invoke(Request $request, string $corp_code)
    {
        $params = Validator::make($request->query(), [
            'scope' => ['required', 'in:CFS,OFS'],
            'end_year' => ['sometimes', 'integer', 'min:2017', 'max:'.now()->year],
        ])->validate();
        Validator::make(['corp_code' => $corp_code], ['corp_code' => ['required', 'regex:/\A[0-9]{8}\z/']])->validate();
        $company = Company::where('corp_code', $corp_code)->where('is_active', true)->firstOrFail(['id', 'corp_code']);
        $end = (int) ($params['end_year'] ?? now()->year);
        $rows = DB::table('financial_snapshots')->where('company_id', $company->id)->where('scope', $params['scope'])
            ->whereBetween('year', [$end - 2, $end])->whereIn('report', ['11013', '11012', '11014', '11011'])->get()->keyBy(fn ($row) => $row->year.':'.$row->report);
        $points = [];
        foreach (range($end - 2, $end) as $year) {
            $latestExisting = 0;
            foreach (['11013' => 1, '11012' => 2, '11014' => 3, '11011' => 4] as $existingReport => $existingQuarter) {
                if ($rows->has($year.':'.$existingReport)) $latestExisting = $existingQuarter;
            }
            foreach (['11013' => 1, '11012' => 2, '11014' => 3, '11011' => 4] as $report => $quarter) {
                $report = (string) $report;
                $row = $rows->get($year.':'.$report);
                // The current fiscal year may not follow the calendar. Do not invent future missing filings.
                if (! $row && $year === (int) now()->year && $quarter > $latestExisting) continue;
                if (! $row) { $points[] = ['year' => $year, 'quarter' => $quarter, 'report' => $report, 'status' => 'not_collected']; continue; }
                $accounts = json_decode($row->period_accounts ?? '', true);
                $metrics = json_decode($row->period_metrics ?? '', true);
                $annual = json_decode($row->accounts ?? '', true);
                $date = is_array($accounts) ? ($accounts['revenue']['thstrm_dt'] ?? null) : null;
                $period = null;
                if (is_string($date) && preg_match('/\A\s*(\d{4})\.(\d{2})\.(\d{2})\s*~\s*(\d{4})\.(\d{2})\.(\d{2})\s*\z/', $date, $m)
                    && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && checkdate((int) $m[5], (int) $m[6], (int) $m[4])) {
                    $start = \DateTimeImmutable::createFromFormat('!Y.m.d', "$m[1].$m[2].$m[3]");
                    $finish = \DateTimeImmutable::createFromFormat('!Y.m.d', "$m[4].$m[5].$m[6]");
                    if ($start && $finish && $start->format('d') === '01' && $start->modify('+'.($quarter * 3).' months -1 day')->format('Y.m.d') === $finish->format('Y.m.d')) {
                        $period = ['cumulative_start' => $start->format('Y-m-d'), 'quarter_start' => $start->modify('+'.(($quarter - 1) * 3).' months')->format('Y-m-d'), 'end' => $finish->format('Y-m-d')];
                    }
                }
                foreach (['operating', 'profit'] as $name) {
                    if (isset($accounts[$name]) && (! is_string($accounts[$name]['thstrm_dt'] ?? null) || trim($accounts[$name]['thstrm_dt']) !== trim((string) $date))) {
                        $period = null;
                    }
                }
                $third = $rows->get($year.':11014');
                $fresh = $quarter === 4 && $third ? (new FourthQuarterMetrics)->calculate($row, $third) : null;
                $derived = $quarter === 4 && is_array($metrics) && $fresh !== null && $metrics === $fresh;
                $values = ['quarter' => [], 'cumulative' => []];
                foreach (['revenue', 'operating', 'profit'] as $name) {
                    $values['quarter'][$name] = $quarter === 4 ? ($derived ? $this->decimal($metrics['amounts'][$name]['current_scaled_1e30'] ?? null, true) : null) : $this->decimal($accounts[$name]['quarter'] ?? null);
                    $values['cumulative'][$name] = $quarter === 4 ? ($derived && $values['quarter'][$name] !== null ? $this->decimal($annual[$name]['current'] ?? null, true) : null) : $this->decimal($accounts[$name]['cumulative'] ?? null);
                }
                $directValid = $quarter !== 4 && is_array($accounts) && is_array($metrics) && ($metrics['source'] ?? null) === 'dart'
                    && ($metrics['version'] ?? null) === QuarterlyMetrics::VERSION
                    && ($metrics['metrics'] ?? null) === (new QuarterlyMetrics)->calculate($accounts, $row->currency, $report);
                $metricValues = $quarter === 4 ? ['quarter' => $derived ? ($metrics['metrics'] ?? []) : [], 'cumulative' => [], 'balance' => []] : ($directValid ? $metrics['metrics'] : ['quarter' => [], 'cumulative' => [], 'balance' => []]);
                if ($quarter === 4 && $derived && $period) {
                    $sameIncomePeriod = fn (string $name): bool => isset($accounts[$name]['thstrm_dt'], $accounts['revenue']['thstrm_dt'])
                        && trim($accounts[$name]['thstrm_dt']) === trim($accounts['revenue']['thstrm_dt']);
                    foreach (['revenue_growth' => 'revenue', 'operating_growth' => 'operating', 'profit_growth' => 'profit'] as $field => $name) $metricValues['cumulative'][$field] = $values['quarter'][$name] !== null ? $row->$field : null;
                    $metricValues['cumulative']['net_margin'] = $values['quarter']['revenue'] !== null && $values['quarter']['profit'] !== null && $sameIncomePeriod('profit') ? $row->net_margin : null;
                    $balanceMatches = function (string $key) use ($accounts, $period): bool {
                        return ($accounts[$key]['statement'] ?? null) === 'BS'
                            && trim((string) ($accounts[$key]['thstrm_dt'] ?? '')) === str_replace('-', '.', $period['end']).' 현재'
                            && trim((string) ($accounts[$key]['frmtrm_dt'] ?? '')) === (new \DateTimeImmutable($period['cumulative_start']))->modify('-1 day')->format('Y.m.d').' 현재';
                    };
                    $metricValues['cumulative']['roe'] = $values['quarter']['profit'] !== null && $sameIncomePeriod('profit') && $balanceMatches('equity') ? $row->roe : null;
                    $metricValues['cumulative']['roa'] = $values['quarter']['profit'] !== null && $sameIncomePeriod('profit') && $balanceMatches('assets') ? $row->roa : null;
                    $metricValues['balance']['debt_ratio'] = $balanceMatches('liabilities') && $balanceMatches('equity') ? $row->debt_ratio : null;
                    $metricValues['balance']['current_ratio'] = $balanceMatches('current_assets') && $balanceMatches('current_liabilities') ? $row->current_ratio : null;
                    $operating = $annual['operating']['current'] ?? null;
                    $revenue = $annual['revenue']['current'] ?? null;
                    $metricValues['cumulative']['operating_margin'] = $values['quarter']['operating'] !== null && $values['quarter']['revenue'] !== null && $sameIncomePeriod('operating') && is_string($operating) && is_string($revenue) && preg_match('/\A-?\d+\z/', $operating) && preg_match('/\A-?\d+\z/', $revenue)
                        ? FinancialInteger::percent($operating, $revenue) : null;
                }
                foreach ($metricValues as &$group) {
                    if (! is_array($group)) { $group = []; continue; }
                    foreach ($group as &$value) $value = (is_int($value) || (is_string($value) && preg_match('/\A-?\d+\z/', $value))) ? (string) $value : null;
                    unset($value);
                }
                unset($group);
                $status = ! $period ? 'period_unverified' : (! $row->complete ? 'incomplete' : (($quarter === 4 ? ! $derived || count(array_filter($values['quarter'], fn ($v) => $v !== null)) === 0 : empty($metricValues['quarter'])) ? 'calculation_unavailable' : 'available'));
                $points[] = ['year' => $year, 'quarter' => $quarter, 'report' => $report, 'status' => $status, 'scope' => $row->scope, 'currency' => $row->currency, 'period' => $period, 'collected_at' => $row->collected_at, 'complete' => (bool) $row->complete, 'source' => $quarter === 4 ? ($derived ? 'derived_annual_minus_q3' : null) : 'dart', 'calculation_version' => $metrics['version'] ?? null, 'amounts' => $values, 'ratios_scaled_100' => $metricValues];
            }
        }
        return response()->json(['conditions' => ['scope' => $params['scope'], 'end_year' => $end], 'data' => $points]);
    }
}
