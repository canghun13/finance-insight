<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('financial_discovery_runs', function (Blueprint $table) {
            $table->id();
            $table->date('window_start');
            $table->date('window_end');
            $table->unsignedInteger('next_page')->default(1);
            $table->char('detail_type', 4);
            $table->string('status', 20)->default('ready');
            $table->string('error_code', 40)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('financial_discovery_cursors', function (Blueprint $table) {
            $table->char('detail_type', 4)->primary();
            $table->date('completed_through')->nullable();
            $table->foreignId('active_run_id')->nullable()->unique()->constrained('financial_discovery_runs')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('financial_disclosure_events', function (Blueprint $table) {
            $table->id();
            $table->char('receipt', 14)->unique();
            $table->foreignId('discovery_run_id')->constrained('financial_discovery_runs')->restrictOnDelete();
            $table->char('corp_code', 8)->nullable();
            $table->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $table->char('detail_type', 4);
            $table->string('report_name');
            $table->string('remarks', 100)->nullable();
            $table->date('received_on');
            $table->unsignedSmallInteger('year')->nullable();
            $table->char('report', 5)->nullable();
            $table->string('status', 20)->default('held');
            $table->string('reason', 40)->nullable();
            $table->timestamps();
        });
        Schema::create('financial_auto_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->char('report', 5);
            $table->foreignId('event_id')->constrained('financial_disclosure_events')->restrictOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('financial_sync_runs')->restrictOnDelete();
            $table->index('run_id');
            $table->string('status', 20)->default('held');
            $table->string('reason', 40)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year', 'report'], 'financial_auto_target_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_auto_targets');
        Schema::dropIfExists('financial_disclosure_events');
        Schema::dropIfExists('financial_discovery_cursors');
        Schema::dropIfExists('financial_discovery_runs');
    }
};
