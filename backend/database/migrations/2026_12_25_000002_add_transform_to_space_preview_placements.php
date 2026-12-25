<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('space_preview_placements', 'transform')) {
            Schema::table('space_preview_placements', function (Blueprint $table) {
                $table->json('transform')->nullable()->after('h');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('space_preview_placements', 'transform')) {
            Schema::table('space_preview_placements', function (Blueprint $table) {
                $table->dropColumn('transform');
            });
        }
    }
};
