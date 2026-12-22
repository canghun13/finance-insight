<?php

namespace App\Services;

/**
 * Lexicographically sortable exact signed integers in 10^-30 units.
 * FinancialInteger accepts at most 100 input digits; a Q4 subtraction
 * can add one digit. ASCII digit ordering is identical in SQLite and MySQL.
 */
final class FinancialSortKey
{
    public static function fromScaled(?string $value): ?string
    {
        if ($value === null || ! preg_match('/\A-?[0-9]{1,131}\z/', $value)) return null;
        $normalized = FinancialInteger::normalize($value);
        $negative = str_starts_with($normalized, '-');
        $digits = str_pad(ltrim($normalized, '-'), 131, '0', STR_PAD_LEFT);
        return $negative ? '0'.strtr($digits, '0123456789', '9876543210') : '1'.$digits;
    }

    public static function fromAmount(?string $value): ?string
    {
        if ($value === null || ! preg_match('/\A-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?\z/', trim($value))) return null;
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '', trim($value)), 2), 2, '');
        if (strlen($fraction) > 30 || strlen(ltrim($whole, '-')) + 30 > 131) return null;
        return self::fromScaled($whole.str_pad($fraction, 30, '0'));
    }
}
