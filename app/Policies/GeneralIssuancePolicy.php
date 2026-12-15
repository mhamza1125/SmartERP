<?php

namespace App\Policies;

use App\Models\User;

/** General Issuance (and its returns) (general_issuances_*), separate from the PTC & Issuances permissions (user decision 2026-12-15). */
class GeneralIssuancePolicy
{
    public function access(User $user): bool
    {
        return $user->hasPermission('general_issuances_access');
    }

    public function show(User $user): bool
    {
        return $user->hasPermission('general_issuances_show');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('general_issuances_create');
    }

    public function edit(User $user): bool
    {
        return $user->hasPermission('general_issuances_edit');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission('general_issuances_delete');
    }
}
