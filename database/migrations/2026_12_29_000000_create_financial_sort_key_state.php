<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('financial_sort_key_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedTinyInteger('format_version');
            $table->string('status', 20);
            $table->timestamps();
        });
        DB::table('financial_sort_key_state')->insert([
            'id' => 1, 'format_version' => 1, 'status' => 'ready',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Do not silently discard the state that guards a key format transition.
        throw new RuntimeException('Financial sort key state cannot be dropped automatically.');
    }
};
