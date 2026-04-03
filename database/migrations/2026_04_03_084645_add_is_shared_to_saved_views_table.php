<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('saved_views', function (Blueprint $table) {
            $table->boolean('is_shared')->default(false)->after('is_default');
            $table->index(['organization_id', 'is_shared']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saved_views', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'is_shared']);
            $table->dropColumn('is_shared');
        });
    }
};
