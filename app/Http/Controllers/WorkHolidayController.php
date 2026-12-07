<?php

namespace App\Http\Controllers;

use App\Http\Requests\WorkHolidayRequest;
use App\Models\Attendance;
use App\Repositories\WorkHolidayRepository;

/**
 * HR / Payroll > Work Holidays: company-wide paid holidays. Attendance shows their dates as
 * holidays (never absent) and the payroll pays them (WorkHolidayRepository). Permissions: the
 * Attendance module's (attendance_access / _create / _edit / _delete).
 */
class WorkHolidayController extends Controller
{
    public function __construct(protected WorkHolidayRepository $workHolidayRepository)
    {
        $this->middleware(['auth', 'all']);
    }

    public function index()
    {
        $this->authorize('access', Attendance::class);

        return view('workHoliday', [
            'holidays' => $this->workHolidayRepository->all(),
        ]);
    }

    public function store(WorkHolidayRequest $request)
    {
        $this->authorize('create', Attendance::class);
        $holiday = $this->workHolidayRepository->store($request->validated());

        return $this->saved($holiday, 'Holiday added');
    }

    public function update(WorkHolidayRequest $request, $id)
    {
        $this->authorize('edit', Attendance::class);
        $before = $this->workHolidayRepository->get($id);
        $oldMonths = $this->workHolidayRepository->savedPayrollMonths($before->date_from, $before->date_to);
        $holiday = $this->workHolidayRepository->update($id, $request->validated());

        return $this->saved($holiday, 'Holiday updated', $oldMonths);
    }

    /** What deleting this holiday would affect (JSON for the delete button's confirmation). */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Attendance::class);

        return $this->deletionCheckResponse($this->workHolidayRepository->deletionImpact($id));
    }

    public function destroy($id)
    {
        $this->authorize('delete', Attendance::class);

        return $this->runDeletion(
            $this->workHolidayRepository->deletionImpact($id),
            fn () => $this->workHolidayRepository->delete($id),
            route('holiday.index')
        );
    }

    /** Back to the list; a reminder when a month of the holiday already has a saved payroll. */
    private function saved($holiday, string $message, array $alsoMonths = [])
    {
        $redirect = redirect()->route('holiday.index')->with('success', $message);
        $saved = array_values(array_unique(array_merge($alsoMonths,
            $this->workHolidayRepository->savedPayrollMonths($holiday->date_from, $holiday->date_to))));
        sort($saved);

        return $saved
            ? $redirect->with('warning', 'The payroll of '.$this->workHolidayRepository->monthList($saved)
                .' is already saved and keeps its old figures. Open it under Monthly Payroll and press Update Payroll to pay these holidays.')
            : $redirect;
    }
}
