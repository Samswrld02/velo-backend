<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('company_name')->nullable();
            $table->string('external_ref')->nullable();
            $table->string('locale')->default('nl-NL');
            $table->foreignUuid('organization_id')->nullable()->constrained()->onDelete('set null');
            $table->string('function_title')->nullable();
            $table->boolean('is_flagged')->default(false);
            $table->string('priority')->default('normal');
            $table->string('trello_board_id')->nullable();
            $table->string('trello_board_name')->nullable();
            $table->string('trello_board_url')->nullable();
            $table->timestamps();

            $table->unique(['email', 'organization_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
