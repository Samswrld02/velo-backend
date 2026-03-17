<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->string('author_type');
            $table->uuid('author_id');
            $table->string('visibility')->default('public');
            $table->text('body');
            $table->string('via')->nullable();
            $table->string('gmail_message_id')->nullable()->unique();
            $table->foreignUuid('in_reply_to_message_id')->nullable()->constrained('ticket_messages')->onDelete('set null');
            $table->timestamp('created_at')->nullable();

            $table->index('ticket_id', 'idx_ticket_messages_ticket');
            $table->index('created_at', 'idx_ticket_messages_created');
            $table->index('gmail_message_id', 'idx_ticket_messages_gmail_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
    }
};
