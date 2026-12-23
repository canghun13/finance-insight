<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('is_krx_listed')->default(false)->index();
            $table->string('krx_market', 10)->nullable();
        });
        Schema::table('financial_sync_runs', function (Blueprint $table) {
            $table->boolean('krx_listed_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('financial_sync_runs', fn (Blueprint $table) => $table->dropColumn('krx_listed_only'));
        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['is_krx_listed']);
            $table->dropColumn(['is_krx_listed', 'krx_market']);
        });
    }
};
