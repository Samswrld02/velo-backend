<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            $table->foreignUuid('sla_policy_id')
                ->nullable()
                ->after('discord_log_webhook_url')
                ->constrained('sla_policies')
                ->onDelete('set null');

            $table->index('sla_policy_id', 'idx_inboxes_sla_policy_id');
        });
    }

    public function down(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            $table->dropForeign(['sla_policy_id']);
            $table->dropIndex('idx_inboxes_sla_policy_id');
            $table->dropColumn('sla_policy_id');
        });
    }
};
