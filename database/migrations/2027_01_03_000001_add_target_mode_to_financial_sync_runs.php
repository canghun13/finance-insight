<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_sync_runs', function (Blueprint $table) {
            $table->string('target_mode', 20)->default('standard');
        });
    }

    public function down(): void
    {
        Schema::table('financial_sync_runs', function (Blueprint $table) {
            $table->dropColumn('target_mode');
        });
    }
};