<?php

namespace Tests\Unit;

use App\Services\FinancialInteger;
use App\Services\FinancialSnapshotMapper;
use PHPUnit\Framework\TestCase;

class FinancialScreenerMathTest extends TestCase
{
    public function test_receipt_stays_a_string_for_annual_and_quarterly_reports(): void
    {
        $row = ['account_nm' => '매출액', 'sj_div' => 'IS', 'currency' => 'KRW', 'rcept_no' => '20261113000008',
            'thstrm_amount' => '100', 'frmtrm_amount' => '90', 'thstrm_add_amount' => '300', 'frmtrm_add_amount' => '250'];
        foreach (['11011', '11014'] as $report) {
            $result = (new FinancialSnapshotMapper)->map([$row], $report);
            $this->assertSame('20261113000008', $result['receipt']);
        }
    }
    private function rows(array $case): array
    {
        $names = ['매출액', '영업이익', '당기순이익(손실)', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
        return array_map(fn ($i) => ['account_nm' => $names[$i], 'sj_div' => $i < 3 ? 'IS' : 'BS', 'currency' => 'KRW', 'rcept_no' => '20260301000001', 'thstrm_amount' => $case['current'][$i], 'frmtrm_amount' => $case['previous'][$i] ?? null], array_keys($names));
    }

    public function test_matches_shared_financial_ratio_examples(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../Fixtures/screener-ratios.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            $result = (new FinancialSnapshotMapper)->map($this->rows($case));
            $this->assertSame($case['expected'], array_values($result['ratios']));
        }
    }

    public function test_duplicate_accounts_or_currencies_are_not_silently_selected(): void
    {
        $case = json_decode(file_get_contents(__DIR__.'/../Fixtures/screener-ratios.json'), true, 512, JSON_THROW_ON_ERROR)[0];
        $rows = $this->rows($case); $rows[] = array_replace($rows[0], ['thstrm_amount' => '201']);
        $this->assertFalse((new FinancialSnapshotMapper)->map($rows)['valid']);
        $rows = $this->rows($case); $rows[0]['currency'] = 'USD';
        $this->assertFalse((new FinancialSnapshotMapper)->map($rows)['valid']);
    }

    public function test_identical_profit_rows_only_differing_in_order_are_accepted(): void
    {
        $case = json_decode(file_get_contents(__DIR__.'/../Fixtures/screener-ratios.json'), true, 512, JSON_THROW_ON_ERROR)[0];
        $rows = $this->rows($case);
        $profit = array_replace($rows[2], [
            'corp_code' => '00126380', 'stock_code' => '005930', 'bsns_year' => '2025', 'reprt_code' => '11011',
            'fs_div' => 'CFS', 'fs_nm' => '연결재무제표', 'sj_nm' => '손익계산서',
            'rcept_no' => '20260310002820', 'thstrm_nm' => '제 57 기', 'thstrm_dt' => '2025.01.01 ~ 2025.12.31',
            'thstrm_amount' => '45,206,805,000,000', 'frmtrm_nm' => '제 56 기', 'frmtrm_dt' => '2024.01.01 ~ 2024.12.31',
            'frmtrm_amount' => '34,451,351,000,000', 'bfefrmtrm_nm' => '제 55 기',
            'bfefrmtrm_dt' => '2023.01.01 ~ 2023.12.31', 'bfefrmtrm_amount' => '15,487,100,000,000', 'ord' => '29',
        ]);
        foreach ($rows as &$row) $row['rcept_no'] = '20260310002820';
        unset($row);
        $rows[2] = $profit;
        $rows[] = array_replace($profit, ['ord' => '61']);
        $result = (new FinancialSnapshotMapper)->map($rows);
        $this->assertTrue($result['valid']);
        $this->assertSame(45206805000000, $result['amounts']['profit']);
        $this->assertSame(FinancialInteger::amount('45,206,805,000,000'), $result['accounts']['profit']['current']);
        $this->assertSame(FinancialInteger::amount('34,451,351,000,000'), $result['accounts']['profit']['previous']);

        foreach (['thstrm_amount' => '45,206,805,000,001', 'frmtrm_amount' => '0', 'bfefrmtrm_amount' => '0',
            'currency' => 'USD', 'rcept_no' => '20260310002821', 'thstrm_dt' => '2025.12.31',
            'frmtrm_dt' => '2024.12.31', 'account_nm' => '당기순이익', 'fs_div' => 'OFS', 'extra_field' => 'different'] as $key => $changed) {
            $conflicting = $rows;
            $conflicting[array_key_last($conflicting)][$key] = $changed;
            $this->assertFalse((new FinancialSnapshotMapper)->map($conflicting)['valid'], $key);
        }
    }

    public function test_large_integer_arithmetic_does_not_use_floats(): void
    {
        $this->assertSame(1250, FinancialInteger::percent(FinancialInteger::amount('9007199254740993'), FinancialInteger::amount('72057594037927944')));
        $this->assertNull(FinancialInteger::percent('1', '-1'));
        $this->assertNull(FinancialInteger::amount('12,34'));
    }
}
