<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class FinancialAccountStorageReport
{
    public function settings(): array
    {
        $path = config('financial_automation.quota_report_path');
        $connection = config('financial_automation.quota_mysql_connection');
        $names = config('financial_automation.quota_mysql_databases');
        $limit = config('financial_automation.quota_limit_bytes');
        $correction = config('financial_automation.quota_correction_bytes');
        $timeout = config('financial_automation.quota_measure_timeout_seconds');
        if (! is_string($path) || ! str_starts_with($path, '/') || ! is_string($connection) || $connection === '' || ! is_string($names)
            || ! $this->validBytes($limit) || (int) $limit < 1 || ! $this->validBytes($correction)
            || ! ctype_digit((string) $timeout) || (int) $timeout < 1 || (int) $timeout > 600) throw new RuntimeException('configuration');
        $databases = array_map('trim', explode(',', $names));
        if (! $databases || count(array_unique($databases)) !== count($databases)) throw new RuntimeException('configuration');
        foreach ($databases as $name) {
            if (! preg_match('/\A[a-zA-Z0-9_$-]+\z/', $name) || in_array(strtolower($name), ['information_schema', 'performance_schema', 'mysql', 'sys'], true)) throw new RuntimeException('configuration');
        }
        sort($databases, SORT_STRING);
        return compact('path', 'connection', 'databases') + ['limit' => (int) $limit, 'correction' => (int) $correction, 'timeout' => (int) $timeout];
    }

    /** The worker only reads data. The parent enforces a deadline over both du and DB access. */
    public function measure(array $settings): array
    {
        $homeBytes = $this->homeUsage($settings['timeout']);
        try {
        $connection = DB::connection($settings['connection']);
        if ($connection->getDriverName() !== 'mysql') throw new RuntimeException('database_measurement');
        $marks = implode(',', array_fill(0, count($settings['databases']), '?'));
        $schemas = $connection->select("SELECT schema_name FROM information_schema.schemata WHERE schema_name IN ($marks)", $settings['databases']);
        $visible = array_map(fn ($row) => (string) $row->schema_name, $schemas);
        sort($visible, SORT_STRING);
        if ($visible !== $settings['databases']) throw new RuntimeException('database_measurement');
        $row = $connection->selectOne("SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes, COALESCE(SUM(CASE WHEN data_length IS NULL OR index_length IS NULL THEN 1 ELSE 0 END), 0) AS unknown_count FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND table_schema IN ($marks)", $settings['databases']);
        if (! $row || ! $this->validBytes($row->bytes ?? null) || ! $this->validBytes($row->unknown_count ?? null) || (int) $row->unknown_count !== 0) throw new RuntimeException('database_measurement');
        return ['home_bytes' => $homeBytes, 'database_bytes' => (int) $row->bytes];
        } catch (Throwable $exception) { throw new RuntimeException('database_measurement', 0, $exception); }
    }

    protected function homeUsage(int $timeout): int
    {
        $home = getenv('HOME');
        if (! is_string($home) || $home === '' || ! is_dir($home)) throw new RuntimeException('home_measurement');
        $du = new Process(['du', '-s', '-B1', '--', $home]);
        $du->setTimeout($timeout);
        $du->run();
        if (! $du->isSuccessful() || ! preg_match('/\A([0-9]+)\s/', $du->getOutput(), $match) || ! $this->validBytes($match[1])) throw new RuntimeException('home_measurement');
        return (int) $match[1];
    }

    protected function runWorker(int $timeout): array
    {
        $configured = config('financial_automation.quota_worker_artisan');
        $artisan = $configured === null || $configured === '' ? base_path('artisan') : $configured;
        if (! is_string($artisan) || ! str_starts_with($artisan, '/') || str_contains($artisan, "\0") || basename($artisan) !== 'artisan') throw new RuntimeException('configuration');
        $artisan = realpath($artisan);
        if ($artisan === false || ! is_file($artisan) || ! is_readable($artisan) || basename($artisan) !== 'artisan') throw new RuntimeException('configuration');

        // Symfony merges its environment with the parent; false explicitly removes inherited values.
        $inherited = array_merge(array_keys(getenv()), array_keys($_ENV), array_keys($_SERVER));
        $env = [];
        foreach ($inherited as $name) if (is_string($name) && $name !== '' && ! str_contains($name, '=') && ! str_contains($name, "\0")) $env[$name] = false;
        foreach (['HOME', 'PATH', 'TMPDIR', 'LANG', 'LC_ALL'] as $name) {
            $value = getenv($name);
            if ($value !== false) $env[$name] = $value;
        }
        // PHP_BINARY can bypass a hosting wrapper that supplied the active php.ini.
        $command = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if ($ini !== false) { $command[] = '-c'; $command[] = $ini; }
        array_push($command, $artisan, 'dart:storage-report', '--worker');
        $process = new Process($command, dirname($artisan), $env);
        $process->setTimeout($timeout);
        try { $process->run(); } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException $exception) { throw new RuntimeException('measurement_timeout', 0, $exception); }
        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! is_array($data)) {
            $reason = is_array($data) && in_array($data['error'] ?? null, ['home_measurement', 'database_measurement'], true) ? $data['error'] : 'measurement_failed';
            throw new RuntimeException($reason);
        }
        return $data;
    }

    public function refresh(): void
    {
        $lease = $this->beginExecution();
        $lease->release();
    }

    public function beginExecution(): FinancialStorageReportLease
    {
        return FinancialStorageReportLease::acquire($this);
    }

    /** Invoked by the lease only after its exclusive lock is acquired. */
    final public function refreshLocked(array $settings): void
    {
        $path = $settings['path'];
            // Invalidate first: a crash, timeout or failed measurement must not leave a fresh-looking report.
            $this->replace($path, ['status' => 'measuring']);
            try {
                $data = $this->runWorker($settings['timeout']);
                if (! $this->validBytes($data['home_bytes'] ?? null) || (int) $data['home_bytes'] < 1 || ! $this->validBytes($data['database_bytes'] ?? null)) throw new RuntimeException('measurement_failed');
                $home = (int) $data['home_bytes']; $db = (int) $data['database_bytes'];
                if ($home > PHP_INT_MAX - $db || $home + $db > PHP_INT_MAX - $settings['correction']) throw new RuntimeException('measurement_invalid');
                $this->replace($path, ['status' => 'ok', 'method' => 'home_du_plus_mariadb_estimate', 'used_bytes' => $home + $db + $settings['correction'],
                    'limit_bytes' => $settings['limit'], 'measured_at' => time(), 'home_bytes' => $home, 'database_bytes' => $db,
                    'correction_bytes' => $settings['correction'], 'database_connection' => $settings['connection'], 'databases' => $settings['databases']]);
            } catch (Throwable $exception) {
                $reason = in_array($exception->getMessage(), ['home_measurement', 'database_measurement', 'measurement_timeout', 'measurement_invalid'], true) ? $exception->getMessage() : 'measurement_failed';
                $this->replace($path, ['status' => 'failed', 'error' => $reason]);
                throw new RuntimeException($reason, 0, $exception);
            }
    }

    private function validBytes(mixed $value): bool
    {
        if (! (is_int($value) || is_string($value)) || ! ctype_digit((string) $value)) return false;
        $digits = ltrim((string) $value, '0');
        return strlen($digits) < strlen((string) PHP_INT_MAX) || (strlen($digits) === strlen((string) PHP_INT_MAX) && strcmp($digits, (string) PHP_INT_MAX) <= 0);
    }

    private function replace(string $path, array $data): void
    {
        $tmp = @tempnam(dirname($path), '.financial-report-');
        if ($tmp === false) throw new RuntimeException('report_write');
        try {
            if (! chmod($tmp, 0600)) throw new RuntimeException('report_write');
            $bytes = json_encode($data, JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || ! rename($tmp, $path)) throw new RuntimeException('report_write');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
}
