<?php

namespace App\Services;

use RuntimeException;

class DartReadException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $httpStatus = 503)
    {
        parent::__construct($reason);
    }
}
