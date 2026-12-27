<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->enum('kind', ['physical', 'digital'])->default('physical');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Seed defaults
        $now = now();
        DB::table('product_types')->insert([
            ['name' => 'Physical', 'slug' => 'physical', 'kind' => 'physical', 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Digital', 'slug' => 'digital', 'kind' => 'digital', 'is_active' => true, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_type_id')->nullable()->after('product_type')->constrained('product_types')->nullOnDelete();
        });

        // Backfill product_type_id based on existing product_type value
        $physicalId = DB::table('product_types')->where('slug', 'physical')->value('id');
        $digitalId = DB::table('product_types')->where('slug', 'digital')->value('id');
        DB::table('products')->where('product_type', 'digital')->update(['product_type_id' => $digitalId]);
        DB::table('products')->where(function ($q) {
            $q->where('product_type', 'physical')->orWhereNull('product_type')->orWhere('product_type', '');
        })->update(['product_type_id' => $physicalId]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_type_id');
        });
        Schema::dropIfExists('product_types');
    }
};
