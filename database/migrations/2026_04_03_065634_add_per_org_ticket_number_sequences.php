<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropUnique(['ticket_number']);
        });

        Schema::dropIfExists('ticket_number_sequences');

        Schema::create('ticket_number_sequences', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->primary()->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('next_val')->default(1);
        });

        $orgs = DB::table('organizations')->pluck('id');

        foreach ($orgs as $orgId) {
            $tickets = DB::table('tickets')
                ->where('organization_id', $orgId)
                ->orderBy('created_at')
                ->pluck('id');

            foreach ($tickets as $index => $ticketId) {
                DB::table('tickets')
                    ->where('id', $ticketId)
                    ->update(['ticket_number' => $index + 1]);
            }

            DB::table('ticket_number_sequences')->insert([
                'organization_id' => $orgId,
                'next_val' => count($tickets) + 1,
            ]);
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->unique(['organization_id', 'ticket_number'], 'tickets_org_ticket_number_unique');
        });
    }

    public function down(): void
    {
        // Intentionally empty. Renumbered ticket values cannot be automatically restored.
        // To revert, restore a database backup taken before this migration.
    }
};
