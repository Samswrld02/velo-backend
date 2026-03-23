<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->index(
                ['organization_id', 'status', 'created_at'],
                'idx_tickets_org_status_created'
            );
            $table->index(
                ['inbox_id', 'status', 'created_at'],
                'idx_tickets_inbox_status_created'
            );
            $table->index(
                ['organization_id', 'assignee_id', 'status'],
                'idx_tickets_org_assignee_status'
            );
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('idx_tickets_org_status_created');
            $table->dropIndex('idx_tickets_inbox_status_created');
            $table->dropIndex('idx_tickets_org_assignee_status');
        });
    }
};
