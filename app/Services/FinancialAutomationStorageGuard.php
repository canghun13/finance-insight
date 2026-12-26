<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class FinancialAutomationStorageGuard
{
    /** Measurements are independent: filesystem free space is not account quota. */
    public function measurements(): array
    {
        $free = [];
        foreach ([base_path(), storage_path(), database_path()] as $path) {
            $value = @disk_free_space($path);
            $free[] = $value === false ? null : (int) $value;
        }
        $database = null;
        try {
            $connection = DB::connection();
            if ($connection->getDriverName() === 'sqlite') {
                $pages = (array) $connection->selectOne('PRAGMA page_count');
                $size = (array) $connection->selectOne('PRAGMA page_size');
                $database = (int) reset($pages) * (int) reset($size);
            } elseif ($connection->getDriverName() === 'mysql') {
                $row = $connection->selectOne('SELECT SUM(data_length + index_length) AS bytes FROM information_schema.tables WHERE table_schema = DATABASE()');
                if ($row && $row->bytes !== null) $database = (int) $row->bytes;
            }
        } catch (Throwable $exception) { /* Unknown is reported separately. */ }

        $quota = null;
        $quotaReport = ['status' => 'configuration'];
        $path = config('financial_automation.quota_report_path');
        $age = config('financial_automation.quota_report_max_age_seconds');
        try { $settings = app(FinancialAccountStorageReport::class)->settings(); } catch (Throwable $exception) { $settings = null; }
        if ($settings && ctype_digit((string) $age) && (int) $age > 0
            && ctype_digit((string) config('financial_automation.min_quota_free_bytes')) && (int) config('financial_automation.min_quota_free_bytes') > 0) {
            $quotaReport = ['status' => 'missing'];
            if (is_file($path) && is_readable($path)) {
            $raw = @file_get_contents($path, false, null, 0, 4097);
            $report = $raw !== false && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
            $quotaReport = ['status' => 'invalid'];
            if (is_array($report) && in_array($report['status'] ?? null, ['failed', 'measuring'], true)) $quotaReport = ['status' => 'failed', 'error' => in_array($report['error'] ?? null, ['home_measurement', 'database_measurement', 'measurement_timeout', 'measurement_failed', 'measurement_invalid'], true) ? $report['error'] : null];
            elseif (is_array($report) && ($report['status'] ?? null) === 'ok' && ($report['method'] ?? null) === 'home_du_plus_mariadb_estimate'
                && is_int($report['used_bytes'] ?? null) && is_int($report['limit_bytes'] ?? null) && is_int($report['measured_at'] ?? null)
                && is_int($report['home_bytes'] ?? null) && is_int($report['database_bytes'] ?? null) && is_int($report['correction_bytes'] ?? null)
                && $report['home_bytes'] > 0 && $report['database_bytes'] >= 0 && $report['correction_bytes'] >= 0
                && $report['home_bytes'] <= PHP_INT_MAX - $report['database_bytes'] && $report['home_bytes'] + $report['database_bytes'] <= PHP_INT_MAX - $report['correction_bytes']
                && $report['used_bytes'] === $report['home_bytes'] + $report['database_bytes'] + $report['correction_bytes']
                && $report['limit_bytes'] === $settings['limit'] && $report['correction_bytes'] === $settings['correction']
                && ($report['database_connection'] ?? null) === $settings['connection'] && ($report['databases'] ?? null) === $settings['databases']) {
                $quotaReport = ['status' => $report['measured_at'] > time() ? 'future' : (time() - $report['measured_at'] > (int) $age ? 'expired' : 'valid'),
                    'used_bytes' => $report['used_bytes'], 'correction_bytes' => $report['correction_bytes'], 'measured_at' => $report['measured_at']];
                if ($quotaReport['status'] === 'valid') {
                $quota = $report['limit_bytes'] - $report['used_bytes'];
                $quotaReport['free_bytes'] = $quota;
                }
            }
            }
        }
        return ['filesystem_free_bytes' => in_array(null, $free, true) ? null : min($free),
            'database_bytes' => $database, 'memory_bytes' => memory_get_usage(true), 'quota_free_bytes' => $quota, 'quota_report' => $quotaReport];
    }

    public function check(?array $values = null): ?string
    {
        foreach (['min_filesystem_free_bytes', 'max_database_bytes', 'max_memory_bytes'] as $key) {
            $value = config('financial_automation.'.$key);
            if (! ctype_digit((string) $value) || (int) $value < 1) return 'configuration';
        }
        $values ??= $this->measurements();
        if ($values['filesystem_free_bytes'] === null) return 'filesystem_unknown';
        if ($values['filesystem_free_bytes'] < (int) config('financial_automation.min_filesystem_free_bytes')) return 'filesystem_full';
        if ($values['database_bytes'] === null) return 'database_unknown';
        if ($values['database_bytes'] >= (int) config('financial_automation.max_database_bytes')) return 'database_full';
        if ($values['memory_bytes'] >= (int) config('financial_automation.max_memory_bytes')) return 'memory_limit';
        if ($values['quota_report']['status'] === 'configuration') return 'configuration';
        if ($values['quota_free_bytes'] === null) return 'quota_unknown';
        if ($values['quota_free_bytes'] < (int) config('financial_automation.min_quota_free_bytes')) return 'quota_full';
        return null;
    }
}
