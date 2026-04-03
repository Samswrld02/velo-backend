<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_deals', function (Blueprint $table): void {
            $table->index(
                ['organization_id', 'stage_id'],
                'idx_crm_deals_org_stage'
            );
        });

        Schema::table('crm_activities', function (Blueprint $table): void {
            $table->index(
                ['organization_id', 'is_completed'],
                'idx_crm_activities_org_is_completed'
            );
        });
    }

    public function down(): void
    {
        Schema::table('crm_deals', function (Blueprint $table): void {
            $table->dropIndex('idx_crm_deals_org_stage');
        });

        Schema::table('crm_activities', function (Blueprint $table): void {
            $table->dropIndex('idx_crm_activities_org_is_completed');
        });
    }
};
