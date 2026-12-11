<?php

namespace App\Models;

use Spatie\Activitylog\Models\Activity;

/**
 * One Activity Log entry (table activity_log, written by Spatie: model events through
 * Concerns\LogsChanges, deletions through HandlesDeletion, logins / logouts). Read only:
 * the log page never changes it. Policy target of ActivityLogPolicy.
 */
class ActivityLog extends Activity
{
    protected $fillable = [];
}
