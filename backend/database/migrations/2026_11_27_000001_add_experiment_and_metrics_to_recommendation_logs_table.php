<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->string('strategy', 50)->nullable()->index()->after('user_id');
            $table->string('experiment_variant', 50)->nullable()->index()->after('strategy');
            $table->unsignedInteger('latency_ms')->nullable()->after('llm_explanation');
            $table->unsignedInteger('llm_latency_ms')->nullable()->after('latency_ms');
            $table->unsignedInteger('prompt_tokens')->nullable()->after('llm_latency_ms');
            $table->unsignedInteger('completion_tokens')->nullable()->after('prompt_tokens');
            $table->decimal('estimated_cost_usd', 10, 6)->nullable()->after('completion_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->dropIndex(['strategy']);
            $table->dropIndex(['experiment_variant']);
            $table->dropColumn([
                'strategy',
                'experiment_variant',
                'latency_ms',
                'llm_latency_ms',
                'prompt_tokens',
                'completion_tokens',
                'estimated_cost_usd',
            ]);
        });
    }
};
