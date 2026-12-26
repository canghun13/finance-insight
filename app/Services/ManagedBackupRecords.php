<?php

namespace App\Services;

use RuntimeException;

/** Records are advisory: neither this service nor the policy deletes backups. */
class ManagedBackupRecords
{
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

    public function candidates(BackupRetentionPolicy $policy, int $now): array
    {
        $records = [];
        $backupDir = storage_path('app/private/managed-backups');
        foreach (glob($this->directory().'/*.json') ?: [] as $path) {
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($row) || ! preg_match('/\A[a-f0-9]{32}\z/', $row['id'] ?? '') || basename($path) !== $row['id'].'.json') throw new RuntimeException('invalid_record');
            if (($row['status'] ?? null) !== 'completed' || ($row['verified'] ?? null) !== true) continue;
            $file = $row['file'] ?? '';
            if (! is_string($file) || ! preg_match('/\A[a-f0-9]{32}\.(?:sql|sqlite)\.gz\z/', $file)) throw new RuntimeException('invalid_record');
            $full = $backupDir.'/'.$file;
            if (realpath($backupDir) !== $backupDir || is_link($full) || realpath($full) !== $full || ! is_file($full) || (lstat($full)['nlink'] ?? 0) !== 1
                || filesize($full) !== ($row['size_bytes'] ?? null) || hash_file('sha256', $full) !== ($row['sha256'] ?? null)) continue;
            $records[] = ['id' => $row['id'], 'type' => $row['type'], 'completed_at' => $row['completed_at'], 'verified' => true, 'managed' => true];
        }
        return $policy->candidates($records, $now);
    }

    /** @return array<int, array{id:string,file:string,size_bytes:int}> */
    public function candidateDetails(BackupRetentionPolicy $policy, int $now): array
    {
        $details = [];
        foreach ($this->candidates($policy, $now) as $id) {
            $path = $this->directory().'/'.$id.'.json';
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_record');
            $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (($row['id'] ?? null) !== $id || ! is_string($row['file'] ?? null) || ! is_int($row['size_bytes'] ?? null)) throw new RuntimeException('invalid_record');
            $details[] = ['id' => $id, 'file' => $row['file'], 'size_bytes' => $row['size_bytes']];
        }
        return $details;
    }
}
