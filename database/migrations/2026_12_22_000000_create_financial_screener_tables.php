<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->char('report', 5);
            $table->char('scope', 3);
            $table->string('currency', 8)->nullable();
            $table->char('receipt', 14)->nullable();
            $table->text('accounts');
            $table->boolean('complete')->default(false);
            $table->unsignedSmallInteger('calculation_version')->default(1);
            $table->timestamp('collected_at');
            foreach (['revenue', 'operating', 'profit', 'roe', 'roa', 'net_margin', 'debt_ratio', 'current_ratio', 'revenue_growth', 'operating_growth', 'profit_growth'] as $field) {
                $table->bigInteger($field)->nullable();
                $table->index(['year', 'scope', $field], 'fs_'.$field.'_idx');
            }
            $table->timestamps();
            $table->unique(['company_id', 'year', 'report', 'scope'], 'fs_company_period_unique');
        });
        Schema::create('financial_sync_runs', function (Blueprint $table) {
            $table->id(); $table->unsignedSmallInteger('year'); $table->string('status', 20);
            $table->unsignedBigInteger('last_company_id')->default(0);
            $table->unsignedInteger('processed')->default(0); $table->unsignedInteger('success')->default(0);
            $table->unsignedInteger('missing')->default(0); $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('target_limit')->nullable(); $table->char('corp_code', 8)->nullable();
            $table->string('error_code', 40)->nullable(); $table->timestamps();
        });
        Schema::create('financial_sync_failures', function (Blueprint $table) {
            $table->id(); $table->foreignId('run_id')->constrained('financial_sync_runs')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->char('scope', 3); $table->string('reason', 40); $table->timestamps();
            $table->unique(['run_id', 'company_id', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_sync_failures');
        Schema::dropIfExists('financial_sync_runs');
        Schema::dropIfExists('financial_snapshots');
    }
};
