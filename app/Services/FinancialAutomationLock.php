<?php

namespace App\Services;

class FinancialAutomationLock
{
    /** @return resource|false */
    public function acquire()
    {
        $handle = @fopen(storage_path('framework/cache/financial-automation.lock'), PHP_OS_FAMILY === 'Windows' ? 'c+' : 'c+e');
        if (! $handle) return false;
        if (! flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return false; }
        return $handle;
    }

    /** @param resource $handle */
    public function release($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
