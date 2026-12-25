<?php

namespace App\Services;

final class FinancialSnapshotMapper
{
    private const ACCOUNTS = [
        '자산총계' => ['assets', 'BS'], '자본총계' => ['equity', 'BS'], '부채총계' => ['liabilities', 'BS'],
        '유동자산' => ['current_assets', 'BS'], '유동부채' => ['current_liabilities', 'BS'],
        '매출액' => ['revenue', 'IS'], '영업이익' => ['operating', 'IS'],
        '당기순이익' => ['profit', 'IS'], '당기순이익(손실)' => ['profit', 'IS'],
    ];

    public function map(array $rows, string $report = '11011'): array
    {
        $accounts = []; $periodAccounts = []; $sources = []; $currencies = []; $receipts = []; $invalid = false;
        foreach ($rows as $row) {
            $definition = self::ACCOUNTS[$row['account_nm'] ?? ''] ?? null;
            if (! $definition || ($row['sj_div'] ?? null) !== $definition[1]) continue;
            [$name] = $definition;
            $source = $row;
            unset($source['ord']);
            ksort($source);
            if (isset($accounts[$name])) {
                if ($source !== $sources[$name]) $invalid = true;
                continue;
            }
            $currency = $row['currency'] ?? null;
            $receipt = $row['rcept_no'] ?? null;
            if (! is_string($currency) || trim($currency) === '' || ! is_string($receipt) || ! preg_match('/\A\d{14}\z/', $receipt)) { $invalid = true; continue; }
            $currency = trim($currency); $currencies[$currency] = true; $receipts[$receipt] = true;
            $current = is_string($row['thstrm_amount'] ?? null) ? FinancialInteger::amount($row['thstrm_amount']) : null;
            $previous = is_string($row['frmtrm_amount'] ?? null) ? FinancialInteger::amount($row['frmtrm_amount']) : null;
            $accounts[$name] = ['current' => $current, 'previous' => $previous];
            if ($report === '11011') {
                $periodAccounts[$name] = ['statement' => $definition[1],
                    'thstrm_dt' => is_string($row['thstrm_dt'] ?? null) ? $row['thstrm_dt'] : null,
                    'frmtrm_dt' => is_string($row['frmtrm_dt'] ?? null) ? $row['frmtrm_dt'] : null];
            }
            if ($report !== '11011') {
                $fields = $definition[1] === 'BS'
                    ? ['period_end' => 'thstrm_amount', 'previous_year_end' => 'frmtrm_amount']
                    : ['quarter' => 'thstrm_amount', 'cumulative' => 'thstrm_add_amount', 'prior_year_quarter' => 'frmtrm_amount', 'prior_year_cumulative' => 'frmtrm_add_amount'];
                $periodAccounts[$name] = ['statement' => $definition[1]];
                foreach ($fields as $label => $field) {
                    $raw = $row[$field] ?? null;
                    if ($raw !== null && ! is_string($raw)) { $invalid = true; $raw = null; }
                    $periodAccounts[$name][$label] = is_string($raw) && FinancialInteger::amount($raw) !== null ? $raw : null;
                }
                foreach (['thstrm_dt', 'frmtrm_dt'] as $field) {
                    $raw = $row[$field] ?? null;
                    if ($raw !== null && ! is_string($raw)) { $invalid = true; $raw = null; }
                    $periodAccounts[$name][$field] = $raw;
                }
            }
            $sources[$name] = $source;
        }
        if (count($currencies) !== 1 || count($receipts) !== 1) $invalid = true;
        $complete = ! $invalid && count($accounts) === 8 && ! in_array(null, array_column($accounts, 'current'), true);
        if ($report !== '11011') {
            foreach ($periodAccounts as $entry) {
                if ($entry['statement'] === 'IS' && ($entry['quarter'] === null || $entry['cumulative'] === null)) $complete = false;
            }
            return ['valid' => ! $invalid, 'complete' => $complete, 'accounts' => [], 'period_accounts' => $periodAccounts,
                'currency' => count($currencies) === 1 ? array_key_first($currencies) : null,
                'receipt' => count($receipts) === 1 ? (string) array_key_first($receipts) : null,
                'ratios' => array_fill_keys(['roe', 'roa', 'net_margin', 'debt_ratio', 'current_ratio', 'revenue_growth', 'operating_growth', 'profit_growth'], null),
                'amounts' => array_fill_keys(['revenue', 'operating', 'profit'], null)];
        }
        $value = fn (string $name, string $period = 'current') => $accounts[$name][$period] ?? null;
        $ratio = fn ($a, $b) => $a !== null && $b !== null ? FinancialInteger::percent($a, $b) : null;
        $average = function ($a, $b, $c) use ($ratio) {
            return $a !== null && $b !== null && $c !== null ? $ratio(FinancialInteger::multiply($a, '2'), FinancialInteger::add($b, $c)) : null;
        };
        $growth = function ($a, $b) use ($ratio) {
            return $a !== null && $b !== null ? $ratio(FinancialInteger::add($a, FinancialInteger::negate($b)), $b) : null;
        };
        $metrics = ['roe' => $average($value('profit'), $value('equity'), $value('equity', 'previous')),
            'roa' => $average($value('profit'), $value('assets'), $value('assets', 'previous')),
            'net_margin' => $ratio($value('profit'), $value('revenue')),
            'debt_ratio' => $ratio($value('liabilities'), $value('equity')),
            'current_ratio' => $ratio($value('current_assets'), $value('current_liabilities')),
            'revenue_growth' => $growth($value('revenue'), $value('revenue', 'previous')),
            'operating_growth' => $growth($value('operating'), $value('operating', 'previous')),
            'profit_growth' => $growth($value('profit'), $value('profit', 'previous'))];
        if ($invalid) $metrics = array_fill_keys(array_keys($metrics), null);
        $amounts = [];
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $v = $value($name);
            // SQL filter columns use whole KRW units only, bounded by signed BIGINT.
            $integer = $v !== null && str_ends_with($v, str_repeat('0', 30)) ? FinancialInteger::normalize(substr($v, 0, -30)) : null;
            if ($v === '0') $integer = '0';
            if ($integer !== null && (strlen(ltrim($integer, '-')) > 18)) $integer = null;
            $amounts[$name] = $integer === null ? null : (int) $integer;
        }
        return ['valid' => ! $invalid, 'complete' => $complete, 'accounts' => $accounts, 'period_accounts' => $periodAccounts, 'currency' => count($currencies) === 1 ? array_key_first($currencies) : null,
            'receipt' => count($receipts) === 1 ? (string) array_key_first($receipts) : null, 'ratios' => $metrics, 'amounts' => $amounts];
    }
}
