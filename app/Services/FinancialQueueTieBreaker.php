<?php

namespace App\Services;

use RuntimeException;

class FinancialQueueTieBreaker
{
    /** Caller holds the exclusive automation file lock. */
    public function choose($handle): bool
    {
        rewind($handle);
        $previous = trim((string) stream_get_contents($handle, 32));
        $discovery = $previous !== 'discovery';
        $value = $discovery ? 'discovery' : 'standard';
        rewind($handle);
        if (! ftruncate($handle, 0) || fwrite($handle, $value) !== strlen($value) || ! fflush($handle)) throw new RuntimeException('queue_selection_write');
        return $discovery;
    }
}
