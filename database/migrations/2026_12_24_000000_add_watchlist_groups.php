<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchlist_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('name_key', 60);
            $table->timestamps();
            $table->unique(['user_id', 'name_key']);
        });
        Schema::table('watchlists', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('watchlist_groups')->nullOnDelete();
            $table->index(['user_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::table('watchlists', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'group_id']);
            $table->dropConstrainedForeignId('group_id');
        });
        Schema::dropIfExists('watchlist_groups');
    }
};
