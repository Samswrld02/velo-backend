<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('actor_name');
            $table->string('operation_type');
            $table->string('action')->nullable();
            $table->json('ticket_ids');
            $table->json('snapshot');
            $table->boolean('is_undoable')->default(true);
            $table->timestamp('expires_at');
            $table->timestamp('reverted_at')->nullable();
            $table->foreignUuid('reverted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'expires_at', 'reverted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_operations');
    }
};
