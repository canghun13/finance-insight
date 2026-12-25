<?php

namespace App\Services;

use RuntimeException;
use Throwable;

final class FinancialStorageReportLease
{
    private function __construct(private mixed $handle, private string $path) {}
    private function __clone() {}

    public static function acquire(FinancialAccountStorageReport $report): self
    {
        $settings = $report->settings();
        $path = $settings['path'];
        if (! is_dir(dirname($path)) || is_link($path) || is_link($path.'.lock')) throw new RuntimeException('report_path');
        // Do not let an exec'd measurement worker retain this lock after the parent dies.
        $handle = @fopen($path.'.lock', PHP_OS_FAMILY === 'Windows' ? 'c' : 'ce');
        if (! $handle) throw new RuntimeException('report_lock');
        try {
            if (! @chmod($path.'.lock', 0600) || ! flock($handle, LOCK_EX | LOCK_NB)) throw new RuntimeException('report_busy');
            $report->refreshLocked($settings);
            return new self($handle, $path);
        } catch (Throwable $exception) {
            fclose($handle);
            throw $exception;
        }
    }

    public function isActive(): bool { return is_resource($this->handle); }
    public function isActiveFor(mixed $path): bool { return $this->isActive() && is_string($path) && $this->path === $path; }

    public function release(): void
    {
        if (! $this->isActive()) return;
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct() { $this->release(); }
}
