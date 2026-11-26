<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommendation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recommendation_log_id')
                ->constrained('recommendation_logs')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('drink_id')
                ->constrained('drinks')
                ->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->unsignedTinyInteger('rank_position');
            $table->timestamp('created_at')->nullable()->index();

            $table->unique(
                ['recommendation_log_id', 'user_id', 'drink_id', 'event_type'],
                'rec_events_idempotent_unique',
            );
            $table->index(['recommendation_log_id', 'event_type'], 'rec_events_log_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recommendation_events');
    }
};
