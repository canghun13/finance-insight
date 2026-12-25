<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('financial_automation_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->char('report', 5);
            $table->boolean('krx_listed_only')->default(false);
            $table->string('status', 20)->default('ready');
            $table->foreignId('run_id')->nullable()->unique()->constrained('financial_sync_runs')->restrictOnDelete();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 40)->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamps();
            $table->unique(['year', 'report'], 'financial_automation_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_automation_jobs');
    }
};
