<?php

namespace App\Models\Concerns;

use App\Support\ActivitySubjects;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Activity Log (Settings > Activity Log): every create / update / delete of the model through
 * Eloquent is recorded with the user who did it. Created / deleted entries keep all columns;
 * updates keep only the changed columns (old -> new). Timestamps alone are never logged.
 * Module, label and parent document come from App\Support\ActivitySubjects.
 *
 * Writes through the query builder (DB::table()->update / delete) are not seen here; deletes
 * are covered by the "deleted" entry HandlesDeletion writes for every delete action.
 */
trait LogsChanges
{
    use LogsActivity;

    /** Columns never written to the log (secrets, noise). Models may add their own. */
    protected function activityExcept(): array
    {
        return ['created_at', 'updated_at', 'password', 'remember_token'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivitySubjects::module(static::class))
            ->logAll()
            ->logExcept($this->activityExcept())
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivitySubjects::tap($activity, $this);
    }
}
