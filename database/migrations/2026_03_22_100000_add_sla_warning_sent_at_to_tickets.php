<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->timestamp('sla_warning_sent_at')->nullable()->after('sla_breached');
            $table->index('sla_warning_sent_at', 'idx_tickets_sla_warning_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('idx_tickets_sla_warning_sent_at');
            $table->dropColumn('sla_warning_sent_at');
        });
    }
};
