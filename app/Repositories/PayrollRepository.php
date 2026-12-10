<?php

namespace App\Repositories;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll with a full salary breakdown per employee.
 *
 *   hourly wage            = gross / employee's total days / 8 (duty is 8 hours a day for everyone,
 *                            AttendanceRepository::DUTY_MINUTES; user decision 2026-12-10)
 *   salary for days        = gross x (actual working days + paid leaves + paid holidays) / employee's total days
 *   paid holidays          = company holidays in the month, not Sundays (HR / Payroll > Work Holidays,
 *                            WorkHolidayRepository::paidHolidayDays); always worked out from the calendar
 *                            on save, never taken from the form. They stay inside the total days, so the
 *                            daily rate does not change and the holiday is paid like a worked day
 *   overtime rate          = hourly wage x overtime multiplier (Settings > Company)
 *   short-time deduction   = short hours x hourly wage (the normal rate, never more or less;
 *                            stored in late_hours / late_deduction, late multiplier always 1)
 *
 * Each employee has their own total days (default: the header's). The salary is divided by it,
 * so changing one row's total days changes that employee's daily and hourly rate
 * (absent = own total - worked - paid leaves - paid holidays). Paid leaves are recorded and paid, never deducted.
 *   remaining fixed advance = fixed advance - fixed advance deduction
 *   total salary           = salary for days + overtime - late deduction - temporary advance - fixed advance deduction,
 *                            rounded to the nearest 10 (user request 2026-12-10; roundSalary). Only the total is
 *                            rounded: the parts keep their 2 decimals, the difference shows as "Round off"
 *
 * Saving posts to the employee ledger: the salary payment (total salary, from the payroll's
 * bank / cash) and the temporary advance and fixed advance deduction as Receive Loan entries.
 * The deductions move no money, so they carry ledger_flag 0 (left out of bank / cash balances).
 */
class PayrollRepository implements GlobalInterface
{
    private const SALARY_EMPLOYEE_TYPE = 39;

    /** employees.employee_status of an active employee (0 = inactive). */
    private const ACTIVE_STATUS = 1;

    /**
     * Payroll months, newest first: payrolls saved with a breakdown, plus older months that
     * only have salary transactions (legacy = true).
     */
    public function all()
    {
        $payrolls = Payroll::leftJoin('payroll_items', 'payroll_items.payroll_id', '=', 'payrolls.payroll_id')
            ->groupBy('payrolls.payroll_id', 'payrolls.month', 'payrolls.payment_date', 'payrolls.total_working_days')
            ->select('payrolls.payroll_id', 'payrolls.month', 'payrolls.payment_date', 'payrolls.total_working_days',
                DB::raw('COUNT(payroll_items.payroll_item_id) as employee_count'),
                DB::raw('COALESCE(SUM(payroll_items.net_salary), 0) as total_amount'))
            ->get()
            ->map(fn ($row) => (object) array_merge($row->toArray(), ['legacy' => false]));

        $legacy = Transaction::where('transaction_type', 'salary')
            ->where('transaction_to', 'employee')
            ->whereNotIn('transaction_id', $this->postedTransactionIds())
            ->select(
                DB::raw("DATE_FORMAT(transaction_date, '%Y-%m') as month"),
                DB::raw('MIN(transaction_date) as payment_date'),
                DB::raw('COUNT(DISTINCT payee_id) as employee_count'),
                DB::raw('SUM(COALESCE(credit, debit)) as total_amount')
            )
            ->groupBy(DB::raw("DATE_FORMAT(transaction_date, '%Y-%m')"))
            ->get()
            ->reject(fn ($row) => $payrolls->contains('month', $row->month))
            ->map(fn ($row) => (object) array_merge($row->toArray(), ['payroll_id' => null, 'total_working_days' => null, 'legacy' => true]));

        return $payrolls->concat($legacy)->sortByDesc('month')->values();
    }

    /** The payroll saved for a month (Y-m), or null. */
    public function get($month)
    {
        return Payroll::where('month', $month)->first();
    }

    /**
     * Save a month's payroll (new, or replacing a saved one) and post its transactions.
     *
     * $data: month, total_working_days, overtime_multiplier, late_multiplier,
     *        payment_date, bank_id, description, employees[employee_id => [total_working_days,
     *        actual_working_days, paid_leaves, overtime_hours, late_hours, temp_advance,
     *        fixed_advance, fixed_advance_deduction]]
     *
     * @throws ValidationException when deductions exceed an employee's salary
     */
    public function store(array $data)
    {
        return DB::transaction(function () use ($data) {
            $payroll = Payroll::where('month', $data['month'])->lockForUpdate()->first();
            if ($payroll) {
                $this->removePostings($payroll);
            } else {
                // Months processed before the breakdown existed only have transactions
                $this->removeLegacyPostings($data['month']);
            }

            $period = $this->period($data);
            $payroll = Payroll::updateOrCreate(['month' => $data['month']], array_merge($period, [
                'payment_date' => $data['payment_date'],
                'bank_id' => (int) $data['bank_id'],
                'description' => $data['description'] ?? null,
                'created_by' => $payroll->created_by ?? auth()->id(),
            ]));

            $this->saveLines($payroll, $data['employees'], $period, $payroll->payment_date, (int) $payroll->bank_id);

            return $payroll->payroll_id;
        });
    }

    /**
     * A new month's payroll (the Create sheet). Never replaces a saved month: that is Edit
     * (store / update), which needs the edit permission.
     *
     * @throws ValidationException when the month already has a payroll
     */
    public function create(array $data)
    {
        return DB::transaction(function () use ($data) {
            if (Payroll::where('month', $data['month'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'month' => 'Payroll for '.Carbon::createFromFormat('Y-m', $data['month'])->format('F Y')
                        .' has already been started. Pay the remaining employees from Pay Remaining.',
                ]);
            }

            return $this->store($data);
        });
    }

    /**
     * Pay Remaining: adds the given employees to a started month's payroll and posts their salary.
     * The lines already saved and their transactions are never touched; an employee already in the
     * payroll is refused. The month's period (total days, overtime rate) is the saved payroll's, the
     * payment date and account are this payment's own (stored on the posted transactions).
     *
     * $data: payment_date, bank_id, employees[employee_id => [...]] as in store()
     *
     * @throws ValidationException when an employee is already paid or deductions exceed a salary
     */
    public function pay(string $month, array $data)
    {
        return DB::transaction(function () use ($month, $data) {
            $payroll = Payroll::where('month', $month)->lockForUpdate()->first();
            if (! $payroll) {
                throw ValidationException::withMessages(['month' => 'No payroll started for this month.']);
            }

            $paid = PayrollItem::where('payroll_items.payroll_id', $payroll->payroll_id)
                ->whereIn('payroll_items.employee_id', array_keys($data['employees']))
                ->join('employees', 'employees.employee_id', '=', 'payroll_items.employee_id')
                ->pluck('employees.name', 'payroll_items.employee_id');
            if ($paid->isNotEmpty()) {
                throw ValidationException::withMessages($paid->mapWithKeys(fn ($name, $id) => [
                    "employees.{$id}.actual_working_days" => "{$name} has already been paid for this month. Ask an admin to edit the payroll to change it.",
                ])->all());
            }

            $this->saveLines($payroll, $data['employees'], $this->period($payroll->toArray()), $data['payment_date'], (int) $data['bank_id']);

            return $payroll->payroll_id;
        });
    }

    /**
     * Calculate, post and save payroll lines. Paid on $paymentDate from $bankId (0 = cash).
     *
     * @throws ValidationException when deductions exceed an employee's salary
     */
    private function saveLines(Payroll $payroll, array $lines, array $period, string $paymentDate, int $bankId): void
    {
        $monthLabel = Carbon::createFromFormat('Y-m', $payroll->month)->format('F Y');
        $employees = Employee::whereIn('employee_id', array_keys($lines))->get()->keyBy('employee_id');
        $hours = $this->hoursPerDay($employees);
        $holidayDays = app(WorkHolidayRepository::class)->paidHolidayDays($payroll->month);
        $errors = [];

        foreach ($lines as $employeeId => $input) {
            $employee = $employees->get($employeeId);
            if (! $employee) {
                continue;
            }
            // The loan is never taken from the form: always the open balance of the employee's
            // Give Loan / repayment records (this payroll's own deductions were removed above)
            $input['fixed_advance'] = $this->openFixedLoan((int) $employeeId);
            // Hours per day always come from the department, never from the form
            $input['hours_per_day'] = $hours[$employeeId]['hours'];
            // Paid holidays always come from Work Holidays (the month's own days), never from the form
            $ownDays = ($input['total_working_days'] ?? '') === '' ? (float) $period['total_working_days'] : (float) $input['total_working_days'];
            $input['paid_holidays'] = min($holidayDays, max(0, $ownDays));
            $item = $this->calculate((float) $employee->salary, $input, $period);
            // Refused on the amount before rounding (a few rupees over would otherwise round to 0)
            if ($item['net_salary'] - self::roundOff($item) < 0) {
                $errors["employees.{$employeeId}.fixed_advance_deduction"] = "{$employee->name}: deductions ("
                    .number_format($item['temp_advance'] + $item['fixed_advance_deduction'] + $item['late_deduction'], 2)
                    .') are more than the salary earned ('.number_format($item['salary_for_days'] + $item['overtime_amount'], 2).').';

                continue;
            }

            $item += $this->post($employeeId, $item, $paymentDate, $bankId, $monthLabel);
            PayrollItem::create(array_merge($item, [
                'payroll_id' => $payroll->payroll_id,
                'employee_id' => $employeeId,
                'designation' => $employee->designation,
            ]));
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Same as store(): a month has one payroll, saving it again replaces it. When the sheet's
     * month was changed ($data['month'] != $month, e.g. October's payroll saved under November),
     * the payroll moves: the old month's payroll and its postings are removed and the payroll is
     * saved for the new month, which must not have a payroll of its own.
     *
     * @throws ValidationException when the new month already has a payroll
     */
    public function update($month, array $data)
    {
        $newMonth = $data['month'] ?? $month;
        if ($newMonth === $month) {
            return $this->store($data);
        }

        return DB::transaction(function () use ($month, $newMonth, $data) {
            if (Payroll::where('month', $newMonth)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'month' => 'Payroll for '.Carbon::createFromFormat('Y-m', $newMonth)->format('F Y')
                        .' has already been processed. Edit or delete that payroll first.',
                ]);
            }
            $this->delete($month);

            return $this->store($data);
        });
    }

    /**
     * A month's payroll takes its employee lines and the salary / loan deduction transactions it
     * posted with it (the same entries a re-save replaces).
     */
    public function deletionImpact($month): \App\Support\DeletionImpact
    {
        $payroll = Payroll::where('month', $month)->firstOrFail();
        $items = DB::table('payroll_items')->where('payroll_id', $payroll->payroll_id);
        $postings = (clone $items)->get(['salary_transaction_id', 'temp_deduction_transaction_id', 'fixed_deduction_transaction_id'])
            ->flatMap(fn ($row) => [$row->salary_transaction_id, $row->temp_deduction_transaction_id, $row->fixed_deduction_transaction_id])
            ->filter()->unique();

        return \App\Support\DeletionImpact::for('Payroll '.$month)
            ->cascadeIf((clone $items)->count(), 'employee line')
            ->cascadeIf($postings->count(), 'posted transaction (salary / loan deduction)', 'posted transactions (salaries / loan deductions)')
            ->note('Salaries leave the cash / bank book and loan deductions are undone, so outstanding loans go back up.');
    }

    /** Remove a month's payroll and the transactions it posted. */
    public function delete($month)
    {
        DB::transaction(function () use ($month) {
            $payroll = Payroll::where('month', $month)->first();
            if ($payroll) {
                $this->removePostings($payroll);
                $payroll->delete();
            }
        });
    }

    /** Payroll defaults from Settings > Company. */
    public function settings(): array
    {
        $company = Company::first();

        return [
            'overtime_multiplier' => (float) ($company->overtime_multiplier ?? 2),
            'late_multiplier' => 1.0, // short time at the normal hourly wage (user decision 2026-12-10)
        ];
    }

    /**
     * One employee's salary breakdown.
     *
     * @param  array  $input  total_working_days (own, default the header's), actual_working_days, paid_leaves,
     *                        paid_holidays (the month's company holidays, see WorkHolidayRepository),
     *                        hours_per_day (the department's, see hoursPerDay()), overtime_hours, late_hours,
     *                        temp_advance, fixed_advance, fixed_advance_deduction
     * @param  array  $period  total_working_days, overtime_multiplier, late_multiplier
     */
    public function calculate(float $gross, array $input, array $period): array
    {
        // The salary is divided by the employee's own total days (default: the header's)
        $headerDays = (float) $period['total_working_days'];
        // The department's working hours (0 = the department has none: no hourly wage)
        $hoursPerDay = (float) ($input['hours_per_day'] ?? 0);
        $ownTotalDays = (float) (($input['total_working_days'] ?? '') === '' ? $headerDays : $input['total_working_days']);
        $totalDays = $ownTotalDays > 0 ? $ownTotalDays : $headerDays;
        $actualDays = (float) ($input['actual_working_days'] ?? $ownTotalDays);
        $paidLeaves = (float) ($input['paid_leaves'] ?? 0);
        $paidHolidays = (float) ($input['paid_holidays'] ?? 0);
        $hourly = $totalDays > 0 && $hoursPerDay > 0 ? $gross / $totalDays / $hoursPerDay : 0;

        $salaryForDays = $totalDays > 0 ? $gross * ($actualDays + $paidLeaves + $paidHolidays) / $totalDays : 0;
        $overtimeHours = round((float) ($input['overtime_hours'] ?? 0), 2);
        $overtimeRate = $hourly * (float) $period['overtime_multiplier'];
        $lateHours = round((float) ($input['late_hours'] ?? 0), 2);
        $lateDeduction = $lateHours * $hourly * (float) $period['late_multiplier'];
        $tempAdvance = (float) ($input['temp_advance'] ?? 0);
        $fixedAdvance = (float) ($input['fixed_advance'] ?? 0);
        $fixedDeduction = min((float) ($input['fixed_advance_deduction'] ?? 0), $fixedAdvance);

        $round = fn ($value) => round($value, 2);
        $salaryForDays = $round($salaryForDays);
        $overtimeAmount = $round($overtimeHours * $overtimeRate);
        $lateDeduction = $round($lateDeduction);

        return [
            'gross_salary' => $round($gross),
            'total_working_days' => $ownTotalDays,
            'actual_working_days' => $actualDays,
            'paid_leaves' => $paidLeaves,
            'paid_holidays' => $paidHolidays,
            'hours_per_day' => $hoursPerDay > 0 ? $round($hoursPerDay) : null,
            'salary_for_days' => $salaryForDays,
            'overtime_hours' => $overtimeHours,
            'overtime_rate' => $round($overtimeRate),
            'overtime_amount' => $overtimeAmount,
            'late_hours' => $lateHours,
            'late_minutes' => (int) round($lateHours * 60), // same late time in minutes (older reports)
            'late_deduction' => $lateDeduction,
            'temp_advance' => $round($tempAdvance),
            'fixed_advance' => $round($fixedAdvance),
            'fixed_advance_deduction' => $round($fixedDeduction),
            'remaining_fixed_advance' => $round($fixedAdvance - $fixedDeduction),
            'net_salary' => self::roundSalary($round($salaryForDays + $overtimeAmount - $lateDeduction - $tempAdvance - $fixedDeduction)),
        ];
    }

    /** Total salary rounded to the nearest 10 (1,234 -> 1,230; 1,235 -> 1,240), never "-0". */
    public static function roundSalary(float $amount): float
    {
        $rounded = round($amount / 10) * 10;

        return $rounded == 0 ? 0.0 : (float) $rounded;
    }

    /** What a line's total salary was rounded by (net - parts); 0 for lines saved before rounding. */
    public static function roundOff($item): float
    {
        $item = (object) $item;
        $parts = (float) $item->salary_for_days + (float) $item->overtime_amount - (float) $item->late_deduction
            - (float) $item->temp_advance - (float) $item->fixed_advance_deduction;

        return round((float) $item->net_salary - $parts, 2);
    }

    /**
     * The payroll sheet for a month: every active salary employee (plus inactive ones already in
     * this month's saved payroll) with their saved values, or (new payroll / employee not in it)
     * defaults from the attendance machine (AttendanceRepository::monthTotals, the employee's
     * department working hours): worked days = total days - absent days - paid holidays, overtime and
     * late hours. Paid holidays = the month's company holidays (Work Holidays), never absent.
     * When the machine cannot be read, or has no punch at all in the month (not synced), worked
     * days stay at full attendance and the hours at 0. Advances: this month's temporary advances,
     * the open fixed loan and last month's instalment. Each row also carries the machine figures
     * (attendance) so a saved sheet can be compared. Leaves and advances are never read from the
     * machine.
     *
     * @return array{payroll: ?Payroll, period: array, rows: Collection, attendance: array{totals: array, warnings: array, error: ?string}, holidays: array<string, string>}
     */
    public function sheet(string $month): array
    {
        $payroll = $this->get($month);
        $period = $payroll ? $this->period($payroll->toArray()) : null;
        $items = $payroll ? PayrollItem::where('payroll_id', $payroll->payroll_id)->get()->keyBy('employee_id') : collect();
        $ownDeductions = $items->pluck('fixed_deduction_transaction_id')->filter()->all();
        $previous = $this->previousItems($month);

        $employees = $this->employees($items->keys()->all());
        $attendance = app(AttendanceRepository::class)->monthTotals($employees, $month);
        $headerDays = (float) ($period['total_working_days'] ?? $this->defaultWorkingDays($month));
        $hours = $this->hoursPerDay($employees);
        $holidays = app(WorkHolidayRepository::class)->monthHolidays($month);
        $holidayDays = count($holidays);

        $rows = $employees->map(function ($employee) use ($month, $items, $ownDeductions, $previous, $attendance, $headerDays, $hours, $holidayDays) {
            $saved = $items->get($employee->employee_id);
            // Machine figures only when the machine has punches for the month (else not synced yet)
            $machine = $attendance['synced'] ? ($attendance['totals'][$employee->employee_id] ?? null) : null;
            $openLoan = $this->openFixedLoan($employee->employee_id, $ownDeductions);
            $lastInstalment = (float) ($previous[$employee->employee_id]->fixed_advance_deduction ?? 0);

            return (object) [
                'employee' => $employee,
                'included' => $saved !== null || ! $items->count(),
                // Already in the saved payroll (Pay Remaining shows it locked)
                'paid' => $saved !== null,
                // Own total days: saved, else the header's (filled in by the sheet)
                'total_working_days' => $saved?->total_working_days,
                // Worked days: saved, else total days - absent days on the machine - paid holidays,
                // else full attendance minus paid holidays (sheet)
                'actual_working_days' => $saved?->actual_working_days
                    ?? ($machine ? max(0, $headerDays - $machine['absent_days'] - $holidayDays) : null),
                'paid_leaves' => (float) ($saved->paid_leaves ?? 0),
                // Paid holidays of the month now (a re-save uses them); saved_paid_holidays = the saved line's
                'paid_holidays' => $holidayDays,
                'saved_paid_holidays' => $saved ? (float) $saved->paid_holidays : null,
                // Hours per day from the department now (a re-save recalculates with them);
                // saved_hours_per_day = what the saved line was calculated with
                'hours_per_day' => $hours[$employee->employee_id],
                'saved_hours_per_day' => $saved?->hours_per_day !== null ? (float) $saved->hours_per_day : null,
                'overtime_hours' => (float) ($saved->overtime_hours ?? $machine['overtime_hours'] ?? 0),
                // Short hours (stored as late_hours): hours under the 8-hour duty, from the attendance
                'late_hours' => (float) ($saved->late_hours ?? $machine['short_hours'] ?? 0),
                // Attendance machine figures for the month (null: no attendance read for the employee)
                'attendance' => $machine,
                'temp_advance' => (float) ($saved->temp_advance ?? $this->temporaryAdvance($employee->employee_id, $month)),
                'fixed_advance' => (float) ($saved->fixed_advance ?? $openLoan),
                'fixed_advance_deduction' => (float) ($saved->fixed_advance_deduction ?? min($lastInstalment, $openLoan)),
            ];
        });

        return ['payroll' => $payroll, 'period' => $period ?? array_merge(['total_working_days' => $headerDays], $this->settings()), 'rows' => $rows, 'attendance' => $attendance, 'holidays' => $holidays];
    }

    /** A saved payroll's items with employee details, in sheet order. */
    public function items(string $month): Collection
    {
        $payroll = $this->get($month);
        if (! $payroll) {
            return collect();
        }

        // paid_date / paid_bank_id: the line's own salary payment (Pay Remaining pays on other days / accounts)
        return PayrollItem::where('payroll_items.payroll_id', $payroll->payroll_id)
            ->join('employees', 'employees.employee_id', '=', 'payroll_items.employee_id')
            ->leftJoin('transactions as salary', 'salary.transaction_id', '=', 'payroll_items.salary_transaction_id')
            ->select('payroll_items.*', 'employees.employee_no', 'employees.name', 'employees.cnic',
                'salary.transaction_date as paid_date', 'salary.bank_id as paid_bank_id')
            ->orderBy('employees.name')
            ->get();
    }

    /**
     * One saved item with its employee and payroll. Payment date and account are the line's own
     * salary payment's (Pay Remaining), else the payroll's (no salary posted: net 0).
     */
    public function item(int $payrollItemId)
    {
        return PayrollItem::where('payroll_items.payroll_item_id', $payrollItemId)
            ->join('employees', 'employees.employee_id', '=', 'payroll_items.employee_id')
            ->join('payrolls', 'payrolls.payroll_id', '=', 'payroll_items.payroll_id')
            ->leftJoin('heads as dhead', 'dhead.head_id', '=', 'employees.department_id')
            ->leftJoin('transactions as salary', 'salary.transaction_id', '=', 'payroll_items.salary_transaction_id')
            ->select('payroll_items.*', 'employees.employee_no', 'employees.name', 'employees.cnic', 'dhead.name as department',
                'payrolls.month',
                DB::raw('COALESCE(salary.transaction_date, payrolls.payment_date) as payment_date'),
                DB::raw('COALESCE(salary.bank_id, payrolls.bank_id) as bank_id'),
                'payrolls.overtime_multiplier', 'payrolls.late_multiplier')
            ->first();
    }

    /**
     * Active salary employees (employee type 39, employee_status 1). Inactive employees are left
     * out, except $keepIds: those already in the payroll being edited, so re-saving a month does
     * not drop their saved salary.
     */
    public function employees(array $keepIds = []): Collection
    {
        return Employee::where('employee_type_id', self::SALARY_EMPLOYEE_TYPE)
            ->where(fn ($query) => $query->where('employee_status', self::ACTIVE_STATUS)
                ->when($keepIds, fn ($query) => $query->orWhereIn('employee_id', $keepIds)))
            ->orderBy('name')
            ->get(['employee_id', 'employee_no', 'name', 'designation', 'salary', 'attendance_id', 'department_id']);
    }

    /** Temporary advances paid to an employee within the month. */
    public function temporaryAdvance(int $employeeId, string $month): float
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();

        return $this->temporaryAdvanceBetween($employeeId, $start->toDateString(), $start->copy()->endOfMonth()->toDateString());
    }

    /** Temporary advances (Give Loan, temporary) paid to an employee between two dates. */
    public function temporaryAdvanceBetween(int $employeeId, string $from, string $to): float
    {
        return (float) Transaction::where('payee_id', $employeeId)
            ->where('transaction_to', 'employee')
            ->where('transaction_type', 'advance')
            ->where('advance_type', Transaction::ADVANCE_TEMPORARY)
            ->whereBetween('transaction_date', [$from, $to])
            ->sum('credit');
    }

    /**
     * Salary of each employee for a date range inside one month, for the Attendance Summary: the
     * payroll sheet's own defaults put through calculate(), so the summary never has rules of its own.
     *   total days    the month's payroll header if saved, else the month's working days (no Sundays)
     *   worked days   AttendanceRepository::rangeTotals (working days in the range - machine absents)
     *   holidays      company holidays in the range (paid)
     *   overtime / short hours from the machine; temporary advances given in the range;
     *   loan instalment = the last payroll's, at most the open loan (as the sheet pre-fills)
     * An employee already in the month's saved payroll gets the saved line (source 'payroll').
     * Returns [] when the range crosses months (a salary is worked out per month).
     *
     * @param  array  $totals  rangeTotals()['totals'], keyed by employee_id
     * @return array<int, array{source: string, line: array}>
     */
    public function estimate(string $from, string $to, array $totals): array
    {
        $month = substr($from, 0, 7);
        if ($month !== substr($to, 0, 7) || ! $totals) {
            return [];
        }

        $payroll = $this->get($month);
        $period = $payroll ? $this->period($payroll->toArray())
            : array_merge(['total_working_days' => $this->defaultWorkingDays($month)], $this->settings());
        $saved = $payroll ? PayrollItem::where('payroll_id', $payroll->payroll_id)->get()->keyBy('employee_id') : collect();
        $previous = $this->previousItems($month);
        $employees = Employee::whereIn('employee_id', array_keys($totals))->get(['employee_id', 'department_id', 'salary']);
        $hours = $this->hoursPerDay($employees);

        $result = [];
        foreach ($employees as $employee) {
            $id = $employee->employee_id;
            if ($line = $saved->get($id)) {
                $result[$id] = ['source' => 'payroll', 'line' => $line->toArray()];

                continue;
            }
            $t = $totals[$id];
            $openLoan = $this->openFixedLoan($id);
            $result[$id] = ['source' => 'estimate', 'line' => $this->calculate((float) $employee->salary, [
                'total_working_days' => $period['total_working_days'],
                'actual_working_days' => $t['worked_days'],
                'paid_leaves' => 0,
                'paid_holidays' => min($t['holidays'], (float) $period['total_working_days']),
                'hours_per_day' => $hours[$id]['hours'],
                'overtime_hours' => $t['overtime_hours'],
                'late_hours' => $t['short_hours'],
                'temp_advance' => $this->temporaryAdvanceBetween($id, $from, $to),
                'fixed_advance' => $openLoan,
                'fixed_advance_deduction' => min((float) ($previous[$id]->fixed_advance_deduction ?? 0), $openLoan),
            ], $period)];
        }

        return $result;
    }

    /**
     * Open long-term loan of an employee: loans given minus repaid. Give / Receive Loan entries
     * without a type (made before loans were typed) count as fixed loans.
     *
     * @param  array  $excludeTransactionIds  repayments to leave out (a payroll being edited)
     */
    public function openFixedLoan(int $employeeId, array $excludeTransactionIds = []): float
    {
        $sums = Transaction::where('payee_id', $employeeId)
            ->where('transaction_to', 'employee')
            ->whereIn('transaction_type', ['advance', 'receiveAdvance'])
            ->where(fn ($query) => $query->whereNull('advance_type')->orWhere('advance_type', Transaction::ADVANCE_FIXED))
            ->when($excludeTransactionIds, fn ($query) => $query->whereNotIn('transaction_id', $excludeTransactionIds))
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'advance' THEN credit ELSE 0 END), 0) as given")
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'receiveAdvance' THEN debit ELSE 0 END), 0) as repaid")
            ->first();

        return max(0, round((float) $sums->given - (float) $sums->repaid, 2));
    }

    /**
     * Paid hours per day per employee: always 8 (the duty, AttendanceRepository::DUTY_MINUTES), so the
     * hourly wage = gross / total days / 8. The department's Work In / Work Out (Settings > Heads >
     * Departments) is shown with them: the time between them beyond 8 hours is the unpaid break.
     * source 'missing' = the department has no times (the attendance then has no short time / overtime).
     *
     * @return array<int, array{hours: ?float, source: string, from: ?string, to: ?string, break: int}> by employee_id
     */
    public function hoursPerDay(Collection $employees): array
    {
        $departments = app(AttendanceRepository::class)->departmentHours();
        $result = [];

        foreach ($employees as $employee) {
            $department = $departments->get($employee->department_id);
            $span = $department ? HeadRepository::workingHours($department->work_start_time, $department->work_end_time) : null;
            $duty = AttendanceRepository::DUTY_MINUTES / 60;

            $result[$employee->employee_id] = $span
                ? ['hours' => $duty, 'source' => 'department', 'from' => substr($department->work_start_time, 0, 5),
                    'to' => substr($department->work_end_time, 0, 5), 'break' => (int) max(0, round(($span - $duty) * 60))]
                : ['hours' => $duty, 'source' => 'missing', 'from' => null, 'to' => null, 'break' => 0];
        }

        return $result;
    }

    /** Working days of a month by default: calendar days minus Sundays. */
    public function defaultWorkingDays(string $month): int
    {
        $day = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $day->copy()->endOfMonth();
        $days = 0;
        for (; $day->lte($end); $day->addDay()) {
            if (! $day->isSunday()) {
                $days++;
            }
        }

        return $days;
    }

    private function period(array $data): array
    {
        $settings = $this->settings();

        return [
            'total_working_days' => (float) $data['total_working_days'],
            'overtime_multiplier' => (float) ($data['overtime_multiplier'] ?? $settings['overtime_multiplier']),
            // Short time is deducted at the normal hourly wage: always 1 (user decision 2026-12-10)
            'late_multiplier' => 1.0,
        ];
    }

    /** The latest earlier payroll's items, keyed by employee_id. */
    private function previousItems(string $month): Collection
    {
        $previous = Payroll::where('month', '<', $month)->orderByDesc('month')->first();

        return $previous ? PayrollItem::where('payroll_id', $previous->payroll_id)->get()->keyBy('employee_id') : collect();
    }

    /** Post an employee's salary and deductions; returns the transaction ids. */
    private function post(int $employeeId, array $item, string $paymentDate, int $bankId, string $monthLabel): array
    {
        $base = [
            'payee_id' => $employeeId,
            'transaction_to' => 'employee',
            'transaction_date' => $paymentDate,
            'payee_bank_id' => 0,
            'created_by' => auth()->id(),
        ];
        $ids = ['salary_transaction_id' => null, 'temp_deduction_transaction_id' => null, 'fixed_deduction_transaction_id' => null];

        if ($item['net_salary'] > 0) {
            $ids['salary_transaction_id'] = Transaction::create(array_merge($base, [
                'bank_id' => $bankId,
                'transaction_type' => 'salary',
                'credit' => $item['net_salary'],
                'debit' => 0,
                'description' => 'Monthly Salary - '.$monthLabel,
            ]))->transaction_id;
        }
        // Deductions settle advances against the salary: no money moves, so not in bank / cash balances
        foreach ([
            'temp_deduction_transaction_id' => [$item['temp_advance'], Transaction::ADVANCE_TEMPORARY, 'Temporary Advance Deduction - '],
            'fixed_deduction_transaction_id' => [$item['fixed_advance_deduction'], Transaction::ADVANCE_FIXED, 'Loan Repayment - '],
        ] as $key => [$amount, $type, $label]) {
            if ($amount > 0) {
                $ids[$key] = Transaction::create(array_merge($base, [
                    'bank_id' => 0,
                    'ledger_flag' => 0,
                    'transaction_type' => 'receiveAdvance',
                    'advance_type' => $type,
                    'debit' => $amount,
                    'credit' => null,
                    'description' => $label.$monthLabel,
                ]))->transaction_id;
            }
        }

        return $ids;
    }

    /** Delete a saved payroll's items and the transactions they posted. */
    private function removePostings(Payroll $payroll): void
    {
        $items = PayrollItem::where('payroll_id', $payroll->payroll_id)->get();
        $ids = $items->flatMap(fn ($item) => [$item->salary_transaction_id, $item->temp_deduction_transaction_id, $item->fixed_deduction_transaction_id])->filter();
        if ($ids->isNotEmpty()) {
            Transaction::whereIn('transaction_id', $ids)->delete();
        }
        PayrollItem::where('payroll_id', $payroll->payroll_id)->delete();
    }

    /** Every transaction a saved payroll posted (subquery). */
    private function postedTransactionIds()
    {
        return DB::table('payroll_items')->whereNotNull('salary_transaction_id')->select('salary_transaction_id')
            ->union(DB::table('payroll_items')->whereNotNull('temp_deduction_transaction_id')->select('temp_deduction_transaction_id'))
            ->union(DB::table('payroll_items')->whereNotNull('fixed_deduction_transaction_id')->select('fixed_deduction_transaction_id'));
    }

    /** A month processed before payroll breakdowns: its salary and payroll loan-repayment transactions. */
    private function removeLegacyPostings(string $month): void
    {
        $date = Carbon::createFromFormat('Y-m', $month);
        Transaction::where('transaction_to', 'employee')
            // A saved payroll paid in this month (e.g. last month's salaries) is not legacy
            ->whereNotIn('transaction_id', $this->postedTransactionIds())
            ->whereYear('transaction_date', $date->year)
            ->whereMonth('transaction_date', $date->month)
            ->where(function ($query) {
                $query->where('transaction_type', 'salary')
                    ->orWhere(fn ($q) => $q->where('transaction_type', 'receiveAdvance')->where('description', 'like', 'Loan Repayment%'));
            })
            ->delete();
    }
}
