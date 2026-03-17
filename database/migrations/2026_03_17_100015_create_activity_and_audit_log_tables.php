<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->onDelete('cascade');
            $table->foreignUuid('inbox_id')->nullable()->constrained()->onDelete('cascade');
            $table->foreignUuid('ticket_id')->nullable()->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('ticket_number');
            $table->string('ticket_subject');
            $table->string('event_type');
            $table->string('actor_name');
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'created_at'], 'idx_activity_log_org_created');
            $table->index('inbox_id', 'idx_activity_log_inbox');
        });

        Schema::create('security_audit_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained()->onDelete('set null');
            $table->string('action');
            $table->string('resource_type');
            $table->uuid('resource_id')->nullable();
            $table->json('details')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('user_id', 'idx_audit_log_user_id');
            $table->index('created_at', 'idx_audit_log_created_at');
            $table->index('action', 'idx_audit_log_action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_audit_log');
        Schema::dropIfExists('activity_log');
    }
};
