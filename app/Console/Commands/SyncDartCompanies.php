<?php

namespace App\Console\Commands;

use App\Services\DartSyncException;
use App\Services\OpenDartService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncDartCompanies extends Command
{
    protected $signature = 'dart:sync-companies';

    protected $description = 'Synchronize listed companies from Open DART';

    public function handle(OpenDartService $service): int
    {
        try {
            $count = $service->syncCompanies();
            $this->info("Synchronized {$count} companies.");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Only use allowlisted diagnostic fields, never the underlying exception.
            $diagnostic = $exception instanceof DartSyncException
                ? $exception
                : new DartSyncException('unknown', 'unexpected_error');
            $context = ['stage' => $diagnostic->stage, 'reason' => $diagnostic->reason];
            if ($diagnostic->status !== null) {
                $context['status'] = $diagnostic->status;
            }
            try {
                Log::error('Open DART company synchronization failed.', $context);
            } catch (Throwable $loggingException) {
                $this->warn('The diagnostic log could not be written.');
            }
            $details = "stage={$diagnostic->stage}, reason={$diagnostic->reason}";
            if ($diagnostic->status !== null) {
                $details .= ", status={$diagnostic->status}";
            }
            $this->error("Company synchronization failed. Existing data was preserved. ({$details})");

            return self::FAILURE;
        }
    }
}
