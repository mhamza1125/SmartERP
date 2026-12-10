<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendanceFilterRequest;
use App\Models\Attendance;
use App\Repositories\AttendanceRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\PayrollRepository;

class AttendanceController extends Controller
{
    protected $employeeRepository;

    protected $attendanceRepository;

    protected $payrollRepository;

    public function __construct(
        EmployeeRepository $employeeRepository,
        AttendanceRepository $attendanceRepository,
        PayrollRepository $payrollRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->employeeRepository = $employeeRepository;
        $this->attendanceRepository = $attendanceRepository;
        $this->payrollRepository = $payrollRepository;
    }

    public function index(AttendanceFilterRequest $request)
    {
        $this->authorize('access', Attendance::class);
        $filters = $request->validated();
        $dto = $filters['dto'] ?? null;
        $dfrom = $filters['dfrom'] ?? null;
        $eid = (int) ($filters['employee_id'] ?? 0);

        // One employee at a time (the "All" list was removed at user request 2026-12-10: repeated
        // rows of every employee were not useful); the salary summary page still covers all.
        $result = ['rows' => null, 'warnings' => [], 'error' => null];
        if (! empty($dfrom) && ! empty($dto) && $eid > 0) {
            $result = $this->attendance($eid, $dfrom, $dto);
        }

        $employees = $this->employeeRepository->salary();
        // The selected employee's details and duty times, for the page and its print / export
        $selected = $eid > 0 ? $employees->firstWhere('employee_id', $eid) : null;

        return view('attendance', [
            'selected' => $selected,
            'duty' => $selected ? $this->payrollRepository->hoursPerDay(collect([$selected]))[$selected->employee_id] : null,
            'eid' => $eid,
            'dto' => $dto,
            'rows' => $result['rows'],
            'summary' => $result['rows'] ? $this->attendanceRepository->periodSummary($result['rows']) : null,
            'warnings' => $result['warnings'],
            'machineError' => $result['error'],
            'machineDb' => $this->attendanceRepository->machineDbStatus(),
            'dfrom' => $dfrom,
            'employee' => $employees,
        ]);
    }

    /**
     * Attendance and salary of every salaried employee for a date range. Attendance is counted as
     * the payroll sheet counts it (AttendanceRepository::rangeTotals) and the salary comes from the
     * payroll calculation itself (PayrollRepository::estimate -> calculate), or the saved payroll line.
     */
    public function asummary(AttendanceFilterRequest $request)
    {
        $this->authorize('access', Attendance::class);
        $filters = $request->validated();
        $dto = $filters['dto'] ?? null;
        $dfrom = $filters['dfrom'] ?? null;

        $result = ['rows' => [], 'warnings' => [], 'error' => null];
        if (! empty($dfrom) && ! empty($dto)) {
            $result = $this->attendance(0, $dfrom, $dto);
        }
        $range = $this->attendanceRepository->rangeTotals($result['rows'] ?? [], $dto ?? '');
        $sameMonth = $dfrom && $dto && substr($dfrom, 0, 7) === substr($dto, 0, 7);

        return view('asummary', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'summary' => $range['totals'],
            'until' => $range['until'],
            'synced' => $range['synced'],
            'sameMonth' => $sameMonth,
            'salaries' => $sameMonth ? $this->payrollRepository->estimate($dfrom, $dto, $range['totals']) : [],
            'payroll' => $sameMonth ? $this->payrollRepository->get(substr($dfrom, 0, 7)) : null,
            'warnings' => $result['warnings'],
            'machineError' => $result['error'],
        ]);
    }

    /**
     * Daily attendance rows of salaried employees (all, or one) for a date range; the
     * calculation lives in AttendanceRepository::dailyAttendance() (also used by the payroll).
     *
     * @return array{rows: array, warnings: array<int, string>, error: ?string}
     */
    private function attendance(int $employeeId, string $dfrom, string $dto): array
    {
        $employees = $this->employeeRepository->salary()
            ->when($employeeId > 0, fn ($list) => $list->where('employee_id', $employeeId))
            ->sortBy('employee_no')
            ->values();

        return $this->attendanceRepository->dailyAttendance($employees, $dfrom, $dto);
    }
}
