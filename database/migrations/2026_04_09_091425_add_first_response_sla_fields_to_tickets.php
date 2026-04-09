<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dateTime('first_response_sla_deadline')->nullable()->after('sla_warning_sent_at');
            $table->boolean('first_response_sla_breached')->default(false)->after('first_response_sla_deadline');

            $table->index('first_response_sla_deadline', 'idx_tickets_first_response_sla_deadline');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('idx_tickets_first_response_sla_deadline');
            $table->dropColumn(['first_response_sla_deadline', 'first_response_sla_breached']);
        });
    }
};
