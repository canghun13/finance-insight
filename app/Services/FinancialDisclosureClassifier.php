<?php

namespace App\Services;

/** Conservative classification: uncertain filings are never made collectible. */
class FinancialDisclosureClassifier
{
    /** A list response may contain filings of a different requested detail type. */
    public function titleType(string $name): ?string
    {
        if (! preg_match('/(?:사업보고서|반기보고서|분기보고서)/u', $name, $match)) return null;
        return ['사업보고서' => 'A001', '반기보고서' => 'A002', '분기보고서' => 'A003'][$match[0]];
    }

    public function classify(string $detailType, string $name, ?string $remarks, ?int $closingMonth): array
    {
        if (str_contains($remarks ?? '', '철') || str_contains($name, '철회')) return ['status' => 'held', 'reason' => 'withdrawn'];
        if (str_contains($name, '정정') || str_contains($remarks ?? '', '정')) return ['status' => 'held', 'reason' => 'correction'];
        $titleType = $this->titleType($name);
        if ($titleType !== null && $titleType !== $detailType) return ['status' => 'held', 'reason' => 'report_type_mismatch'];
        if ($closingMonth !== 12) return ['status' => 'held', 'reason' => 'fiscal_period_unknown'];
        if (! preg_match('/\A(사업보고서|반기보고서|분기보고서)\s*\((\d{4})\.(0[1-9]|1[0-2])\)\z/u', trim($name), $match)) {
            return ['status' => 'held', 'reason' => 'report_period_unknown'];
        }
        $month = (int) $match[3];
        $mapping = [
            'A001' => ['사업보고서', 12 => '11011'],
            'A002' => ['반기보고서', 6 => '11012'],
            'A003' => ['분기보고서', 3 => '11013', 9 => '11014'],
        ];
        if (! isset($mapping[$detailType]) || $mapping[$detailType][0] !== $match[1] || ! isset($mapping[$detailType][$month])) {
            return ['status' => 'held', 'reason' => 'report_type_mismatch'];
        }
        return ['status' => 'candidate', 'year' => (int) $match[2], 'report' => $mapping[$detailType][$month]];
    }
}
