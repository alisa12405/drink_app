<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drinks', function (Blueprint $table) {
            $table->json('size_options')->nullable()->after('price');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_method', 20)->default('cash')->after('status');
            $table->string('payment_status', 30)->default('unpaid')->after('payment_method');
            $table->string('idempotency_key', 64)->nullable()->unique()->after('tracking_token');

            $table->index(['payment_method', 'payment_status', 'status'], 'orders_payment_kds_idx');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('size', 5)->default('M')->after('quantity');
            $table->decimal('size_surcharge', 10, 2)->default(0)->after('size');
            $table->json('toppings_snapshot')->nullable()->after('ice_level');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['size', 'size_surcharge', 'toppings_snapshot']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_payment_kds_idx');
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['payment_method', 'payment_status', 'idempotency_key']);
        });

        Schema::table('drinks', function (Blueprint $table) {
            $table->dropColumn('size_options');
        });
    }
};
