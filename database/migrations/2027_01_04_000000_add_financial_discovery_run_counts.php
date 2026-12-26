<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financial_discovery_runs', function (Blueprint $table) {
            $table->unsignedInteger('response_count')->nullable();
            $table->unsignedInteger('duplicate_count')->nullable();
            $table->unsignedInteger('mismatch_count')->nullable();
            $table->unsignedInteger('candidate_count')->nullable();
            $table->unsignedInteger('held_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('financial_discovery_runs', function (Blueprint $table) {
            $table->dropColumn(['response_count', 'duplicate_count', 'mismatch_count', 'candidate_count', 'held_count']);
        });
    }
};
