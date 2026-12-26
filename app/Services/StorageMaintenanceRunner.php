<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;

class StorageMaintenanceRunner
{
    public function run(string $command, array $options): array
    {
        $code = Artisan::call($command, $options);
        return ['exit_code' => $code, 'output' => Artisan::output()];
    }
}
