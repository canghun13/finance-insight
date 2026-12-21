<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disclosure_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->char('rcept_no', 14);
            $table->timestamps();
            $table->unique(['user_id', 'company_id', 'rcept_no'], 'disclosure_reads_unique');
            $table->index(['user_id', 'rcept_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disclosure_reads');
    }
};
