<?php

namespace App\Repositories;

use App\Models\Payroll;
use App\Models\WorkHoliday;
use App\Support\DeletionImpact;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Company-wide paid holidays (HR / Payroll > Work Holidays, table work_holidays).
 *
 * One entry is a date range; it may cross months (27 Dec - 5 Jan is one entry). Everything that
 * uses holidays works per calendar date, so each month only ever sees its own days:
 *   - attendance (AttendanceRepository::dailyAttendance): a holiday date is "Holiday", never Absent
 *   - payroll (PayrollRepository): paid holidays of the month = holiday dates in that month that
 *     are not Sundays (Sundays are already outside the working days); they are paid like worked days
 */
class WorkHolidayRepository implements GlobalInterface
{
    /** Longest period one entry may cover (a typo such as 2026 -> 2062 is refused). */
    public const MAX_DAYS = 120;

    /**
     * Every holiday, newest first, with its day counts: days (calendar days), paid_days (not
     * Sundays), months ['Y-m' => paid days in that month] and saved_months (months among them whose
     * payroll is already saved: saved payrolls keep their figures until they are saved again).
     */
    public function all()
    {
        $holidays = WorkHoliday::orderByDesc('date_from')->get();
        $saved = Payroll::pluck('month')->flip();

        return $holidays->each(function (WorkHoliday $holiday) use ($saved) {
            $months = [];
            $days = 0;
            foreach ($this->dates($holiday->date_from, $holiday->date_to) as $date) {
                $days++;
                $month = substr($date, 0, 7);
                $months[$month] ??= 0;
                if (! Carbon::parse($date)->isSunday()) {
                    $months[$month]++;
                }
            }
            $holiday->days = $days;
            $holiday->paid_days = array_sum($months);
            $holiday->months = $months;
            $holiday->saved_months = array_values(array_filter(array_keys($months), fn ($m) => $saved->has($m)));
        });
    }

    public function get($id)
    {
        return WorkHoliday::findOrFail($id);
    }

    /** $data: date_from, date_to, description (validated by WorkHolidayRequest). */
    public function store(array $data)
    {
        return WorkHoliday::create([
            'date_from' => $data['date_from'],
            'date_to' => $data['date_to'],
            'description' => $data['description'],
            'created_by' => auth()->id(),
        ]);
    }

    public function update($id, array $data)
    {
        $holiday = WorkHoliday::findOrFail($id);
        $holiday->update([
            'date_from' => $data['date_from'],
            'date_to' => $data['date_to'],
            'description' => $data['description'],
        ]);

        return $holiday;
    }

    /**
     * Nothing references a holiday row: attendance and unsaved payroll sheets simply stop treating
     * its dates as holidays. Saved payrolls keep the holidays they were saved with.
     */
    public function deletionImpact($id): DeletionImpact
    {
        $holiday = WorkHoliday::findOrFail($id);
        $impact = DeletionImpact::for('Holiday '.$holiday->description);
        $saved = $this->savedPayrollMonths($holiday->date_from, $holiday->date_to);
        if ($saved) {
            $impact->note('Saved payroll of '.$this->monthList($saved).' keeps its paid holidays until it is saved again.');
        }

        return $impact->note('Its dates are no longer holidays: on attendance they count as working days (absent without a punch).');
    }

    public function delete($id)
    {
        return WorkHoliday::findOrFail($id)->delete();
    }

    /**
     * Holiday dates between two dates (inclusive), Sundays included: ['Y-m-d' => holiday name].
     */
    public function holidaysBetween(string $from, string $to): array
    {
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();
        $result = [];

        $holidays = WorkHoliday::where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->orderBy('date_from')->get(['date_from', 'date_to', 'description']);
        foreach ($holidays as $holiday) {
            foreach ($this->dates(max($from, $holiday->date_from), min($to, $holiday->date_to)) as $date) {
                $result[$date] ??= (string) $holiday->description;
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * Paid holidays of a payroll month (Y-m): holiday dates in that month that are not Sundays.
     * A period crossing months counts only its days inside this month.
     *
     * @return array<string, string> ['Y-m-d' => holiday name]
     */
    public function monthHolidays(string $month): array
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();

        return array_filter(
            $this->holidaysBetween($start->toDateString(), $start->copy()->endOfMonth()->toDateString()),
            fn ($name, $date) => ! Carbon::parse($date)->isSunday(),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /** Number of paid holidays in a payroll month (see monthHolidays()). */
    public function paidHolidayDays(string $month): int
    {
        return count($this->monthHolidays($month));
    }

    /** Another holiday that shares a date with this range (null = none). */
    public function overlapping(string $from, string $to, ?int $exceptId = null): ?WorkHoliday
    {
        return WorkHoliday::where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->when($exceptId, fn ($query) => $query->where('work_holiday_id', '!=', $exceptId))
            ->orderBy('date_from')
            ->first();
    }

    /** Months (Y-m) touched by a date range whose payroll is already saved. */
    public function savedPayrollMonths(string $from, string $to): array
    {
        $months = [];
        for ($m = Carbon::parse($from)->startOfMonth(); $m->lte(Carbon::parse($to)); $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        return Payroll::whereIn('month', $months)->orderBy('month')->pluck('month')->all();
    }

    /** "December 2026 and January 2027" */
    public function monthList(array $months): string
    {
        $labels = array_map(fn ($m) => Carbon::createFromFormat('Y-m', $m)->format('F Y'), $months);

        return count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).' and '.end($labels) : ($labels[0] ?? '');
    }

    /** @return Collection<int, string> every date of the range (inclusive) */
    private function dates(string $from, string $to): Collection
    {
        $dates = collect();
        for ($day = Carbon::parse($from)->startOfDay(), $end = Carbon::parse($to)->startOfDay(); $day->lte($end); $day->addDay()) {
            $dates->push($day->toDateString());
        }

        return $dates;
    }
}
