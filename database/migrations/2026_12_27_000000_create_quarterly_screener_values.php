<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('quarterly_screener_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('financial_snapshots')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('quarter');
            $table->char('scope', 3);
            $table->string('basis', 10);
            $table->string('currency', 8)->nullable();
            $table->string('status', 32);
            $table->string('source', 32)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->timestamp('collected_at')->nullable();
            foreach (['revenue', 'operating', 'profit', 'revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin', 'net_margin', 'roe', 'roa', 'debt_ratio', 'current_ratio'] as $field) {
                $table->string($field.'_value', 140)->nullable();
                $sort = $table->char($field.'_sort', 132)->nullable();
                if (DB::connection()->getDriverName() === 'sqlite') $sort->collation('BINARY');
                else $sort->charset('utf8mb4')->collation('utf8mb4_bin');
                $table->index(['year', 'quarter', 'scope', 'basis', $field.'_sort'], 'qsv_'.$field.'_idx');
            }
            $table->unique(['snapshot_id', 'basis'], 'qsv_snapshot_basis_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('quarterly_screener_values');
    }
};
