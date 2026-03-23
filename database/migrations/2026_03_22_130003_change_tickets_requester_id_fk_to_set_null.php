<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignUuid('requester_id')->nullable()->change();
            $table->dropForeign(['requester_id']);
            $table->foreign('requester_id')->references('id')->on('contacts')->onDelete('set null');
        });
    }

    public function down(): void
    {
        // Warning: nullable(false) will fail if any tickets have requester_id = NULL.
        // Before rolling back, ensure no NULL requester_id rows exist or handle them manually.
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['requester_id']);
            $table->foreignUuid('requester_id')->nullable(false)->change();
            $table->foreign('requester_id')->references('id')->on('contacts')->onDelete('restrict');
        });
    }
};
