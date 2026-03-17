<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_pipelines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('crm_pipeline_stages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('pipeline_id')->constrained('crm_pipelines')->onDelete('cascade');
            $table->string('name');
            $table->string('color')->default('#6b7280');
            $table->unsignedInteger('order_index')->default(0);
            $table->boolean('is_won')->default(false);
            $table->boolean('is_lost')->default(false);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('crm_deals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('pipeline_id')->constrained('crm_pipelines')->onDelete('cascade');
            $table->foreignUuid('stage_id')->constrained('crm_pipeline_stages')->onDelete('restrict');
            $table->foreignUuid('contact_id')->nullable()->constrained()->onDelete('set null');
            $table->foreignUuid('owner_id')->nullable()->constrained('users')->onDelete('set null');
            $table->string('title');
            $table->decimal('value', 15, 2)->default(0);
            $table->string('currency', 3)->default('EUR');
            $table->date('expected_close_date')->nullable();
            $table->unsignedSmallInteger('probability')->default(50);
            $table->text('notes')->nullable();
            $table->timestamp('stage_changed_at')->default(DB::raw('CURRENT_TIMESTAMP'));
            $table->unsignedSmallInteger('rotting_days')->default(14);
            $table->timestamps();
        });

        Schema::create('crm_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('deal_id')->nullable()->constrained('crm_deals')->onDelete('cascade');
            $table->foreignUuid('contact_id')->nullable()->constrained()->onDelete('set null');
            $table->foreignUuid('assigned_to')->nullable()->constrained('users')->onDelete('set null');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->string('activity_type')->default('task');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('priority')->default('normal');
            $table->boolean('is_completed')->default(false);
            $table->timestamp('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('crm_deals');
        Schema::dropIfExists('crm_pipeline_stages');
        Schema::dropIfExists('crm_pipelines');
    }
};
