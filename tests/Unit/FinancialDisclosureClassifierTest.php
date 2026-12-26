<?php

namespace Tests\Unit;

use App\Services\FinancialDisclosureClassifier;
use PHPUnit\Framework\TestCase;

class FinancialDisclosureClassifierTest extends TestCase
{
    public function test_only_unambiguous_calendar_periods_are_candidates(): void
    {
        $classifier = new FinancialDisclosureClassifier;
        $this->assertSame(['status' => 'candidate', 'year' => 2027, 'report' => '11013'], $classifier->classify('A003', '분기보고서 (2027.03)', null, 12));
        $this->assertSame('fiscal_period_unknown', $classifier->classify('A003', '분기보고서 (2027.03)', null, null)['reason']);
        $this->assertSame('fiscal_period_unknown', $classifier->classify('A003', '분기보고서 (2027.03)', null, 3)['reason']);
        $this->assertSame('correction', $classifier->classify('A003', '[기재정정]분기보고서 (2027.03)', null, 12)['reason']);
        $this->assertSame('withdrawn', $classifier->classify('A003', '분기보고서 (2027.03)', '철', 12)['reason']);
        $this->assertSame('report_type_mismatch', $classifier->classify('A002', '분기보고서 (2027.03)', null, 12)['reason']);
        $this->assertSame('report_type_mismatch', $classifier->classify('A002', '분기보고서 (2027.03)', null, null)['reason']);
        $this->assertSame('A003', $classifier->titleType('[기재정정]분기보고서 (2027.03)'));
        $this->assertSame('report_period_unknown', $classifier->classify('A003', '분기보고서', null, 12)['reason']);
    }
}
