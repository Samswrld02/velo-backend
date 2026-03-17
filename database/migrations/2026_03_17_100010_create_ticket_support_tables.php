<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_assignees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('user_id')->constrained()->onDelete('cascade');
            $table->timestamp('assigned_at')->default(DB::raw('CURRENT_TIMESTAMP'));

            $table->unique(['ticket_id', 'user_id']);
        });

        Schema::create('ticket_tags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->string('color')->default('#6b7280');
            $table->timestamp('created_at')->nullable();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('ticket_notepad_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->string('entry_type');
            $table->text('content')->nullable();
            $table->string('file_url')->nullable();
            $table->string('file_name')->nullable();
            $table->string('language')->nullable();
            $table->unsignedInteger('order_index')->default(0);
            $table->uuid('created_by');
            $table->timestamps();
        });

        Schema::create('ticket_trello_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade')->unique();
            $table->string('board_id');
            $table->string('board_name');
            $table->string('board_url')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_trello_connections');
        Schema::dropIfExists('ticket_notepad_entries');
        Schema::dropIfExists('ticket_tags');
        Schema::dropIfExists('ticket_assignees');
    }
};
