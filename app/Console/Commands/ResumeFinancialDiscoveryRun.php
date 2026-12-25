<?php

namespace App\Console\Commands;

use App\Services\FinancialDiscoveryResume;
use Illuminate\Console\Command;

class ResumeFinancialDiscoveryRun extends Command
{
    protected $signature = 'dart:automation-resume-discovery {run}';
    protected $description = 'Resume a held discovery collection after its cause has been resolved.';

    public function handle(FinancialDiscoveryResume $resume): int
    {
        $id = (string) $this->argument('run');
        if (! ctype_digit($id) || ! $resume->resume((int) $id)) return self::FAILURE;
        return self::SUCCESS;
    }
}
