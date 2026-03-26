<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            // Make existing ticket-centric columns nullable for deal-rot notifications
            $table->dropForeign(['inbox_id']);
            $table->dropForeign(['ticket_id']);

            $table->foreignUuid('inbox_id')->nullable()->change();
            $table->foreignUuid('ticket_id')->nullable()->change();
            $table->string('customer_name')->nullable()->change();
            $table->string('subject')->nullable()->change();
            $table->unsignedBigInteger('ticket_number')->nullable()->change();

            $table->foreign('inbox_id')->references('id')->on('inboxes')->onDelete('cascade');
            $table->foreign('ticket_id')->references('id')->on('tickets')->onDelete('cascade');

            // New columns for deal-rot notifications
            $table->foreignUuid('crm_deal_id')->nullable()->after('ticket_id')->constrained('crm_deals')->onDelete('cascade');
            $table->foreignUuid('user_id')->nullable()->after('crm_deal_id')->constrained()->onDelete('cascade');

            $table->index('user_id', 'idx_notifications_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropForeign(['crm_deal_id']);
            $table->dropForeign(['user_id']);
            $table->dropIndex('idx_notifications_user_id');
            $table->dropColumn(['crm_deal_id', 'user_id']);

            $table->dropForeign(['inbox_id']);
            $table->dropForeign(['ticket_id']);

            $table->foreignUuid('inbox_id')->nullable(false)->change();
            $table->foreignUuid('ticket_id')->nullable(false)->change();
            $table->string('customer_name')->nullable(false)->change();
            $table->string('subject')->nullable(false)->change();
            $table->unsignedBigInteger('ticket_number')->nullable(false)->change();

            $table->foreign('inbox_id')->references('id')->on('inboxes')->onDelete('cascade');
            $table->foreign('ticket_id')->references('id')->on('tickets')->onDelete('cascade');
        });
    }
};
