<?php

namespace Tests\Unit;

use App\Services\FinancialQueueTieBreaker;
use PHPUnit\Framework\TestCase;

class FinancialQueueTieBreakerTest extends TestCase
{
    public function test_repeated_ties_alternate_across_instances(): void
    {
        $file = tmpfile();
        try {
            $this->assertTrue((new FinancialQueueTieBreaker)->choose($file));
            $this->assertFalse((new FinancialQueueTieBreaker)->choose($file));
            $this->assertTrue((new FinancialQueueTieBreaker)->choose($file));
            $this->assertFalse((new FinancialQueueTieBreaker)->choose($file));
        } finally { fclose($file); }
    }
}
