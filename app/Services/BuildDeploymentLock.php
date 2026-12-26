<?php

namespace App\Services;

/** Project-local lock for build publication and future build maintenance.
 * Acquire this before a shared storage-report lease; release in reverse order.
 */
class BuildDeploymentLock
{
    /** @return resource|false */
    public function acquire()
    {
        $path = storage_path('framework/cache/build-deployment.lock');
        if (is_link($path)) return false;
        $handle = @fopen($path, PHP_OS_FAMILY === 'Windows' ? 'c+' : 'c+e');
        if (! $handle) return false;
        $stat = fstat($handle);
        $pathStat = @lstat($path);
        if (! $stat || ! $pathStat || ($stat['mode'] & 0170000) !== 0100000
            || $stat['dev'] !== $pathStat['dev'] || $stat['ino'] !== $pathStat['ino']
            || ! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        return $handle;
    }

    /** @param resource $handle */
    public function release($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
