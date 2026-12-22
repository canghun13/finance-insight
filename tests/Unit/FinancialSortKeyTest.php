<?php

namespace Tests\Unit;

use App\Services\FinancialInteger;
use App\Services\FinancialSortKey;
use PHPUnit\Framework\TestCase;

class FinancialSortKeyTest extends TestCase
{
    public function test_exact_sort_order_includes_large_negative_decimal_and_zero(): void
    {
        $values = ['99999999999999999999999999', '-0.01', '0', '-10000000000000000000000000', '0.01', '1', '-1'];
        $keys = array_map(fn ($value) => [$value, FinancialSortKey::fromAmount($value)], $values);
        usort($keys, fn ($a, $b) => strcmp($a[1], $b[1]));
        $this->assertSame(['-10000000000000000000000000', '-1', '-0.01', '0', '0.01', '1', '99999999999999999999999999'], array_column($keys, 0));
        $this->assertSame(FinancialSortKey::fromAmount('0'), FinancialSortKey::fromAmount('-0.00'));
        $this->assertNull(FinancialSortKey::fromAmount(null));
        $this->assertNull(FinancialSortKey::fromAmount('invalid'));
    }

    public function test_direct_and_derived_values_share_scale(): void
    {
        $this->assertSame(FinancialSortKey::fromAmount('9007199254740993'), FinancialSortKey::fromScaled(FinancialInteger::amount('9007199254740993')));
        $this->assertNull(FinancialSortKey::fromScaled(str_repeat('9', 132)));
    }
}
