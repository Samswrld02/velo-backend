<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inboxes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->string('email_address')->unique();
            $table->string('connection_type')->default('dns');
            $table->json('gmail_credentials')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('discord_webhook_url')->nullable();
            $table->text('discord_log_webhook_url')->nullable();
            $table->string('reply_from_email')->nullable();
            $table->timestamps();

            $table->index('organization_id', 'idx_inboxes_organization_id');
            $table->index('email_address', 'idx_inboxes_email_address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inboxes');
    }
};
