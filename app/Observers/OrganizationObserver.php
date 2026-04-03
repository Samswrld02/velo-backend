<?php

namespace App\Observers;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;

class OrganizationObserver
{
    public function created(Organization $organization): void
    {
        DB::table('ticket_number_sequences')->insert([
            'organization_id' => $organization->id,
            'next_val' => 1,
        ]);
    }
}
