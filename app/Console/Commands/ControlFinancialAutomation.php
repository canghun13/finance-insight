<?php

namespace App\Console\Commands;

use App\Services\FinancialAutomationControl;
use Illuminate\Console\Command;

class ControlFinancialAutomation extends Command
{
    protected $signature = 'dart:automation-control {action : pause or resume} {job}';
    protected $description = 'Pause or explicitly resume a financial automation job.';

    public function handle(FinancialAutomationControl $control): int
    {
        $action = $this->argument('action');
        $id = (string) $this->argument('job');
        if (! in_array($action, ['pause', 'resume'], true) || ! ctype_digit($id) || (int) $id < 1) return self::FAILURE;
        if (! $control->change($action, (int) $id)) { $this->error('Automation is busy or the job cannot be changed.'); return self::FAILURE; }
        return self::SUCCESS;
    }
}
