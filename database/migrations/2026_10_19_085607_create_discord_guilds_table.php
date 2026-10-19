<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('discord_guilds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            // Discord IDs (snowflakes) are stored as strings: they are too big for a JS number
            $table->string('guild_id')->unique();
            $table->string('name');
            $table->string('channel_id');
            $table->string('channel_name');
            // Only "who set it up": the guild stays when that person unlinks their Discord account
            $table->foreignUuid('linked_by_provider_id')->nullable()
                ->constrained('user_providers')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('discord_guilds');
    }
};
