<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'digital_specs')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('digital_specs')->nullable()->after('tags');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'digital_specs')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('digital_specs');
            });
        }
    }
};
