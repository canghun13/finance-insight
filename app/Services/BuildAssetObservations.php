<?php

namespace App\Services;

use RuntimeException;

/** Called while holding the project build lock. Observations are never reset. */
class BuildAssetObservations
{
    public function record(array $assets): array
    {
        $directory = storage_path('app/private');
        if (realpath($directory) !== $directory || ! is_dir($directory)) throw new RuntimeException('unsafe_observation_directory');
        $path = $directory.'/build-asset-observations.json';
        if (is_link($path)) throw new RuntimeException('unsafe_observations');
        $items = [];
        if (file_exists($path)) {
            if (! is_file($path)) throw new RuntimeException('unsafe_observations');
            $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! is_array($data['items'] ?? null)) throw new RuntimeException('invalid_observations');
            foreach ($data['items'] as $item) {
                $this->validate($item);
                if (isset($items[$item['file']])) throw new RuntimeException('duplicate_observation');
                $items[$item['file']] = $item;
            }
        }
        $changed = false;
        foreach ($assets as $asset) {
            $item = ['file' => $asset['file'] ?? null, 'sha256' => $asset['sha256'] ?? null, 'observed_at' => gmdate('Y-m-d\TH:i:s\Z')];
            $this->validate($item);
            if (! isset($items[$item['file']])) { $items[$item['file']] = $item; $changed = true; }
        }
        if ($changed) {
            $tmp = tempnam($directory, '.build-observation-');
            if ($tmp === false) throw new RuntimeException('observation_write');
            try {
                if (! chmod($tmp, 0600)) throw new RuntimeException('observation_write');
                $bytes = json_encode(['version' => 1, 'items' => array_values($items)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $handle = fopen($tmp, 'wb');
                if (! $handle) throw new RuntimeException('observation_write');
                try {
                    if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) throw new RuntimeException('observation_write');
                    if (function_exists('fsync') && ! fsync($handle)) throw new RuntimeException('observation_write');
                } finally { fclose($handle); }
                if (is_link($path) || ! rename($tmp, $path)) throw new RuntimeException('observation_write');
                if (PHP_OS_FAMILY === 'Linux' && function_exists('fsync')) {
                    $directoryHandle = @fopen($directory, 'r');
                    if (! $directoryHandle) throw new RuntimeException('observation_sync');
                    try { if (! @fsync($directoryHandle)) throw new RuntimeException('observation_sync'); }
                    finally { fclose($directoryHandle); }
                }
            } finally { if (is_file($tmp)) @unlink($tmp); }
        }
        return array_values($items);
    }

    private function validate(mixed $item): void
    {
        if (! is_array($item) || ! is_string($item['file'] ?? null) || ! preg_match('/\Aassets\/[A-Za-z0-9_.-]+\z/', $item['file'])
            || str_contains($item['file'], '..') || ! is_string($item['sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $item['sha256'])
            || ! is_string($item['observed_at'] ?? null) || strtotime($item['observed_at']) === false || strtotime($item['observed_at']) > time()) {
            throw new RuntimeException('invalid_observation');
        }
    }
}
