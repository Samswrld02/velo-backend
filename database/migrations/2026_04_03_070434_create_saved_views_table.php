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
        Schema::create('saved_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 255);
            $table->json('filter_config');
            $table->boolean('is_default')->default(false);
            $table->foreignUuid('default_inbox_id')->nullable()->constrained('inboxes')->nullOnDelete();
            $table->timestamps();

            $table->index('user_id');
            $table->index(['user_id', 'organization_id']);
            $table->index(['user_id', 'organization_id', 'is_default']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_views');
    }
};
