<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Models\OrganizationUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetCurrentOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        $orgId = $request->header('X-Organization-Id');

        if (! $orgId) {
            return response()->json(['message' => 'Organisatie-header vereist.', 'code' => ErrorCode::OrgHeaderRequired->value], 422);
        }

        $user = $request->user();

        $isMember = $user->isAdmin() || OrganizationUser::where('organization_id', $orgId)
            ->where('user_id', $user->id)
            ->exists();

        if (! $isMember) {
            return response()->json(['message' => 'Geen lid van deze organisatie.', 'code' => ErrorCode::OrgMembershipRequired->value], 403);
        }

        app()->instance('current_organization_id', $orgId);

        return $next($request);
    }
}
