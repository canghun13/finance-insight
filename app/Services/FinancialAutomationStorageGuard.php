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
        $path = config('financial_automation.quota_report_path');
        $age = config('financial_automation.quota_report_max_age_seconds');
        if (is_string($path) && $path !== '' && is_file($path) && is_readable($path)
            && ctype_digit((string) $age) && (int) $age > 0) {
            $raw = @file_get_contents($path, false, null, 0, 4097);
            $report = $raw !== false && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
            if (is_array($report) && is_int($report['used_bytes'] ?? null) && is_int($report['limit_bytes'] ?? null)
                && is_int($report['measured_at'] ?? null) && $report['used_bytes'] >= 0 && $report['limit_bytes'] > 0
                && $report['measured_at'] <= time() && time() - $report['measured_at'] <= (int) $age) {
                $quota = $report['limit_bytes'] - $report['used_bytes'];
            }
        }
        return ['filesystem_free_bytes' => in_array(null, $free, true) ? null : min($free),
            'database_bytes' => $database, 'memory_bytes' => memory_get_usage(true), 'quota_free_bytes' => $quota];
    }

    public function check(): ?string
    {
        foreach (['min_filesystem_free_bytes', 'max_database_bytes', 'max_memory_bytes'] as $key) {
            $value = config('financial_automation.'.$key);
            if (! ctype_digit((string) $value) || (int) $value < 1) return 'configuration';
        }
        $values = $this->measurements();
        if ($values['filesystem_free_bytes'] === null) return 'filesystem_unknown';
        if ($values['filesystem_free_bytes'] < (int) config('financial_automation.min_filesystem_free_bytes')) return 'filesystem_full';
        if ($values['database_bytes'] === null) return 'database_unknown';
        if ($values['database_bytes'] >= (int) config('financial_automation.max_database_bytes')) return 'database_full';
        if ($values['memory_bytes'] >= (int) config('financial_automation.max_memory_bytes')) return 'memory_limit';
        if ($values['quota_free_bytes'] !== null) {
            $minimum = config('financial_automation.min_quota_free_bytes');
            if (! ctype_digit((string) $minimum) || (int) $minimum < 1) return 'configuration';
            if ($values['quota_free_bytes'] < (int) $minimum) return 'quota_full';
        }
        return null;
    }
}
