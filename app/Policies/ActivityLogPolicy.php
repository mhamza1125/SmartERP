<?php

namespace App\Policies;

use App\Models\User;

/**
 * Activity Log: access = the log page and the change history under records;
 * show = open one entry with all its values. The log is never edited or deleted from the app.
 */
class ActivityLogPolicy
{
    public function access(User $user): bool
    {
        return $user->hasPermission('activity_log_access');
    }

    public function show(User $user): bool
    {
        return $user->hasPermission('activity_log_show');
    }
}
