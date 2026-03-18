<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sla_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->unsignedSmallInteger('response_time_hours')->nullable();
            $table->unsignedSmallInteger('resolution_time_hours')->nullable();
            $table->json('priority_overrides')->default('{}');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('organization_id', 'idx_sla_policies_organization_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sla_policies');
    }
};
