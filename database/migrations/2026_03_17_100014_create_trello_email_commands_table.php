<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trello_email_commands', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('contact_id')->constrained()->onDelete('cascade');
            $table->string('trigger_pattern');
            $table->string('action_type')->default('add_to_list');
            $table->string('trello_list_id');
            $table->string('trello_list_name');
            $table->string('card_title_template')->default('{subject}');
            $table->text('card_description_template')->default('{body}');
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('created_at')->nullable();

            $table->unique(['contact_id', 'trigger_pattern']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trello_email_commands');
    }
};
