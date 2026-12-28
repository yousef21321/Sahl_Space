<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cart_items and order_items tables were created from the SQL dump that
 * predates product variants, so they have no variant_id column. The application
 * writes it (CartItem/OrderItem $fillable, CartController::addItem,
 * OrderController::store), which makes every add-to-cart fail with
 * "Unknown column 'variant_id'" and every checkout fail the same way.
 *
 * This adds the column where it is missing. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cart_items') && ! Schema::hasColumn('cart_items', 'variant_id')) {
            Schema::table('cart_items', function (Blueprint $table) {
                $table->unsignedBigInteger('variant_id')->nullable()->after('product_id');
                $table->index('variant_id');
            });
        }

        if (Schema::hasTable('order_items') && ! Schema::hasColumn('order_items', 'variant_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedBigInteger('variant_id')->nullable()->after('product_id');
                $table->index('variant_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cart_items') && Schema::hasColumn('cart_items', 'variant_id')) {
            Schema::table('cart_items', function (Blueprint $table) {
                $table->dropIndex(['variant_id']);
                $table->dropColumn('variant_id');
            });
        }

        if (Schema::hasTable('order_items') && Schema::hasColumn('order_items', 'variant_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropIndex(['variant_id']);
                $table->dropColumn('variant_id');
            });
        }
    }
};
