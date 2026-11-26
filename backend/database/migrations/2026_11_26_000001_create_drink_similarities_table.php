<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drink_similarities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drink_id')->constrained('drinks')->cascadeOnDelete();
            $table->foreignId('similar_drink_id')->constrained('drinks')->cascadeOnDelete();
            $table->decimal('score', 6, 4);
            $table->unsignedInteger('co_order_count')->default(0);
            $table->timestamp('computed_at')->nullable();

            $table->unique(['drink_id', 'similar_drink_id']);
            $table->index(['drink_id', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drink_similarities');
    }
};
