<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->foreignUuid('default_email_template_id')
                ->nullable()
                ->after('email_address')
                ->constrained('email_templates')
                ->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropForeign(['default_email_template_id']);
            $table->dropColumn('default_email_template_id');
        });
    }
};
