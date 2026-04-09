<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;

class OrganizationSignatureService
{
    public function __construct(
        private TemplateVariableService $templateVariableService,
    ) {}

    /**
     * Resolve the effective email signature for a user within an organization.
     *
     * Priority: per-org override → resolved org template → legacy global signature.
     */
    public function resolve(User $user, Organization $organization): ?string
    {
        $perOrgSignature = OrganizationUser::where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->value('email_signature');

        if ($perOrgSignature !== null) {
            return $perOrgSignature;
        }

        if ($organization->signature_template) {
            return $this->templateVariableService->substitute(
                $organization->signature_template,
                [
                    'name' => $user->name,
                    'function' => $user->function_title ?? '',
                    'email' => $user->email,
                    'phone' => $user->phone ?? '',
                ],
            );
        }

        return $user->email_signature;
    }
}
