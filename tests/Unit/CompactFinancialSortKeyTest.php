<?php

namespace Tests\Unit;

use App\Services\CompactFinancialSortKey as Compact;
use App\Services\FinancialSortKey as Legacy;
use PHPUnit\Framework\TestCase;

class CompactFinancialSortKeyTest extends TestCase
{
    public function test_boundaries_have_the_same_order_as_legacy_keys(): void
    {
        $values = ['0', '-0', '1', '-1', '10', '-10', '100', '-100', '101', '-101'];
        for ($length = 1; $length <= 131; $length++) {
            for ($digit = 1; $digit <= 9; $digit++) {
                $value = (string) $digit.str_repeat('0', $length - 1);
                $values[] = $value;
                $values[] = '-'.$value;
                if ($length > 1) { $values[] = $value.'1'; if ($length < 131) $values[] = '-'.$value.'1'; }
            }
        }
        $values = array_values(array_unique(array_filter($values, fn ($v) => Compact::fromScaled($v) !== null)));
        usort($values, fn ($a, $b) => strcmp(Legacy::fromScaled($a), Legacy::fromScaled($b)));
        for ($i = 1; $i < count($values); $i++) {
            $old = strcmp(Legacy::fromScaled($values[$i - 1]), Legacy::fromScaled($values[$i]));
            $new = strcmp(Compact::fromScaled($values[$i - 1]), Compact::fromScaled($values[$i]));
            $this->assertSame($old <=> 0, $new <=> 0);
        }
    }

    public function test_validation_and_decimal_normalization(): void
    {
        $this->assertSame(Compact::fromAmount('0'), Compact::fromAmount('-0.00'));
        $this->assertSame(Compact::fromAmount('1.2300'), Compact::fromAmount('1.23'));
        $this->assertNotNull(Compact::fromScaled(str_repeat('9', 131)));
        $this->assertNull(Compact::fromScaled(str_repeat('9', 132)));
        $this->assertNull(Compact::fromAmount('1.'.str_repeat('0', 31)));
        $this->assertNull(Compact::fromAmount('invalid'));
    }

    public function test_input_policy_and_seeded_order_match_legacy(): void
    {
        foreach ([null, '', ' ', '+1', '1e3', '1,23', ' 1,234.50 ', '0001.0', '-0', str_repeat('0', 101), str_repeat('0', 102), '1.'.str_repeat('9', 30), '1.'.str_repeat('9', 31)] as $value) {
            $this->assertSame(Legacy::fromAmount($value) === null, Compact::fromAmount($value) === null);
        }
        mt_srand(841);
        $values = [];
        for ($i = 0; $i < 4000; $i++) {
            $length = mt_rand(1, 131);
            $digits = (string) mt_rand(1, 9);
            for ($j = 1; $j < $length; $j++) $digits .= (string) mt_rand(0, 9);
            $values[] = (mt_rand(0, 1) ? '-' : '').$digits;
        }
        usort($values, fn ($a, $b) => strcmp(Legacy::fromScaled($a), Legacy::fromScaled($b)));
        for ($i = 1; $i < count($values); $i++) {
            $this->assertSame(strcmp(Legacy::fromScaled($values[$i - 1]), Legacy::fromScaled($values[$i])) <=> 0, strcmp(Compact::fromScaled($values[$i - 1]), Compact::fromScaled($values[$i])) <=> 0);
        }
    }

    public function test_sqlite_binary_order_and_range(): void
    {
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE sample (k TEXT COLLATE BINARY, value TEXT)');
        $insert = $db->prepare('INSERT INTO sample VALUES (?, ?)');
        $values = ['-1000', '-101', '-100', '-99', '-10', '-1', '0', '1', '10', '99', '100', '101', '1000'];
        foreach ($values as $value) $insert->execute([Compact::fromScaled($value), $value]);
        $this->assertSame($values, $db->query('SELECT value FROM sample ORDER BY k')->fetchAll(\PDO::FETCH_COLUMN));
        $range = $db->prepare('SELECT value FROM sample WHERE k >= ? AND k <= ? ORDER BY k');
        $range->execute([Compact::fromScaled('-100'), Compact::fromScaled('100')]);
        $this->assertSame(array_slice($values, 2, 9), $range->fetchAll(\PDO::FETCH_COLUMN));
    }
}
