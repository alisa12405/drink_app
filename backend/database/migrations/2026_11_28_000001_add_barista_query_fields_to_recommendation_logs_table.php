<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->string('query_text', 300)->nullable()->after('experiment_variant');
            $table->json('extracted_constraints')->nullable()->after('query_text');
        });
    }

    public function down(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->dropColumn([
                'query_text',
                'extracted_constraints',
            ]);
        });
    }
};
