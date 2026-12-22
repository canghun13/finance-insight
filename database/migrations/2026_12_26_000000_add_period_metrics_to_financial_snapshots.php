<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financial_snapshots', fn (Blueprint $table) => $table->text('period_metrics')->nullable());
    }
    public function down(): void
    {
        Schema::table('financial_snapshots', fn (Blueprint $table) => $table->dropColumn('period_metrics'));
    }
};
