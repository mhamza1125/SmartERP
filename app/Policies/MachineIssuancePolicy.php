<?php

namespace App\Policies;

use App\Models\User;

/** Machine Material Issuance (machine_issuances_*), separate from the PTC & Issuances permissions (user decision 2026-12-15). */
class MachineIssuancePolicy
{
    public function access(User $user): bool
    {
        return $user->hasPermission('machine_issuances_access');
    }

    public function show(User $user): bool
    {
        return $user->hasPermission('machine_issuances_show');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('machine_issuances_create');
    }

    public function edit(User $user): bool
    {
        return $user->hasPermission('machine_issuances_edit');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission('machine_issuances_delete');
    }
}
