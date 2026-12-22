<?php

namespace App\Services;

final class FourthQuarterMetrics
{
    public const VERSION = 1;

    private function range(mixed $value): ?array
    {
        if (! is_string($value) || ! preg_match('/\A\s*(\d{4})\.(\d{2})\.(\d{2})\s*~\s*(\d{4})\.(\d{2})\.(\d{2})\s*\z/', $value, $m)) return null;
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || ! checkdate((int) $m[5], (int) $m[6], (int) $m[4])) return null;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', "$m[1]-$m[2]-$m[3]");
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', "$m[4]-$m[5]-$m[6]");
        return $start && $end && $start <= $end ? [$start, $end] : null;
    }

    private function compatible(mixed $annual, mixed $quarter): bool
    {
        $a = $this->range($annual); $q = $this->range($quarter);
        if (! $a || ! $q || $a[0]->format('Y-m-d') !== $q[0]->format('Y-m-d')) return false;
        // Reject irregular periods and month-end rollover; never assume December year-end.
        if ($a[0]->format('d') !== '01') return false;
        return $a[1]->format('Y-m-d') === $a[0]->modify('+12 months -1 day')->format('Y-m-d')
            && $q[1]->format('Y-m-d') === $q[0]->modify('+9 months -1 day')->format('Y-m-d');
    }

    public function calculate(object $annual, object $third): ?array
    {
        if ($annual->company_id !== $third->company_id || (int) $annual->year !== (int) $third->year ||
            $annual->scope !== $third->scope || $annual->report !== '11011' || $third->report !== '11014' ||
            ! is_string($annual->currency) || trim($annual->currency) === '' || $annual->currency !== $third->currency) return null;
        $a = json_decode($annual->accounts ?? '', true);
        $ap = json_decode($annual->period_accounts ?? '', true);
        $q = json_decode($third->period_accounts ?? '', true);
        if (! is_array($a) || ! is_array($ap) || ! is_array($q)) return null;
        $values = []; $periods = [];
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $av = $a[$name] ?? []; $ad = $ap[$name] ?? []; $qd = $q[$name] ?? [];
            $validCurrent = ($ad['statement'] ?? null) === 'IS' && ($qd['statement'] ?? null) === 'IS'
                && $this->compatible($ad['thstrm_dt'] ?? null, $qd['thstrm_dt'] ?? null);
            $validPrevious = ($ad['statement'] ?? null) === 'IS' && ($qd['statement'] ?? null) === 'IS'
                && $this->compatible($ad['frmtrm_dt'] ?? null, $qd['frmtrm_dt'] ?? null);
            $currentRange = $this->range($ad['thstrm_dt'] ?? null);
            $previousRange = $this->range($ad['frmtrm_dt'] ?? null);
            if (! $currentRange || (int) $currentRange[1]->format('Y') !== (int) $annual->year) $validCurrent = false;
            $validPrevious = $validPrevious && $validCurrent && $currentRange && $previousRange
                && $previousRange[0]->modify('+1 year')->format('Y-m-d') === $currentRange[0]->format('Y-m-d')
                && $previousRange[1]->modify('+1 year')->format('Y-m-d') === $currentRange[1]->format('Y-m-d');
            $current = is_string($qd['cumulative'] ?? null) ? FinancialInteger::amount($qd['cumulative']) : null;
            $previous = is_string($qd['prior_year_cumulative'] ?? null) ? FinancialInteger::amount($qd['prior_year_cumulative']) : null;
            $annualCurrent = $av['current'] ?? null; $annualPrevious = $av['previous'] ?? null;
            $scaled = static fn ($v) => is_string($v) && preg_match('/\A-?\d+\z/', $v) ? FinancialInteger::normalize($v) : null;
            $annualCurrent = $scaled($annualCurrent); $annualPrevious = $scaled($annualPrevious);
            $values[$name] = [
                'current_scaled_1e30' => $validCurrent && $annualCurrent !== null && $current !== null ? FinancialInteger::add($annualCurrent, FinancialInteger::negate($current)) : null,
                'prior_scaled_1e30' => $validPrevious && $annualPrevious !== null && $previous !== null ? FinancialInteger::add($annualPrevious, FinancialInteger::negate($previous)) : null,
            ];
            $periods[$name] = $validCurrent ? [$currentRange[0]->format('Y-m-d'), $currentRange[1]->format('Y-m-d')] : null;
        }
        $metrics = [];
        foreach ($values as $name => $v) {
            $cur = $v['current_scaled_1e30']; $prev = $v['prior_scaled_1e30'];
            $metrics[$name.'_growth'] = $cur !== null && ! str_starts_with($cur, '-') && $prev !== null
                ? FinancialInteger::percent(FinancialInteger::add($cur, FinancialInteger::negate($prev)), $prev) : null;
        }
        foreach (['operating', 'profit'] as $name) {
            $n = $values[$name]['current_scaled_1e30']; $d = $values['revenue']['current_scaled_1e30'];
            $metrics[$name === 'profit' ? 'net_margin' : 'operating_margin'] = $n !== null && $d !== null && $periods[$name] === $periods['revenue'] ? FinancialInteger::percent($n, $d) : null;
        }
        return ['version' => self::VERSION, 'source' => 'derived_annual_minus_q3', 'amounts' => $values, 'metrics' => $metrics];
    }
}
