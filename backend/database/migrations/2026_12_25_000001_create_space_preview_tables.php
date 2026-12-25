<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'space_preview_enabled')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('space_preview_enabled')->default(true)->after('digital_specs');
                $table->json('space_preview_meta')->nullable()->after('space_preview_enabled');
            });
        }

        if (! Schema::hasTable('space_preview_projects')) {
            Schema::create('space_preview_projects', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 40)->unique();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('place_type', 40)->default('apartment');
                $table->string('preset_version', 20)->default('v1');
                $table->string('custom_place_description', 500)->nullable();
                $table->string('status', 40)->default('draft');
                $table->string('customer_name', 150)->nullable();
                $table->string('customer_phone', 40)->nullable();
                $table->text('customer_notes')->nullable();
                $table->string('installation_option', 30)->default('self_install');
                $table->decimal('installation_price', 10, 2)->default(0);
                $table->string('installation_status', 30)->default('not_selected');
                $table->string('governorate', 80)->nullable();
                $table->decimal('shipping_price', 10, 2)->nullable();
                $table->decimal('subtotal_egp', 12, 2)->default(0);
                $table->decimal('total_egp', 12, 2)->default(0);
                $table->timestamp('deposit_paid_at')->nullable();
                $table->foreignId('deposit_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('deposit_source', 120)->nullable();
                $table->timestamp('download_unlocked_at')->nullable();
                $table->unsignedInteger('download_count')->default(0);
                $table->timestamp('last_downloaded_at')->nullable();
                $table->unsignedBigInteger('ticket_id')->nullable();
                $table->boolean('processing_consent')->default(true);
                $table->boolean('marketing_consent')->default(false);
                $table->unsignedTinyInteger('regen_used')->default(0);
                $table->unsignedTinyInteger('regen_limit')->default(2);
                $table->json('status_history')->nullable();
                $table->timestamp('originals_expire_at')->nullable();
                $table->timestamp('previews_expire_at')->nullable();
                $table->timestamp('data_expire_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('space_preview_spaces')) {
            Schema::create('space_preview_spaces', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('space_preview_projects')->cascadeOnDelete();
                $table->string('room_type', 60)->default('main');
                $table->string('input_mode', 20)->default('photo');
                $table->string('status', 40)->default('draft');
                $table->json('answers')->nullable();
                $table->json('original_images')->nullable();
                $table->string('primary_image_path', 500)->nullable();
                $table->string('primary_work_path', 500)->nullable();
                $table->string('idempotency_key', 80)->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('space_preview_concepts')) {
            Schema::create('space_preview_concepts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('space_id')->constrained('space_preview_spaces')->cascadeOnDelete();
                $table->unsignedInteger('version_number')->default(1);
                $table->string('generated_image_path', 500)->nullable();
                $table->string('preview_image_path', 500)->nullable();
                $table->text('prompt_used')->nullable();
                $table->string('model_name', 120)->default('@cf/black-forest-labs/flux-2-klein-4b');
                $table->string('preset_version', 20)->default('v1');
                $table->string('seed', 64)->nullable();
                $table->unsignedInteger('neurons_estimated')->default(0);
                $table->unsignedInteger('generation_ms')->default(0);
                $table->string('status', 40)->default('queued');
                $table->text('admin_notes')->nullable();
                $table->text('error_message')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('space_preview_placements')) {
            Schema::create('space_preview_placements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('concept_id')->constrained('space_preview_concepts')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->string('hotspot_id', 20)->default('h1');
                $table->decimal('x', 6, 4)->default(0.3200);
                $table->decimal('y', 6, 4)->default(0.2000);
                $table->decimal('w', 6, 4)->default(0.3600);
                $table->decimal('h', 6, 4)->default(0.3600);
                $table->string('position_hint', 120)->nullable();
                $table->string('source', 20)->default('plan');
                $table->boolean('verified')->default(false);
                $table->string('status', 20)->default('active');
                $table->boolean('selected')->default(true);
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_price_egp', 12, 2)->default(0);
                $table->unsignedBigInteger('previous_product_id')->nullable();
                $table->json('previous_position')->nullable();
                $table->timestamp('changed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('space_preview_bom_versions')) {
            Schema::create('space_preview_bom_versions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('space_preview_projects')->cascadeOnDelete();
                $table->unsignedInteger('version_number')->default(1);
                $table->json('items_snapshot');
                $table->decimal('subtotal_egp', 12, 2)->default(0);
                $table->string('installation_option', 30)->default('self_install');
                $table->decimal('installation_price', 10, 2)->default(0);
                $table->decimal('shipping_price', 10, 2)->nullable();
                $table->decimal('total_egp', 12, 2)->default(0);
                $table->string('reason', 120)->nullable();
                $table->boolean('locked_by_deposit')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('space_preview_daily_quotas')) {
            Schema::create('space_preview_daily_quotas', function (Blueprint $table) {
                $table->id();
                $table->date('quota_date')->unique();
                $table->unsignedInteger('neurons_used')->default(0);
                $table->unsignedInteger('neurons_limit')->default(9000);
                $table->unsignedInteger('requests_count')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('space_preview_settings')) {
            Schema::create('space_preview_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key', 80)->unique();
                $table->json('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('space_preview_settings');
        Schema::dropIfExists('space_preview_daily_quotas');
        Schema::dropIfExists('space_preview_bom_versions');
        Schema::dropIfExists('space_preview_placements');
        Schema::dropIfExists('space_preview_concepts');
        Schema::dropIfExists('space_preview_spaces');
        Schema::dropIfExists('space_preview_projects');
        if (Schema::hasColumn('products', 'space_preview_enabled')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn(['space_preview_enabled', 'space_preview_meta']);
            });
        }
    }
};
