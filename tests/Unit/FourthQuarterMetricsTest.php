<?php

namespace Tests\Unit;

use App\Services\FinancialInteger;
use App\Services\FourthQuarterMetrics;
use PHPUnit\Framework\TestCase;

class FourthQuarterMetricsTest extends TestCase
{
    private function snapshots(): array
    {
        $annualAmounts = []; $annualPeriods = []; $quarterPeriods = [];
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $annualAmounts[$name] = ['current' => FinancialInteger::amount('1000'), 'previous' => FinancialInteger::amount('800')];
            $annualPeriods[$name] = ['statement' => 'IS', 'thstrm_dt' => '2024.07.01 ~ 2025.06.30', 'frmtrm_dt' => '2023.07.01 ~ 2024.06.30'];
            $quarterPeriods[$name] = ['statement' => 'IS', 'thstrm_dt' => '2024.07.01 ~ 2025.03.31', 'frmtrm_dt' => '2023.07.01 ~ 2024.03.31', 'cumulative' => '700', 'prior_year_cumulative' => '600'];
        }
        $base = ['company_id' => 1, 'year' => 2025, 'scope' => 'CFS', 'currency' => 'KRW'];
        return [(object) ($base + ['report' => '11011', 'accounts' => json_encode($annualAmounts), 'period_accounts' => json_encode($annualPeriods)]), (object) ($base + ['report' => '11014', 'period_accounts' => json_encode($quarterPeriods)])];
    }

    public function test_non_december_fourth_quarter_and_growth(): void
    {
        [$annual, $quarter] = $this->snapshots();
        $result = (new FourthQuarterMetrics)->calculate($annual, $quarter);
        $this->assertSame('derived_annual_minus_q3', $result['source']);
        $this->assertSame(FinancialInteger::amount('300'), $result['amounts']['revenue']['current_scaled_1e30']);
        $this->assertSame(5000, $result['metrics']['revenue_growth']);
        $this->assertSame(10000, $result['metrics']['operating_margin']);
    }

    public function test_incompatible_scope_currency_and_missing_or_incorrect_period(): void
    {
        [$annual, $quarter] = $this->snapshots();
        $quarter->currency = 'USD';
        $this->assertNull((new FourthQuarterMetrics)->calculate($annual, $quarter));
        $quarter->currency = 'KRW'; $quarter->scope = 'OFS';
        $this->assertNull((new FourthQuarterMetrics)->calculate($annual, $quarter));
        $quarter->scope = 'CFS'; $annual->period_accounts = null;
        $this->assertNull((new FourthQuarterMetrics)->calculate($annual, $quarter));
        [$annual, $quarter] = $this->snapshots();
        $periods = json_decode($quarter->period_accounts, true);
        $periods['revenue']['thstrm_dt'] = '2024.07.01 ~ 2025.02.28';
        $quarter->period_accounts = json_encode($periods);
        $result = (new FourthQuarterMetrics)->calculate($annual, $quarter);
        $this->assertNull($result['amounts']['revenue']['current_scaled_1e30']);
        $this->assertNull($result['metrics']['operating_margin']);
    }

    public function test_loss_turnaround_zero_and_large_amounts(): void
    {
        [$annual, $quarter] = $this->snapshots();
        $amounts = json_decode($annual->accounts, true);
        $periods = json_decode($quarter->period_accounts, true);
        $amounts['revenue']['current'] = FinancialInteger::amount('999999999999999999999999');
        $periods['revenue']['cumulative'] = '1';
        $amounts['profit']['current'] = FinancialInteger::amount('10');
        $periods['profit']['cumulative'] = '20';
        $amounts['profit']['previous'] = FinancialInteger::amount('100');
        $periods['profit']['prior_year_cumulative'] = '100';
        $annual->accounts = json_encode($amounts); $quarter->period_accounts = json_encode($periods);
        $result = (new FourthQuarterMetrics)->calculate($annual, $quarter);
        $this->assertSame(FinancialInteger::amount('999999999999999999999998'), $result['amounts']['revenue']['current_scaled_1e30']);
        $this->assertNull($result['metrics']['profit_growth']);
    }
}
