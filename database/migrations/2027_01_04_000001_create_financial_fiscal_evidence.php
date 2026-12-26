<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financial_disclosure_events', function (Blueprint $table) {
            $table->index(['status', 'reason', 'id'], 'fin_disclosure_review_idx');
        });
        Schema::create('financial_fiscal_observations', function (Blueprint $table) {
            $table->id();
            $table->char('corp_code', 8);
            $table->unsignedTinyInteger('closing_month');
            $table->string('source', 24);
            $table->timestamp('observed_at');
            $table->index(['corp_code', 'observed_at']);
        });
        Schema::create('financial_fiscal_reviews', function (Blueprint $table) {
            $table->foreignId('event_id')->primary()->constrained('financial_disclosure_events')->cascadeOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('status', 16)->default('pending');
            $table->timestamp('available_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('observation_id')->nullable()->constrained('financial_fiscal_observations')->restrictOnDelete();
            $table->string('period_source', 24)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->char('evidence_receipt', 14)->nullable();
            $table->timestamps();
        });
        Schema::create('financial_discovery_provider_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('available_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_discovery_provider_state');
        Schema::dropIfExists('financial_fiscal_reviews');
        Schema::dropIfExists('financial_fiscal_observations');
        Schema::table('financial_disclosure_events', function (Blueprint $table) {
            $table->dropIndex('fin_disclosure_review_idx');
        });
    }
};
