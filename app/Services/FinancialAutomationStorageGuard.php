<?php

namespace App\Services;

class FinancialAutomationStorageGuard
{
    /** Return a stable error code; unknown quota is never treated as available. */
    public function check(): ?string
    {
        $filesystemMinimum = config('financial_automation.min_filesystem_free_bytes');
        $quotaMinimum = config('financial_automation.min_quota_free_bytes');
        $maxAge = config('financial_automation.quota_report_max_age_seconds');
        $memoryMaximum = config('financial_automation.max_memory_bytes');
        foreach ([$filesystemMinimum, $quotaMinimum, $maxAge, $memoryMaximum] as $value) {
            if (! ctype_digit((string) $value) || (int) $value < 1) return 'configuration';
        }
        // These directories can reside on different mounts. This cannot inspect
        // a database server on a different host or an arbitrary SQLite path.
        foreach ([base_path(), storage_path(), database_path()] as $path) {
            $free = @disk_free_space($path);
            if ($free === false) return 'filesystem_unknown';
            if ($free < (int) $filesystemMinimum) return 'filesystem_full';
        }
        if (memory_get_usage(true) >= (int) $memoryMaximum) return 'memory_limit';

        $path = config('financial_automation.quota_report_path');
        if (! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) return 'quota_unknown';
        $raw = @file_get_contents($path, false, null, 0, 4097);
        if ($raw === false || strlen($raw) > 4096) return 'quota_unknown';
        $report = json_decode($raw, true);
        if (! is_array($report) || ! is_int($report['used_bytes'] ?? null) || ! is_int($report['limit_bytes'] ?? null)
            || ! is_int($report['measured_at'] ?? null) || $report['used_bytes'] < 0 || $report['limit_bytes'] < 1
            || $report['measured_at'] > time() || time() - $report['measured_at'] > (int) $maxAge) return 'quota_unknown';
        if ($report['limit_bytes'] - $report['used_bytes'] < (int) $quotaMinimum) return 'quota_full';
        return null;
    }
}
