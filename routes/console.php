<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Services\Administration;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('admin:role {action : grant or revoke} {email}', function () {
    $action = $this->argument('action');
    if (! in_array($action, ['grant', 'revoke'], true)) {
        $this->error('작업은 grant 또는 revoke여야 합니다.');
        return 1;
    }
    try {
        Administration::changeRole($this->argument('email'), $action === 'grant');
        $this->info('관리자 권한을 처리했습니다.');
        return 0;
    } catch (\Throwable $e) {
        $this->error('권한을 변경하지 못했습니다. 회원 상태와 관리자 수를 확인해 주세요.');
        return 1;
    }
})->purpose('Grant or revoke administrator access');
