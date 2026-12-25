<?php

namespace App\Services;

use RuntimeException;

class FinancialAutomationResourceException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
