<?php

namespace App\Services;

/** Exact signed integer operations, implemented without optional PHP extensions. */
final class FinancialInteger
{
    public static function normalize(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $digits = ltrim($negative ? substr($value, 1) : $value, '0');
        return $digits === '' ? '0' : ($negative ? '-' : '').$digits;
    }

    public static function negate(string $a): string
    {
        $a = self::normalize($a);
        return $a === '0' ? '0' : (str_starts_with($a, '-') ? substr($a, 1) : '-'.$a);
    }

    private static function compareAbs(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private static function addAbs(string $a, string $b): string
    {
        $out = ''; $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
            $sum = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
            $out = ($sum % 10).$out; $carry = intdiv($sum, 10);
        }
        return self::normalize($out);
    }

    private static function subtractAbs(string $a, string $b): string
    {
        $out = ''; $borrow = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0; $i--, $j--) {
            $digit = (int) $a[$i] - ($j >= 0 ? (int) $b[$j] : 0) - $borrow;
            $borrow = $digit < 0 ? 1 : 0; $out = ($digit + 10 * $borrow).$out;
        }
        return self::normalize($out);
    }

    public static function add(string $a, string $b): string
    {
        $a = self::normalize($a); $b = self::normalize($b);
        $an = str_starts_with($a, '-'); $bn = str_starts_with($b, '-');
        $aa = ltrim($a, '-'); $bb = ltrim($b, '-');
        if ($an === $bn) return self::normalize(($an ? '-' : '').self::addAbs($aa, $bb));
        $compare = self::compareAbs($aa, $bb);
        if ($compare === 0) return '0';
        return self::normalize(($compare > 0 ? ($an ? '-' : '') : ($bn ? '-' : '')).($compare > 0 ? self::subtractAbs($aa, $bb) : self::subtractAbs($bb, $aa)));
    }

    public static function multiply(string $a, string $b): string
    {
        $a = self::normalize($a); $b = self::normalize($b);
        $negative = str_starts_with($a, '-') !== str_starts_with($b, '-');
        $a = ltrim($a, '-'); $b = ltrim($b, '-'); $result = '0';
        for ($j = strlen($b) - 1; $j >= 0; $j--) {
            $carry = 0; $part = str_repeat('0', strlen($b) - 1 - $j);
            for ($i = strlen($a) - 1; $i >= 0; $i--) {
                $product = (int) $a[$i] * (int) $b[$j] + $carry;
                $part = ($product % 10).$part; $carry = intdiv($product, 10);
            }
            if ($carry) $part = $carry.$part;
            $result = self::addAbs($result, self::normalize($part));
        }
        return self::normalize(($negative ? '-' : '').$result);
    }

    /** Percentage scaled by 100, rounded half away from zero; null on overflow. */
    public static function percent(string $numerator, string $denominator): ?int
    {
        $numerator = self::normalize($numerator); $denominator = self::normalize($denominator);
        if ($denominator === '0' || str_starts_with($denominator, '-')) return null;
        $negative = str_starts_with($numerator, '-');
        $input = ltrim($numerator, '-').'0000'; $remainder = '0'; $quotient = '';
        foreach (str_split($input) as $digit) {
            $remainder = self::normalize($remainder.$digit); $q = 0;
            while (self::compareAbs($remainder, $denominator) >= 0) { $remainder = self::subtractAbs($remainder, $denominator); $q++; }
            $quotient .= (string) $q;
        }
        $quotient = self::normalize($quotient);
        if (self::compareAbs(self::addAbs($remainder, $remainder), $denominator) >= 0) $quotient = self::addAbs($quotient, '1');
        if (self::compareAbs($quotient, (string) PHP_INT_MAX) > 0) return null;
        return ($negative ? -1 : 1) * (int) $quotient;
    }

    /** Decimal input represented in common 10^-30 units. */
    public static function amount(?string $input): ?string
    {
        if ($input === null || ! preg_match('/^-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?$/D', trim($input))) return null;
        $value = str_replace(',', '', trim($input));
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        if (strlen($whole) + strlen($fraction) > 100 || strlen($fraction) > 30) return null;
        return self::normalize($whole.str_pad($fraction, 30, '0'));
    }
}
