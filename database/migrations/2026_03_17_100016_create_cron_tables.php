<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cron_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('function_name');
            $table->unsignedSmallInteger('interval_minutes')->default(5);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cron_execution_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_id')->constrained('cron_jobs')->onDelete('cascade');
            $table->timestamp('started_at')->default(DB::raw('CURRENT_TIMESTAMP'));
            $table->timestamp('completed_at')->nullable();
            $table->string('status')->default('running');
            $table->unsignedInteger('records_processed')->nullable()->default(0);
            $table->text('error_message')->nullable();
            $table->unsignedInteger('execution_time_ms')->nullable();

            $table->index('job_id', 'idx_cron_execution_log_job_id');
            $table->index('started_at', 'idx_cron_execution_log_started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cron_execution_log');
        Schema::dropIfExists('cron_jobs');
    }
};
