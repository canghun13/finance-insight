<?php

namespace App\Services;

/** Candidate encoding. Not active until storage and deployment are coordinated. */
final class CompactFinancialSortKey
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function fromScaled(?string $value): ?string
    {
        if ($value === null || ! preg_match('/\A-?[0-9]{1,131}\z/', $value)) return null;
        $normalized = FinancialInteger::normalize($value);
        $negative = str_starts_with($normalized, '-');
        $digits = ltrim($normalized, '-');
        if ($digits === '0') return self::prefix(1179);
        $magnitude = (strlen($digits) - 1) * 9 + (int) $digits[0] - 1;
        $tail = substr($digits, 1);
        $trimmed = rtrim($tail, '0');
        $prefix = self::prefix($negative ? 1178 - $magnitude : 1180 + $magnitude);
        return $negative ? $prefix.strtr($trimmed, '0123456789', '9876543210').(strlen($tail) !== strlen($trimmed) ? '~' : '') : $prefix.$trimmed;
    }

    public static function fromAmount(?string $value): ?string
    {
        if ($value === null || ! preg_match('/\A-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?\z/', trim($value))) return null;
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '', trim($value)), 2), 2, '');
        if (strlen($fraction) > 30 || strlen(ltrim($whole, '-')) + 30 > 131) return null;
        return self::fromScaled($whole.str_pad($fraction, 30, '0'));
    }

    private static function prefix(int $rank): string
    {
        return self::ALPHABET[intdiv($rank, 62)].self::ALPHABET[$rank % 62];
    }
}
