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
        Schema::table('inbox_automation_rules', function (Blueprint $table) {
            // Make event_type nullable for time-based rules that have no event trigger.
            // Per Laravel 12 convention, change() must repeat all prior column attributes.
            $table->string('event_type')->nullable()->change();

            $table->string('schedule_type')->nullable()->after('event_type');
            $table->unsignedSmallInteger('schedule_value')->nullable()->after('schedule_type');

            $table->index(['schedule_type', 'is_active'], 'idx_automation_rules_schedule_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inbox_automation_rules', function (Blueprint $table) {
            $table->dropIndex('idx_automation_rules_schedule_active');
            $table->dropColumn(['schedule_type', 'schedule_value']);

            // Restore event_type to NOT NULL
            $table->string('event_type')->nullable(false)->change();
        });
    }
};
