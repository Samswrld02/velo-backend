<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_editor_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained()->onDelete('cascade');
            $table->string('editor_type', 10); // 'reply' or 'note'
            $table->binary('state'); // Yjs encoded document state
            $table->timestamp('updated_at')->nullable();

            $table->unique(['ticket_id', 'editor_type']);
        });

        // binary() creates a BLOB (64 KB); Yjs snapshots can exceed that.
        // SQLite has no LONGBLOB type and treats all BLOBs as variable-length,
        // so we only run this on MySQL/MariaDB.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ticket_editor_snapshots MODIFY state LONGBLOB NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_editor_snapshots');
    }
};
