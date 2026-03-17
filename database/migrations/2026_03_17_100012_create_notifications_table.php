<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inbox_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->string('type');
            $table->string('customer_name');
            $table->string('subject');
            $table->unsignedBigInteger('ticket_number');
            $table->boolean('is_read')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->index('inbox_id', 'idx_notifications_inbox_id');
            $table->index('is_read', 'idx_notifications_is_read');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
