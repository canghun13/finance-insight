<?php

namespace App\Services;

use RuntimeException;

/** Records are advisory: neither this service nor the policy deletes backups. */
class ManagedBackupRecords
{
    public function completedBackupEvidence(mixed $id): bool
    {
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) return false;
        $record = $this->directory().'/'.$id.'.json';
        if (is_link($record) || ! is_file($record)) return false;
        $row = json_decode(file_get_contents($record), true, 512, JSON_THROW_ON_ERROR);
        $file = $row['file'] ?? null;
        if (($row['id'] ?? null) !== $id || ($row['status'] ?? null) !== 'completed' || ($row['verified'] ?? null) !== true || ($row['report_status'] ?? null) !== 'refreshed'
            || ! is_string($file) || ! preg_match('/\A[a-f0-9]{32}\.(?:sql|sqlite)\.gz\z/', $file)) return false;
        $dir = storage_path('app/private/managed-backups'); $path = $dir.'/'.$file;
        return realpath($dir) === $dir && ! is_link($path) && realpath($path) === $path && is_file($path) && (lstat($path)['nlink'] ?? 0) === 1
            && filesize($path) === ($row['size_bytes'] ?? null) && hash_file('sha256', $path) === ($row['sha256'] ?? null);
    }

    public function maintenanceRecords(): array
    {
        $rows = [];
        foreach (glob($this->directory().'/*.json') ?: [] as $path) {
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $row['id']) || basename($path) !== $row['id'].'.json') throw new RuntimeException('invalid_record');
            if (($row['kind'] ?? null) === 'storage_maintenance' && in_array($row['status'] ?? null, ['running', 'failed'], true)) $rows[] = $row;
        }
        return $rows;
    }

    public function unresolvedMaintenance(string $task): bool
    {
        foreach (glob($this->directory().'/*.json') ?: [] as $path) {
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($row)) throw new RuntimeException('invalid_record');
            if (($row['kind'] ?? null) === 'storage_maintenance' && ($row['task'] ?? null) === $task && in_array($row['status'] ?? null, ['running', 'failed'], true)) return true;
        }
        return false;
    }

    private function directory(): string
    {
        $parent = storage_path('app/private');
        if (realpath($parent) !== $parent) throw new RuntimeException('unsafe_record_parent');
        $dir = $parent.'/managed-backup-results';
        if (! file_exists($dir) && ! @mkdir($dir, 0700)) throw new RuntimeException('record_directory');
        if (is_link($dir) || realpath($dir) !== $dir) throw new RuntimeException('unsafe_record_directory');
        return $dir;
    }

    public function write(array $record): void
    {
        $id = $record['id'] ?? '';
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('record_id');
        $dir = $this->directory();
        $path = $dir.'/'.$id.'.json';
        if (is_link($path)) throw new RuntimeException('unsafe_record');
        $temp = tempnam($dir, '.record-');
        if ($temp === false) throw new RuntimeException('record_write');
        try {
            if (! chmod($temp, 0600)) throw new RuntimeException('record_write');
            $data = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $handle = fopen($temp, 'wb');
            if (! $handle) throw new RuntimeException('record_write');
            try {
                if (fwrite($handle, $data) !== strlen($data) || ! fflush($handle)) throw new RuntimeException('record_write');
                if (function_exists('fsync') && ! fsync($handle)) throw new RuntimeException('record_write');
            } finally { fclose($handle); }
            if (is_link($path) || ! rename($temp, $path)) throw new RuntimeException('record_write');
        } finally { if (is_file($temp)) unlink($temp); }
    }

    public function candidates(BackupRetentionPolicy $policy, int $now, ?string $ignorePendingAuditId = null): array
    {
        $records = [];
        $pending = [];
        $backupDir = storage_path('app/private/managed-backups');
        foreach (glob($this->directory().'/*.json') ?: [] as $path) {
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($row) || ! preg_match('/\A[a-f0-9]{32}\z/', $row['id'] ?? '') || basename($path) !== $row['id'].'.json') throw new RuntimeException('invalid_record');
            if (($row['kind'] ?? null) === 'backup_cleanup' && ($row['status'] ?? null) === 'pending' && $row['id'] !== $ignorePendingAuditId) {
                if (! is_string($row['target'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $row['target'])) throw new RuntimeException('invalid_record');
                $pending[] = $row['target'];
            }
            if (($row['status'] ?? null) !== 'completed' || ($row['verified'] ?? null) !== true) continue;
            $file = $row['file'] ?? '';
            if (! is_string($file) || ! preg_match('/\A[a-f0-9]{32}\.(?:sql|sqlite)\.gz\z/', $file)) throw new RuntimeException('invalid_record');
            $full = $backupDir.'/'.$file;
            if (realpath($backupDir) !== $backupDir || is_link($full) || realpath($full) !== $full || ! is_file($full) || (lstat($full)['nlink'] ?? 0) !== 1
                || filesize($full) !== ($row['size_bytes'] ?? null) || hash_file('sha256', $full) !== ($row['sha256'] ?? null)) continue;
            $records[] = ['id' => $row['id'], 'type' => $row['type'], 'completed_at' => $row['completed_at'], 'verified' => true, 'managed' => true];
        }
        return array_values(array_diff($policy->candidates($records, $now), $pending));
    }

    /** @return array<int, array{id:string,file:string,size_bytes:int}> */
    public function candidateDetails(BackupRetentionPolicy $policy, int $now, ?string $ignorePendingAuditId = null): array
    {
        $details = [];
        foreach ($this->candidates($policy, $now, $ignorePendingAuditId) as $id) {
            $path = $this->directory().'/'.$id.'.json';
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (($row['id'] ?? null) !== $id || ! is_string($row['file'] ?? null) || ! is_int($row['size_bytes'] ?? null)) throw new RuntimeException('invalid_record');
            $details[] = ['id' => $id, 'file' => $row['file'], 'size_bytes' => $row['size_bytes']];
        }
        return $details;
    }

    /** Interrupted deletion records remain on hold; absence is not proof of success. */
    public function pendingReview(): array
    {
        $dir = $this->directory();
        $base = storage_path('app/private/managed-backups');
        $pending = [];
        foreach (glob($dir.'/*.json') ?: [] as $path) {
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (($row['kind'] ?? null) !== 'backup_cleanup' || ($row['status'] ?? null) !== 'pending') continue;
            $target = $row['target'] ?? '';
            $file = $row['file'] ?? '';
            if (! is_string($target) || ! preg_match('/\A[a-f0-9]{32}\z/', $target) || ! is_string($file) || ! preg_match('/\A[a-f0-9]{32}\.(?:sql|sqlite)\.gz\z/', $file)) throw new RuntimeException('invalid_record');
            $originalPath = $dir.'/'.$target.'.json';
            if (is_link($originalPath) || ! is_file($originalPath)) throw new RuntimeException('invalid_record');
            $original = json_decode(file_get_contents($originalPath), true, 512, JSON_THROW_ON_ERROR);
            if (($original['id'] ?? null) !== $target || ($original['file'] ?? null) !== $file || ($original['status'] ?? null) !== 'completed' || ($original['verified'] ?? null) !== true) throw new RuntimeException('invalid_record');
            if (realpath($base) !== $base) throw new RuntimeException('unsafe_backup_directory');
            $full = $base.'/'.$file;
            if (! file_exists($full) && ! is_link($full)) $state = 'absent_unconfirmed';
            elseif (is_link($full) || realpath($full) !== $full || ! is_file($full) || (lstat($full)['nlink'] ?? 0) !== 1) $state = 'unsafe';
            elseif (filesize($full) === ($original['size_bytes'] ?? null) && hash_file('sha256', $full) === ($original['sha256'] ?? null)) $state = 'matching_retained';
            else $state = 'changed';
            $pending[] = ['audit_id' => $row['id'], 'target' => $target, 'state' => $state];
        }
        return $pending;
    }
}
