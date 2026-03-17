<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_number_sequences', function (Blueprint $table) {
            $table->string('name', 50)->primary();
            $table->unsignedBigInteger('next_val')->default(1);
        });

        DB::table('ticket_number_sequences')->insert([
            'name' => 'ticket_number',
            'next_val' => 1,
        ]);

        Schema::create('tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('ticket_number')->unique();
            $table->foreignUuid('inbox_id')->nullable()->constrained()->onDelete('set null');
            $table->foreignUuid('organization_id')->nullable()->constrained()->onDelete('set null');
            $table->foreignUuid('requester_id')->constrained('contacts')->onDelete('restrict');
            $table->foreignUuid('assignee_id')->nullable()->constrained('users')->onDelete('set null');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->string('subject');
            $table->text('description')->nullable();
            $table->string('status')->default('new');
            $table->string('priority')->default('normal');
            $table->string('type')->default('incident');
            $table->string('channel')->default('portal');
            $table->string('category')->nullable();
            $table->json('tags')->default('[]');
            $table->json('custom_fields')->nullable();
            $table->string('gmail_thread_id')->nullable();
            $table->string('gmail_message_id')->nullable();
            $table->timestamp('sla_deadline')->nullable();
            $table->boolean('sla_breached')->default(false);
            $table->timestamp('due_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index('status', 'idx_tickets_status');
            $table->index('priority', 'idx_tickets_priority');
            $table->index('assignee_id', 'idx_tickets_assignee');
            $table->index('requester_id', 'idx_tickets_requester');
            $table->index('created_at', 'idx_tickets_created');
            $table->index('organization_id', 'idx_tickets_organization_id');
            $table->index('inbox_id', 'idx_tickets_inbox_id');
            $table->index('gmail_thread_id', 'idx_tickets_gmail_thread_id');
            $table->index('gmail_message_id', 'idx_tickets_gmail_message_id');
            $table->index('created_by', 'idx_tickets_created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_number_sequences');
    }
};
