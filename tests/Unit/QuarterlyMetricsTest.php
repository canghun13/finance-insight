<?php

namespace Tests\Unit;

use App\Services\QuarterlyMetrics;
use PHPUnit\Framework\TestCase;

class QuarterlyMetricsTest extends TestCase
{
    private function accounts(): array
    {
        $income = ['statement' => 'IS', 'thstrm_dt' => '2025.01.01 ~ 2025.03.31', 'frmtrm_dt' => '2024.01.01 ~ 2024.03.31', 'quarter' => '200', 'cumulative' => '200', 'prior_year_quarter' => '100', 'prior_year_cumulative' => '100'];
        $balance = ['statement' => 'BS', 'thstrm_dt' => '2025.03.31 현재', 'frmtrm_dt' => '2024.12.31 현재', 'period_end' => '100', 'previous_year_end' => '100'];
        return ['revenue' => $income, 'operating' => $income, 'profit' => $income, 'assets' => $balance, 'equity' => $balance, 'liabilities' => $balance, 'current_assets' => $balance, 'current_liabilities' => $balance];
    }

    public function test_growth_margins_and_balance_ratios_are_exact(): void
    {
        $result = (new QuarterlyMetrics)->calculate($this->accounts(), 'KRW', '11013');
        $this->assertSame(10000, $result['quarter']['revenue_growth']);
        $this->assertSame(10000, $result['quarter']['operating_margin']);
        $this->assertSame(20000, $result['cumulative']['roe']);
        $this->assertSame(10000, $result['balance']['debt_ratio']);
    }

    public function test_nonpositive_denominators_turnaround_and_period_mismatch(): void
    {
        $rows = $this->accounts();
        $rows['profit']['quarter'] = '-10';
        $rows['equity']['previous_year_end'] = '0';
        $rows['revenue']['quarter'] = '0';
        $result = (new QuarterlyMetrics)->calculate($rows, 'KRW', '11013');
        $this->assertNull($result['quarter']['profit_growth']);
        $this->assertNull($result['quarter']['operating_margin']);
        $this->assertNull($result['cumulative']['roe']);
        $rows['profit']['thstrm_dt'] = 'different';
        $this->assertSame(['quarter' => [], 'cumulative' => [], 'balance' => []], (new QuarterlyMetrics)->calculate($rows, 'KRW', '11013'));
    }

    public function test_actual_dart_third_quarter_dates_and_calculated_values(): void
    {
        $rows = $this->accounts();
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $rows[$name]['thstrm_dt'] = '2026.01.01 ~ 2026.09.30';
            $rows[$name]['frmtrm_dt'] = '2025.01.01 ~ 2025.09.30';
        }
        foreach (['assets', 'equity', 'liabilities', 'current_assets', 'current_liabilities'] as $name) {
            $rows[$name]['thstrm_dt'] = '2026.09.30 현재';
            $rows[$name]['frmtrm_dt'] = '2025.12.31 현재';
        }
        $rows['revenue'] = array_merge($rows['revenue'], ['quarter' => '300', 'prior_year_quarter' => '200', 'cumulative' => '900', 'prior_year_cumulative' => '600']);
        $rows['operating'] = array_merge($rows['operating'], ['quarter' => '60', 'prior_year_quarter' => '40', 'cumulative' => '180', 'prior_year_cumulative' => '120']);
        $rows['profit'] = array_merge($rows['profit'], ['quarter' => '30', 'prior_year_quarter' => '20', 'cumulative' => '90', 'prior_year_cumulative' => '60']);
        $rows['equity']['period_end'] = '200'; $rows['equity']['previous_year_end'] = '100';
        $rows['assets']['period_end'] = '400'; $rows['assets']['previous_year_end'] = '200';
        $rows['liabilities']['period_end'] = '100';
        $rows['current_assets']['period_end'] = '300'; $rows['current_liabilities']['period_end'] = '150';
        $result = (new QuarterlyMetrics)->calculate($rows, 'KRW', '11014');
        $this->assertSame(5000, $result['quarter']['revenue_growth']);
        $this->assertSame(2000, $result['quarter']['operating_margin']);
        $this->assertSame(1000, $result['quarter']['net_margin']);
        $this->assertSame(5000, $result['cumulative']['profit_growth']);
        $this->assertSame(2000, $result['cumulative']['operating_margin']);
        $this->assertSame(6000, $result['cumulative']['roe']);
        $this->assertSame(3000, $result['cumulative']['roa']);
        $this->assertSame(5000, $result['balance']['debt_ratio']);
        $this->assertSame(20000, $result['balance']['current_ratio']);
        $this->assertSame(['quarter' => [], 'cumulative' => [], 'balance' => []], (new QuarterlyMetrics)->calculate($rows, 'KRW', '11012'));
        $rows['assets']['frmtrm_dt'] = '2025.09.30 현재';
        $this->assertSame(['quarter' => [], 'cumulative' => [], 'balance' => []], (new QuarterlyMetrics)->calculate($rows, 'KRW', '11014'));
    }

    public function test_non_december_fiscal_year(): void
    {
        $rows = $this->accounts();
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $rows[$name]['thstrm_dt'] = '2025.07.01 ~ 2026.03.31';
            $rows[$name]['frmtrm_dt'] = '2024.07.01 ~ 2025.03.31';
        }
        foreach (['assets', 'equity', 'liabilities', 'current_assets', 'current_liabilities'] as $name) {
            $rows[$name]['thstrm_dt'] = '2026.03.31 현재';
            $rows[$name]['frmtrm_dt'] = '2025.06.30 현재';
        }
        $this->assertSame(10000, (new QuarterlyMetrics)->calculate($rows, 'KRW', '11014')['quarter']['revenue_growth']);
    }
}
