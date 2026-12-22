<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financial_sync_runs', function (Blueprint $table) {
            $table->char('report', 5)->default('11011');
            $table->index(['year', 'report', 'id'], 'sync_period_idx');
        });
        Schema::table('financial_snapshots', function (Blueprint $table) {
            $table->text('period_accounts')->nullable();
            $table->index(['year', 'report', 'scope'], 'fs_period_idx');
        });
    }
    public function down(): void
    {
        Schema::table('financial_snapshots', function (Blueprint $table) {
            $table->dropIndex('fs_period_idx');
            $table->dropColumn('period_accounts');
        });
        Schema::table('financial_sync_runs', function (Blueprint $table) {
            $table->dropIndex('sync_period_idx');
            $table->dropColumn('report');
        });
    }
};
