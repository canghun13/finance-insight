<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_suspended')->default(false);
            $table->unsignedInteger('session_version')->default(0);
        });
        Schema::create('administration_lock', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('version')->default(0);
        });
        DB::table('administration_lock')->insert(['id' => 1, 'version' => 0]);
        Schema::create('admin_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('target_id');
            $table->string('action', 32);
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('admin_activities');
        Schema::dropIfExists('administration_lock');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_admin', 'is_suspended', 'session_version']);
        });
    }
};
