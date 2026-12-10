<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendanceFilterRequest;
use App\Models\Attendance;
use App\Repositories\AttendanceRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\TransactionRepository;

class AttendanceController extends Controller
{
    protected $employeeRepository;

    protected $attendanceRepository;

    protected $transactionRepository;

    public function __construct(
        EmployeeRepository $employeeRepository,
        AttendanceRepository $attendanceRepository,
        TransactionRepository $transactionRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->employeeRepository = $employeeRepository;
        $this->attendanceRepository = $attendanceRepository;
        $this->transactionRepository = $transactionRepository;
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

        return view('attendance', [
            'eid' => $eid,
            'dto' => $dto,
            'rows' => $result['rows'],
            'summary' => $result['rows'] ? $this->attendanceRepository->periodSummary($result['rows']) : null,
            'warnings' => $result['warnings'],
            'machineError' => $result['error'],
            'machineDb' => $this->attendanceRepository->machineDbStatus(),
            'dfrom' => $dfrom,
            'employee' => $this->employeeRepository->salary(),
        ]);
    }

    public function asummary(AttendanceFilterRequest $request)
    {
        $this->authorize('access', Attendance::class);
        $filters = $request->validated();
        $dto = $filters['dto'] ?? null;
        $dfrom = $filters['dfrom'] ?? null;
        $eid = (int) ($filters['employee_id'] ?? 0);

        $result = ['rows' => [], 'warnings' => [], 'error' => null];
        if (! empty($dfrom) && ! empty($dto)) {
            $result = $this->attendance($eid, $dfrom, $dto);
        }

        return view('asummary', [
            'eid' => $eid,
            'dto' => $dto,
            'dfrom' => $dfrom,
            'summary' => $this->calculateSummary($result['rows'] ?? []),
            'warnings' => $result['warnings'],
            'machineError' => $result['error'],
            'employee' => $this->employeeRepository->salary(),
            'transaction' => $this->transactionRepository->sAdvance($dfrom, $dto),
        ]);
    }

    /**
     * Totals per employee (keyed by employee, so two employees sharing a machine number stay separate),
     * from the same calculation as the Attendance page and the payroll sheet
     * (AttendanceRepository::periodSummary): short time and overtime in hours (2 decimals).
     */
    private function calculateSummary(array $rows): array
    {
        return collect($rows)->groupBy('EID')->map(function ($employeeRows) {
            $first = $employeeRows->first();
            $s = $this->attendanceRepository->periodSummary($employeeRows->all());

            return [
                'NAME' => $first['NAME'],
                'ENO' => $first['ENO'],
                'EID' => $first['EID'],
                'SALARY' => $first['SALARY'],
                'TOTAL_SHORT' => $s['short_hours'],
                'TOTAL_OVERTIME' => $s['overtime_hours'],
                'TOTAL_ABSENTS' => $s['absent'],
                // Company holidays (Work Holidays), paid; Sundays are not counted
                'TOTAL_HOLIDAYS' => $employeeRows->where('DETAIL', 'Holiday')->count(),
                'TOTAL_HOLD' => $s['hold'],
            ];
        })->all();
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
