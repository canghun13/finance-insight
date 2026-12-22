<?php

namespace App\Services;

final class QuarterlyMetrics
{
    public const VERSION = 2;

    public function calculate(array $accounts, ?string $currency, string $report): array
    {
        $empty = ['quarter' => [], 'cumulative' => [], 'balance' => []];
        if (! $currency || ! $this->consistentPeriods($accounts, $report)) return $empty;
        $amount = static function (string $name, string $field) use ($accounts): ?string {
            $v = $accounts[$name][$field] ?? null;
            return is_string($v) ? FinancialInteger::amount($v) : null;
        };
        $positive = static fn (?string $n): bool => $n !== null && $n !== '0' && ! str_starts_with($n, '-');
        $ratio = static fn (?string $n, ?string $d): ?int => $n !== null && $d !== null ? FinancialInteger::percent($n, $d) : null;
        foreach (['quarter' => 'prior_year_quarter', 'cumulative' => 'prior_year_cumulative'] as $period => $previous) {
            foreach (['revenue', 'operating', 'profit'] as $name) {
                $current = $amount($name, $period);
                $prior = $amount($name, $previous);
                $empty[$period][$name.'_growth'] = $current !== null && ! str_starts_with($current, '-') && $positive($prior)
                    ? $ratio(FinancialInteger::add($current, FinancialInteger::negate($prior)), $prior) : null;
            }
            $empty[$period]['operating_margin'] = $ratio($amount('operating', $period), $amount('revenue', $period));
            $empty[$period]['net_margin'] = $ratio($amount('profit', $period), $amount('revenue', $period));
        }
        $empty['balance']['debt_ratio'] = $ratio($amount('liabilities', 'period_end'), $amount('equity', 'period_end'));
        $empty['balance']['current_ratio'] = $ratio($amount('current_assets', 'period_end'), $amount('current_liabilities', 'period_end'));
        foreach (['roe' => 'equity', 'roa' => 'assets'] as $metric => $name) {
            $begin = $amount($name, 'previous_year_end');
            $end = $amount($name, 'period_end');
            $profit = $amount('profit', 'cumulative');
            $empty['cumulative'][$metric] = $positive($begin) && $positive($end) && $profit !== null
                ? $ratio(FinancialInteger::multiply($profit, '2'), FinancialInteger::add($begin, $end)) : null;
        }
        return $empty;
    }

    private function consistentPeriods(array $accounts, string $report): bool
    {
        $current = null; $previous = null;
        foreach (['revenue', 'operating', 'profit'] as $key) {
            if (! isset($accounts[$key])) continue;
            $row = $accounts[$key];
            $newCurrent = $this->normalizePeriod($row['thstrm_dt'] ?? null);
            $newPrevious = $this->normalizePeriod($row['frmtrm_dt'] ?? null);
            if (($row['statement'] ?? null) !== 'IS' || $newCurrent === null || $newPrevious === null) return false;
            if ($current !== null && ($current !== $newCurrent || $previous !== $newPrevious)) return false;
            $current = $newCurrent; $previous = $newPrevious;
        }
        if (! is_string($current) || ! is_string($previous)) return false;
        $pattern = '/\A\s*(\d{4})[.\/-](\d{2})[.\/-](\d{2})\s*~\s*(\d{4})[.\/-](\d{2})[.\/-](\d{2})\s*\z/';
        if (! preg_match($pattern, $current, $c) || ! preg_match($pattern, $previous, $p)) return false;
        if (! checkdate((int) $c[2], (int) $c[3], (int) $c[1]) || ! checkdate((int) $c[5], (int) $c[6], (int) $c[4])
            || ! checkdate((int) $p[2], (int) $p[3], (int) $p[1]) || ! checkdate((int) $p[5], (int) $p[6], (int) $p[4])) return false;
        $months = ['11013' => 3, '11012' => 6, '11014' => 9][$report] ?? null;
        if ($months === null || $c[3] !== '01') return false;
        $start = \DateTimeImmutable::createFromFormat('!Y.m.d', "$c[1].$c[2].$c[3]");
        $end = \DateTimeImmutable::createFromFormat('!Y.m.d', "$c[4].$c[5].$c[6]");
        if (! $start || ! $end || $start->modify("+{$months} months -1 day")->format('Y.m.d') !== $end->format('Y.m.d')) return false;
        if (! ((int) $c[1] === (int) $p[1] + 1 && (int) $c[4] === (int) $p[4] + 1
            && $c[2] === $p[2] && $c[3] === $p[3] && $c[5] === $p[5] && $c[6] === $p[6])) return false;
        foreach (['assets', 'equity', 'liabilities', 'current_assets', 'current_liabilities'] as $key) {
            if (! isset($accounts[$key])) continue;
            $row = $accounts[$key];
            if (($row['statement'] ?? null) !== 'BS' ||
                $this->balanceDate($row['thstrm_dt'] ?? null) !== $end->format('Y.m.d') ||
                $this->balanceDate($row['frmtrm_dt'] ?? null) !== $start->modify('-1 day')->format('Y.m.d')) return false;
        }
        return true;
    }

    private function balanceDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/\A\s*(\d{4})\.(\d{2})\.(\d{2})\s*현재\s*\z/u', $value, $m)) return null;
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "$m[1].$m[2].$m[3]" : null;
    }
    private function normalizePeriod(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/\A\s*(\d{4})\.(\d{2})\.(\d{2})\s*~\s*(\d{4})\.(\d{2})\.(\d{2})\s*\z/', $value, $m)) return null;
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || ! checkdate((int) $m[5], (int) $m[6], (int) $m[4])) return null;
        $start = "$m[1].$m[2].$m[3]"; $end = "$m[4].$m[5].$m[6]";
        return $start <= $end ? $start.' ~ '.$end : null;
    }
}
