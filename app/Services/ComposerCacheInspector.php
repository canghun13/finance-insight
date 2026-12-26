<?php

namespace App\Services;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Only the per-project Composer download cache is eligible. */
class ComposerCacheInspector
{
    public function inspect(string $project): array
    {
        $base = $project.'/storage/framework/cache';
        if (realpath($project) !== $project || realpath($base) !== $base || ! is_dir($base)) throw new RuntimeException('unsafe_cache_parent');
        $expected = $base.'/composer-downloads';
        if (is_link($expected) || (file_exists($expected) && (realpath($expected) !== $expected || ! is_dir($expected)))) throw new RuntimeException('unsafe_cache');
        if (! is_dir($expected)) return ['cache_exists' => false, 'size_bytes' => 0, 'cache_path' => $expected];
        $this->validateTree($expected);
        $env = $this->environment($project);
        foreach (['cache-dir' => '', 'cache-files-dir' => '/files', 'cache-repo-dir' => '/repo', 'cache-vcs-dir' => '/vcs'] as $key => $suffix) {
            $process = new Process(['composer', 'config', $key, '--absolute', '--no-interaction', '--no-plugins', '--no-scripts'], $project, $env);
            $process->setTimeout(15); $process->run();
            if (! $process->isSuccessful()) throw new RuntimeException('composer_config_command_failed');
            if (trim($process->getOutput()) !== $expected.$suffix) throw new RuntimeException('composer_config_'.str_replace('-', '_', $key));
        }
        $du = new Process(['du', '-s', '-B1', '--', $expected]);
        $du->setTimeout(30); $du->run();
        if (! $du->isSuccessful() || ! preg_match('/\A([0-9]+)\s/', $du->getOutput(), $match) || (float) $match[1] > PHP_INT_MAX) throw new RuntimeException('cache_measurement');
        return ['cache_exists' => true, 'size_bytes' => (int) $match[1], 'cache_path' => $expected];
    }

    public function environment(string $project): array
    {
        // Isolate Composer's global config; project config is verified separately.
        $home = $project.'/storage/framework/cache/composer-control';
        if (is_link($home)) throw new RuntimeException('unsafe_composer_home');
        if (! is_dir($home) && ! @mkdir($home, 0700)) throw new RuntimeException('composer_home');
        if (realpath($home) !== $home) throw new RuntimeException('unsafe_composer_home');
        return ['COMPOSER_HOME' => $home, 'COMPOSER_CACHE_DIR' => $project.'/storage/framework/cache/composer-downloads',
            'COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_NO_INTERACTION' => '1'];
    }

    private function validateTree(string $root): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $stat = lstat($entry->getPathname());
            if (! $stat || $entry->isLink() || (! $entry->isDir() && (! $entry->isFile() || $stat['nlink'] !== 1))) throw new RuntimeException('unsafe_cache_entry');
        }
    }
}
