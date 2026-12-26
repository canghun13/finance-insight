<?php

namespace App\Services;

use RuntimeException;

/** Atomic, per-run progress records; caller holds the build lock. */
class BuildCleanupAudit
{
    private function directory(): string
    {
        $parent = storage_path('app/private');
        if (! is_dir($parent) || realpath($parent) !== $parent) throw new RuntimeException('unsafe_private_directory');
        $dir = $parent.'/build-cleanup-results';
        if (! file_exists($dir) && ! @mkdir($dir, 0700)) throw new RuntimeException('audit_directory');
        if (is_link($dir) || ! is_dir($dir) || realpath($dir) !== $dir) throw new RuntimeException('unsafe_audit_directory');
        return $dir;
    }

    public function write(array $record): void
    {
        $dir = $this->directory();
        if (! preg_match('/\A[a-f0-9]{32}\z/', $record['id'] ?? '')) throw new RuntimeException('invalid_audit_id');
        $path = $dir.'/'.$record['id'].'.json';
        if (is_link($path) || (file_exists($path) && ! is_file($path))) throw new RuntimeException('unsafe_audit_file');
        $tmp = tempnam($dir, '.audit-');
        if ($tmp === false) throw new RuntimeException('audit_write');
        try {
            if (! chmod($tmp, 0600)) throw new RuntimeException('audit_write');
            $bytes = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $handle = fopen($tmp, 'wb');
            if (! $handle) throw new RuntimeException('audit_write');
            try {
                if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) throw new RuntimeException('audit_write');
                if (function_exists('fsync') && ! fsync($handle)) throw new RuntimeException('audit_write');
            } finally { fclose($handle); }
            if (is_link($path) || ! rename($tmp, $path)) throw new RuntimeException('audit_write');
            if (PHP_OS_FAMILY === 'Linux' && function_exists('fsync')) {
                $directoryHandle = @fopen($dir, 'r');
                if (! $directoryHandle) throw new RuntimeException('audit_sync');
                try { if (! @fsync($directoryHandle)) throw new RuntimeException('audit_sync'); }
                finally { fclose($directoryHandle); }
            }
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    /** Resolve interrupted writes without crediting an unconfirmed deletion. */
    public function recover(string $build): void
    {
        $dir = $this->directory();
        foreach (scandir($dir) as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.audit-')) continue;
            if (! preg_match('/\A[a-f0-9]{32}\.json\z/', $name)) throw new RuntimeException('unknown_audit_file');
            $path = $dir.'/'.$name;
            if (is_link($path) || ! is_file($path)) throw new RuntimeException('unsafe_audit_file');
            $record = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($record) || ($record['version'] ?? null) !== 1 || ($record['id'] ?? null).'.json' !== $name || ! is_array($record['attempts'] ?? null)
                || ! in_array($record['status'] ?? null, ['running', 'completed', 'interrupted', 'dry_run'], true)) throw new RuntimeException('invalid_audit');
            if (($record['status'] ?? null) !== 'running') continue;
            foreach ($record['attempts'] as &$attempt) {
                if (($attempt['state'] ?? null) !== 'pending') continue;
                $asset = $attempt['file'] ?? null;
                if (! is_string($asset) || ! preg_match('/\Aassets\/[A-Za-z0-9_.-]+\z/', $asset) || str_contains($asset, '..') || ! preg_match('/\A[a-f0-9]{64}\z/', $attempt['sha256'] ?? '')) throw new RuntimeException('invalid_audit');
                $candidate = $build.'/'.$asset;
                if (is_link($candidate)) throw new RuntimeException('unsafe_interrupted_asset');
                if (! file_exists($candidate)) { $attempt['state'] = 'absent_after_interruption'; continue; }
                if (! is_file($candidate) || realpath($candidate) !== $candidate || hash_file('sha256', $candidate) !== $attempt['sha256']) throw new RuntimeException('interrupted_asset_changed');
                $attempt['state'] = 'retained_after_interruption';
            }
            unset($attempt);
            $record['status'] = 'interrupted';
            $this->write($record);
        }
    }
}
