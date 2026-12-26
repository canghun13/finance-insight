<?php

namespace App\Services;

use RuntimeException;

/** Isolated-test-only deletion; the public command remains disabled. */
class ManagedBackupDeletion
{
    public function isIsolated(): bool
    {
        $storage = storage_path();
        $tmp = realpath(sys_get_temp_dir());
        return app()->environment('testing') && is_string($tmp) && realpath($storage) === $storage && str_starts_with($storage, $tmp.'/');
    }

    public function delete(string $id, FinancialStorageReportLease $lease, ManagedBackupRecords $records, BackupRetentionPolicy $policy, FinancialAutomationStorageGuard $guard, ?callable $afterUnlink = null): array
    {
        $storage = storage_path();
        if (! $this->isIsolated()) throw new RuntimeException('isolated_test_required');
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id) || ! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new RuntimeException('invalid_execution');
        $problem = $guard->check();
        if ($problem !== null && $problem !== 'quota_full') throw new RuntimeException('resource_guard');
        $details = array_values(array_filter($records->candidateDetails($policy, time()), fn ($row) => $row['id'] === $id));
        if (count($details) !== 1) throw new RuntimeException('not_candidate');
        $row = $details[0];
        $path = $storage.'/app/private/managed-backups/'.$row['file'];
        $before = lstat($path);
        if (! $before || is_link($path) || realpath($path) !== $path || ! is_file($path) || $before['nlink'] !== 1 || $before['size'] !== $row['size_bytes']) throw new RuntimeException('file_changed');
        $audit = ['id' => bin2hex(random_bytes(16)), 'kind' => 'backup_cleanup', 'status' => 'pending', 'started_at' => time(), 'target' => $id, 'file' => $row['file'], 'actual_reclaimed_bytes' => 0];
        $records->write($audit);
        $problem = $guard->check();
        if (($problem !== null && $problem !== 'quota_full') || ! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new RuntimeException('resource_guard');
        clearstatcache(true, $path);
        $after = lstat($path);
        $again = array_values(array_filter($records->candidateDetails($policy, time(), $audit['id']), fn ($candidate) => $candidate === $row));
        if (! $after || count($again) !== 1 || $before['dev'] !== $after['dev'] || $before['ino'] !== $after['ino'] || $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime'] || $before['ctime'] !== $after['ctime']) throw new RuntimeException('file_changed');
        if (! unlink($path)) throw new RuntimeException('delete_failed');
        if ($afterUnlink) $afterUnlink();
        $audit['status'] = 'completed';
        $audit['deleted_bytes'] = $row['size_bytes'];
        $audit['finished_at'] = time();
        $records->write($audit);
        return $audit;
    }
}
