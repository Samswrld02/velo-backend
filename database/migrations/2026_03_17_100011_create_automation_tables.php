<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_automation_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inbox_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->string('event_type');
            $table->boolean('is_active')->default(true);
            $table->json('conditions')->nullable();
            $table->timestamps();

            $table->index(['inbox_id', 'event_type', 'is_active'], 'idx_automation_rules_inbox_event');
        });

        Schema::create('inbox_automation_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('rule_id')->constrained('inbox_automation_rules')->onDelete('cascade');
            $table->string('action_type');
            $table->json('action_config');
            $table->foreignUuid('template_id')->nullable()->constrained('email_templates')->onDelete('set null');
            $table->unsignedInteger('order_index')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['rule_id', 'order_index'], 'idx_automation_actions_rule');
        });

        Schema::create('automation_execution_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('rule_id')->constrained('inbox_automation_rules')->onDelete('cascade');
            $table->foreignUuid('action_id')->nullable()->constrained('inbox_automation_actions')->onDelete('set null');
            $table->string('event_type');
            $table->string('action_type');
            $table->json('action_details')->nullable();
            $table->string('status')->default('success');
            $table->text('error_message')->nullable();
            $table->timestamp('executed_at')->default(DB::raw('CURRENT_TIMESTAMP'));

            $table->index('ticket_id', 'idx_automation_execution_log_ticket_id');
            $table->index('executed_at', 'idx_automation_execution_log_executed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_execution_log');
        Schema::dropIfExists('inbox_automation_actions');
        Schema::dropIfExists('inbox_automation_rules');
    }
};
