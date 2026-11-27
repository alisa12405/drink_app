<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('dining_table_id')
                ->nullable()
                ->after('user_id')
                ->constrained('dining_tables')
                ->nullOnDelete();
            $table->string('table_label', 100)->nullable()->after('dining_table_id');
            $table->string('tracking_token', 64)->nullable()->unique()->after('table_label');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dining_table_id');
            $table->dropColumn(['table_label', 'tracking_token']);
        });
    }
};
