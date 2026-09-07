<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sla_policies', function (Blueprint $table) {
            $table->string('business_hours_start', 5)->nullable()->after('is_active');
            $table->string('business_hours_end', 5)->nullable()->after('business_hours_start');
            $table->json('working_days')->nullable()->after('business_hours_end');
        });
    }

    public function down(): void
    {
        Schema::table('sla_policies', function (Blueprint $table) {
            $table->dropColumn(['business_hours_start', 'business_hours_end', 'working_days']);
        });
    }
};
