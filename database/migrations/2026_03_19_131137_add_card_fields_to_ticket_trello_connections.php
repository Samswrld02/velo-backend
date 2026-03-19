<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_trello_connections', function (Blueprint $table) {
            $table->string('card_id')->nullable()->after('board_url');
            $table->string('card_url')->nullable()->after('card_id');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_trello_connections', function (Blueprint $table) {
            $table->dropColumn(['card_id', 'card_url']);
        });
    }
};
