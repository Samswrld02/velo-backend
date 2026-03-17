<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inbox_id')->constrained()->onDelete('cascade');
            $table->foreignUuid('user_id')->constrained()->onDelete('cascade');
            $table->timestamp('created_at')->nullable();

            $table->unique(['inbox_id', 'user_id']);
            $table->index('inbox_id', 'idx_inbox_users_inbox_id');
            $table->index('user_id', 'idx_inbox_users_user_id');
        });

        Schema::create('email_block_patterns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->onDelete('cascade');
            $table->string('pattern');
            $table->string('match_type')->default('contains');
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_block_patterns');
        Schema::dropIfExists('inbox_users');
    }
};
