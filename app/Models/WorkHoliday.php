<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A company-wide paid holiday period (HR / Payroll > Work Holidays): every date from date_from to
 * date_to (inclusive) is a paid day off for all employees. A period may cross months; each payroll
 * counts only the days in its own month (WorkHolidayRepository::paidHolidayDays).
 */
class WorkHoliday extends Model
{
    use LogsActivity;

    protected $primaryKey = 'work_holiday_id';

    protected $fillable = [
        'date_from',
        'date_to',
        'description',
        'created_by',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }
}
