<?php

namespace Database\Seeders;

use App\Models\CronJob;
use Illuminate\Database\Seeder;

class CronJobSeeder extends Seeder
{
    public function run(): void
    {
        CronJob::firstOrCreate(
            ['function_name' => 'gmail_sync'],
            [
                'name' => 'Gmail Sync',
                'interval_minutes' => 5,
                'is_active' => true,
            ]
        );

        CronJob::firstOrCreate(
            ['function_name' => 'check_sla_deadlines'],
            [
                'name' => 'Check SLA Deadlines',
                'interval_minutes' => 15,
                'is_active' => true,
            ]
        );
    }
}
