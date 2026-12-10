<?php

namespace App\Repositories;

use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;

class AttendanceRepository implements GlobalInterface
{
    /** Duty per day for everyone: 8 hours (user decision 2026-12-10); the rest of Work In - Work Out is break. */
    public const DUTY_MINUTES = 480;

    /**
     * Attendance is read from the machine (dailyAttendance / monthTotals); there are no stored rows
     * to list or change. Working hours come from the department heads (departmentHours()).
     */
    public function all()
    {
        return collect();
    }

    /**
     * Working hours set on department heads (head type 3), keyed by head_id: work_start_time /
     * work_end_time ('H:i:s' or null) and break_minutes. Late time and overtime are only calculated for
     * departments with both times (the break does not change them); payroll hours per day = the times
     * minus the break (HeadRepository::workingHours).
     */
    public function departmentHours()
    {
        return \App\Models\Head::where('head_type_id', HeadRepository::DEPARTMENT_TYPE)
            ->where(fn ($q) => $q->whereNotNull('work_start_time')->orWhereNotNull('work_end_time'))
            ->get(['head_id', 'work_start_time', 'work_end_time', 'break_minutes'])
            ->keyBy('head_id');
    }

    public function get($id)
    {
        return null;
    }

    public function store(array $data)
    {
        throw new RuntimeException('Attendance is read from the machine and cannot be stored.');
    }

    public function update($id, array $data)
    {
        throw new RuntimeException('Attendance is read from the machine and cannot be changed.');
    }

    public function delete($id)
    {
        throw new RuntimeException('Attendance is read from the machine and cannot be deleted.');
    }

    // =====================================================================
    // Attendance machine database (ZKTeco ATT2000.mdb)
    // =====================================================================

    /**
     * The path stored in Settings > Company, or the default from config/attendance.php.
     */
    public function machineDbSetting(): string
    {
        $saved = trim((string) Company::query()->value('attendance_db_path'));

        return $saved !== '' ? $saved : (string) config('attendance.default_path');
    }

    /**
     * Absolute path for a configured value (relative paths are under the project root).
     */
    public function resolveMachineDbPath(string $path): string
    {
        $path = trim($path);
        $isAbsolute = preg_match('/^([a-zA-Z]:[\\\\\/]|[\\\\\/])/', $path) === 1;

        return $isAbsolute ? $path : base_path(ltrim($path, '\\/'));
    }

    /**
     * Why a path cannot be used as the attendance database, or null when it can.
     * Used by Settings validation and before every read.
     */
    public function machineDbProblem(string $path): ?string
    {
        if (trim($path) === '') {
            return 'No attendance database file is configured.';
        }
        if (str_contains($path, "\0") || preg_match('/(^|[\\\\\/])\.\.([\\\\\/]|$)/', $path)) {
            return 'The attendance database path must not contain "..".';
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($extension, config('attendance.allowed_extensions', ['mdb', 'accdb']), true)) {
            return 'The attendance database must be a .mdb or .accdb file.';
        }

        $absolute = $this->resolveMachineDbPath($path);
        if (! is_file($absolute)) {
            return 'The attendance database file was not found at: '.$path;
        }
        if (! is_readable($absolute)) {
            return 'The attendance database file cannot be read (check file permissions): '.$path;
        }

        $real = realpath($absolute);
        if (! $this->insideAllowedDirs($real)) {
            return 'The attendance database must be inside an allowed folder (ATTENDANCE_DB_ALLOWED_DIRS in .env).';
        }

        return null;
    }

    /**
     * Status of the configured database for the attendance pages / settings form.
     *
     * @return array{setting: string, path: string, ok: bool, message: ?string}
     */
    public function machineDbStatus(): array
    {
        $setting = $this->machineDbSetting();
        $problem = $this->machineDbProblem($setting);

        return [
            'setting' => $setting,
            'path' => $this->resolveMachineDbPath($setting),
            'ok' => $problem === null,
            'message' => $problem,
        ];
    }

    /**
     * Every punch in [$dfrom 00:00, $dto 23:59:59], optionally only for some machine numbers.
     * The machine number is USERINFO.Badgenumber (the number enrolled on the device, which is
     * what is entered as the employee's Attendance No); CHECKINOUT.USERID is the device's
     * internal key, so punches are joined through USERINFO.
     *
     * @param  array<int, string>|null  $badges
     * @return array<int, array{badge: string, time: string, type: string}>
     *
     * @throws RuntimeException when the database cannot be opened or read (message is user-safe)
     */
    public function machinePunches(string $dfrom, string $dto, ?array $badges = null): array
    {
        $status = $this->machineDbStatus();
        if (! $status['ok']) {
            throw new RuntimeException($status['message']);
        }
        if (! in_array('odbc', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('The PHP PDO ODBC extension is not enabled on the server, so the attendance database cannot be read.');
        }

        $from = Carbon::parse($dfrom)->startOfDay()->format('Y-m-d H:i:s');
        $to = Carbon::parse($dto)->addDay()->startOfDay()->format('Y-m-d H:i:s');

        try {
            $path = realpath($status['path']);
            $db = new PDO("odbc:DRIVER={Microsoft Access Driver (*.mdb, *.accdb)}; DBQ={$path}; Uid=; Pwd=;");
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $sql = 'SELECT CHECKINOUT.USERID AS userid, USERINFO.Badgenumber AS badge, CHECKINOUT.CHECKTIME AS checktime,
                           CHECKINOUT.CHECKTYPE AS checktype, CHECKINOUT.VERIFYCODE AS verifycode, CHECKINOUT.sn AS sn
                    FROM CHECKINOUT INNER JOIN USERINFO ON CHECKINOUT.USERID = USERINFO.USERID
                    WHERE CHECKINOUT.CHECKTIME >= ? AND CHECKINOUT.CHECKTIME < ?
                    ORDER BY CHECKINOUT.CHECKTIME';
            $stmt = $db->prepare($sql);
            $stmt->execute([$from, $to]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $deleted = $this->deletedPunches($db, $from, $to);
        } catch (\PDOException $e) {
            Log::error('Attendance database read failed: '.$e->getMessage(), ['path' => $status['path']]);

            throw new RuntimeException('The attendance database could not be opened. Check that the file is a valid ATT2000 database and that the Microsoft Access ODBC driver is installed.');
        }

        $wanted = $badges === null ? null : array_flip(array_map([$this, 'normalizeBadge'], $badges));
        $punches = [];
        foreach ($rows as $row) {
            $badge = $this->normalizeBadge($row['badge'] ?? '');
            $time = $row['checktime'] ?? null;
            if ($badge === '' || empty($time) || strtotime($time) === false) {
                continue; // invalid record
            }
            if ($wanted !== null && ! isset($wanted[$badge])) {
                continue;
            }
            $time = Carbon::parse($time)->format('Y-m-d H:i:s');
            if (isset($deleted[$row['userid'].'|'.$time])) {
                continue; // deleted in the attendance software
            }
            $punches[] = [
                'badge' => $badge,
                'time' => $time,
                'type' => strtoupper(trim((string) ($row['checktype'] ?? ''))),
                // Added by hand in the attendance software (Append Log): no device serial, verify code 0
                'manual' => trim((string) ($row['sn'] ?? '')) === '' && (string) ($row['verifycode'] ?? '') === '0',
            ];
        }

        return $punches;
    }

    /**
     * Punches the attendance software marks as deleted (CHECKEXACT.ISDELETE), keyed "USERID|Y-m-d H:i:s".
     * CHECKEXACT is the software's log of manual changes; its added punches (ISADD) are also written
     * to CHECKINOUT, so only deletions need it. Missing table (other software versions): none.
     */
    private function deletedPunches(PDO $db, string $from, string $to): array
    {
        try {
            $stmt = $db->prepare('SELECT USERID, CHECKTIME FROM CHECKEXACT WHERE ISDELETE = 1 AND CHECKTIME >= ? AND CHECKTIME < ?');
            $stmt->execute([$from, $to]);
        } catch (\PDOException $e) {
            return [];
        }
        $deleted = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (! empty($row['CHECKTIME']) && strtotime($row['CHECKTIME']) !== false) {
                $deleted[$row['USERID'].'|'.Carbon::parse($row['CHECKTIME'])->format('Y-m-d H:i:s')] = true;
            }
        }

        return $deleted;
    }

    /**
     * Machine numbers are compared as trimmed text without leading zeros ("007" = "7").
     */
    public function normalizeBadge($badge): string
    {
        $badge = trim((string) $badge);
        $stripped = ltrim($badge, '0');

        return $stripped === '' && $badge !== '' ? '0' : $stripped;
    }

    private function insideAllowedDirs(string $realFile): bool
    {
        $dirs = config('attendance.allowed_dirs', []);
        if (empty($dirs)) {
            return true;
        }
        // The shipped default location always stays usable
        $dirs[] = public_path('resources');

        $file = strtolower(str_replace('\\', '/', $realFile));
        foreach ($dirs as $dir) {
            $realDir = realpath($this->resolveMachineDbPath($dir));
            if ($realDir === false) {
                continue;
            }
            $prefix = rtrim(strtolower(str_replace('\\', '/', $realDir)), '/').'/';
            if (str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Daily attendance rows of the given (salaried) employees for a date range, read from the
     * attendance machine database configured in Settings > Company. Used by the attendance pages
     * and the payroll sheet (monthTotals).
     *
     * @param  \Illuminate\Support\Collection  $employees  rows with employee_id, employee_no, name, salary, attendance_id, department_id
     * @return array{rows: array, warnings: array<int, string>, error: ?string}
     */
    public function dailyAttendance($employees, string $dfrom, string $dto): array
    {
        $warnings = [];

        // Employees without a machine number cannot be matched with the device
        $unmapped = $employees->filter(fn ($e) => trim((string) $e->attendance_id) === '');
        if ($unmapped->isNotEmpty()) {
            $warnings[] = 'No Attendance No (machine ID) is set for: '
                .$unmapped->map(fn ($e) => $e->employee_no.' - '.$e->name)->implode(', ')
                .'. Add it on the employee\'s edit page to show their attendance.';
        }
        $mapped = $employees->reject(fn ($e) => trim((string) $e->attendance_id) === '')->values();

        // One machine number entered on several employees: every one of them gets the same punches
        $duplicates = $mapped->groupBy(fn ($e) => $this->normalizeBadge($e->attendance_id))
            ->filter(fn ($group) => $group->count() > 1);
        foreach ($duplicates as $badge => $group) {
            $warnings[] = 'Attendance No '.$badge.' is entered on more than one employee ('
                .$group->map(fn ($e) => $e->employee_no.' - '.$e->name)->implode(', ')
                .'). Each machine ID should belong to one employee.';
        }

        if ($mapped->isEmpty()) {
            return ['rows' => [], 'warnings' => $warnings, 'error' => null];
        }

        try {
            $badges = $mapped->map(fn ($e) => (string) $e->attendance_id)->all();
            $punches = $this->machinePunches($dfrom, $dto, $badges);
        } catch (RuntimeException $e) {
            return ['rows' => [], 'warnings' => $warnings, 'error' => $e->getMessage()];
        }

        $rows = $this->processAttendanceData($punches, $mapped, $dfrom, $dto, $warnings);

        return ['rows' => $rows, 'warnings' => $warnings, 'error' => null];
    }

    /**
     * A month's attendance per employee from the machine, for the payroll sheet. The same daily rows
     * as the Attendance page (processAttendanceData), added up in minutes and rounded once:
     *   short_hours / overtime_hours  (2 decimals; short hours are deducted at the normal hourly wage)
     *   absent_days   working days (not Sunday, not a company holiday) without any punch
     *   hold_days     days with one punch (paid as a worked day, no short time / overtime until corrected)
     *   punched_days  working days with at least one punch
     * Only days up to today and up to the machine's last punch (its last download) are counted, so
     * days without machine data yet are not marked absent; until = the last day counted.
     * synced = false when the machine has no punch at all in the period for these employees
     * (not downloaded yet): the sheet then keeps full attendance instead of marking everyone absent.
     *
     * @return array{totals: array<int, array>, synced: bool, until: string, warnings: array<int, string>, error: ?string}
     */
    public function monthTotals($employees, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $until = $end->gt(Carbon::today()) ? Carbon::today() : $end;
        if ($until->lt($start)) {
            // A future month: nothing to read yet
            return ['totals' => [], 'synced' => false, 'until' => $start->toDateString(), 'warnings' => [], 'error' => null];
        }
        $result = $this->dailyAttendance($employees, $start->toDateString(), $until->toDateString());
        $until = Carbon::parse($this->countedUntil($result['rows'], $until->toDateString()));

        $totals = collect($result['rows'])
            ->filter(fn ($row) => $row['DATE'] <= $until->toDateString())
            ->groupBy('EID')
            ->map(function ($rows) {
                $s = $this->periodSummary($rows->all());

                return [
                    'short_hours' => round($s['short'] / 60, 2),
                    'overtime_hours' => round($s['overtime'] / 60, 2),
                    'absent_days' => $s['absent'],
                    'hold_days' => $s['hold'],
                    'punched_days' => $s['punched'],
                ];
            })->all();

        return [
            'totals' => $totals,
            'synced' => collect($totals)->sum('punched_days') > 0,
            'until' => $until->toDateString(),
            'warnings' => $result['warnings'],
            'error' => $result['error'],
        ];
    }

    /**
     * Per-employee totals of daily rows for a date range, counted the way the payroll sheet counts a
     * month (monthTotals): absent days only up to countedUntil() (days after it have no machine data
     * yet and count as worked), and no absents at all when the machine has no punch in the range
     * (not downloaded yet: full attendance, synced = false).
     *   working_days  days in the range that are not Sundays / company holidays
     *   worked_days   working_days - absent_days (one-punch "hold" days are worked)
     *   holidays      company holidays in the range (paid; Sundays are not counted)
     *
     * @return array{totals: array<int, array>, until: string, synced: bool}
     */
    public function rangeTotals(array $rows, string $dto): array
    {
        $until = $this->countedUntil($rows, $dto);
        $synced = collect($rows)->contains(fn ($row) => ! empty($row['PUNCHED']));

        $totals = collect($rows)->groupBy('EID')->map(function ($employeeRows) use ($until, $synced) {
            $all = $this->periodSummary($employeeRows->all());
            $counted = $this->periodSummary($employeeRows->filter(fn ($row) => $row['DATE'] <= $until)->all());
            $absent = $synced ? $counted['absent'] : 0;
            $first = $employeeRows->first();

            return [
                'EID' => $first['EID'],
                'ENO' => $first['ENO'],
                'NAME' => $first['NAME'],
                'SALARY' => (float) $first['SALARY'],
                'working_days' => $all['working_days'],
                'worked_days' => max(0, $all['working_days'] - $absent),
                'absent_days' => $absent,
                'hold_days' => $counted['hold'],
                'holidays' => $employeeRows->where('DETAIL', 'Holiday')->count(),
                'punched_days' => $counted['punched'],
                'short_hours' => round($counted['short'] / 60, 2),
                'overtime_hours' => round($counted['overtime'] / 60, 2),
            ];
        })->all();

        return ['totals' => $totals, 'until' => $until, 'synced' => $synced];
    }

    /**
     * Last day whose attendance counts: $dto, but not after today and not after the machine's last
     * punch among $rows (its last download). Later days have no machine data yet and must not count
     * as absent. Used by the payroll sheet (monthTotals) and the salary summary.
     */
    public function countedUntil(array $rows, string $dto): string
    {
        $until = min($dto, Carbon::today()->toDateString());
        $lastPunchDay = collect($rows)->filter(fn ($row) => $row['PUNCHED'] ?? false)->max('DATE');

        return $lastPunchDay && $lastPunchDay < $until ? $lastPunchDay : $until;
    }

    /**
     * One row per employee per day: the single attendance calculation, used by the Attendance page,
     * the salary summary and the payroll sheet (monthTotals). Rules (user decisions 2026-12-10):
     *
     *   Check-in = the day's first punch, check-out = its last punch (the device's IN / OUT key is
     *   not used: staff often press the wrong one). Punches within a few seconds count once, but a
     *   punch added by hand in the attendance software is never dropped (see withoutRepeats).
     *   Times are taken in whole minutes: the seconds of each punch are dropped (as the machine
     *   screen and the manual check sheet show them).
     *
     *   Duty = 8 hours a day for everyone (DUTY_MINUTES). The department's Work In / Work Out
     *   (Settings > Heads > Departments) gives the duty start and end; the time between them beyond
     *   8 hours is the unpaid break (09:00-18:00 = 1 h break, 09:00-17:30 = 0.5 h).
     *     counted   = check-out - max(check-in, duty start) - break   (coming early never counts)
     *     late-in   = max(0, check-in - duty start)                    (information only)
     *     short     = max(0, 8 h - counted)                            (deducted at the hourly wage)
     *     overtime  = max(0, counted - 8 h)
     *   A late arrival made up by staying late is netted within the same day; a day never has both
     *   short time and overtime; nothing is netted across days.
     *
     *   Sundays and company holidays (HR / Payroll > Work Holidays) are paid days off, never absent.
     *   Work on them (both punches): all time from check-in to check-out is overtime.
     *   One punch only: "Hold" - paid as a worked day, no short time or overtime until corrected.
     *   No punch on a working day: Absent.
     */
    private function processAttendanceData(array $punches, $employees, string $dfrom, string $dto, array &$warnings): array
    {
        $rows = [];
        $dateRange = $this->getDateRange($dfrom, $dto);
        $gap = (int) config('attendance.duplicate_punch_seconds', 120);
        $departmentHours = $this->departmentHours();
        $holidays = app(WorkHolidayRepository::class)->holidaysBetween($dfrom, $dto);
        // A punch / duty time in whole minutes (seconds dropped)
        $minute = fn (string $dateTime) => intdiv(strtotime(substr($dateTime, 0, 16).':00'), 60);

        // [badge][date] => punches of that day, in time order
        $byDay = [];
        foreach ($punches as $punch) {
            $byDay[$punch['badge']][substr($punch['time'], 0, 10)][] = $punch;
        }

        // Employees whose department has no Work In / Work Out times (no short time / overtime)
        $missingHours = [];

        foreach ($dateRange as $date) {
            $holidayName = $holidays[$date] ?? null;
            $offDay = $this->isSunday($date) ? 'Sunday' : ($holidayName !== null ? 'Holiday' : null);

            foreach ($employees as $employee) {
                $badge = $this->normalizeBadge($employee->attendance_id);
                $dayPunches = $this->withoutRepeats($byDay[$badge][$date] ?? [], $gap);
                [$checkin, $checkout] = $this->inAndOut($dayPunches);
                $row = [
                    'USERID' => $badge,
                    'ENO' => $employee->employee_no,
                    'EID' => $employee->employee_id,
                    'NAME' => $employee->name,
                    'SALARY' => $employee->salary,
                    'DATE' => $date,
                    'CHECKIN' => $checkin ?? 'N/A',
                    'CHECKOUT' => $checkout ?? 'N/A',
                    'DUTY_VALUE' => 0,      // minutes of duty that day (0 on days off)
                    'COUNTED_VALUE' => 0,   // minutes counted as worked
                    'LATE_IN_VALUE' => 0,   // minutes late at check-in (information only)
                    'SHORT_VALUE' => 0,     // minutes short of the duty
                    'OVERTIME_VALUE' => 0,  // minutes of overtime
                    'PUNCHED' => ! empty($dayPunches),
                    'HOLIDAY' => $offDay ? '1' : '0',
                    'HOLIDAY_NAME' => $holidayName,
                    'NOTE' => null,
                ];
                $both = $checkin && $checkout;

                if ($offDay) {
                    // Paid day off; work on it is all overtime (both punches needed)
                    $row['DETAIL'] = $offDay;
                    if ($both) {
                        $row['COUNTED_VALUE'] = $row['OVERTIME_VALUE'] = max(0, $minute($checkout) - $minute($checkin));
                        $row['NOTE'] = 'Worked: all overtime';
                    } elseif ($row['PUNCHED']) {
                        $row['NOTE'] = 'One punch: not counted (hold)';
                    }
                    $rows[] = $row;

                    continue;
                }

                if (! $row['PUNCHED']) {
                    $rows[] = $row + ['DETAIL' => 'Absent'];

                    continue;
                }
                if (! $both) {
                    // One punch: paid, no short time / overtime until the punch is corrected
                    $row['NOTE'] = 'One punch: correct it in the attendance software';
                    $rows[] = $row + ['DETAIL' => 'Hold'];

                    continue;
                }

                $department = $departmentHours->get($employee->department_id);
                $startTime = $department->work_start_time ?? null;
                $endTime = $department->work_end_time ?? null;
                if (! $startTime || ! $endTime) {
                    $missingHours[$employee->employee_id] = $employee->name;
                    $row['NOTE'] = 'Department has no Work In / Work Out';
                    $rows[] = $row + ['DETAIL' => 'Present'];

                    continue;
                }

                $dutyStart = $minute($date.' '.$startTime);
                $dutyEnd = $minute($date.' '.$endTime);
                if ($dutyEnd <= $dutyStart) {
                    $dutyEnd += 24 * 60; // night shift ends the next day
                }
                $break = max(0, ($dutyEnd - $dutyStart) - self::DUTY_MINUTES);
                $in = $minute($checkin);
                $counted = max(0, $minute($checkout) - max($in, $dutyStart) - $break);

                $rows[] = array_merge($row, [
                    'DUTY_VALUE' => self::DUTY_MINUTES,
                    'COUNTED_VALUE' => $counted,
                    'LATE_IN_VALUE' => max(0, $in - $dutyStart),
                    'SHORT_VALUE' => max(0, self::DUTY_MINUTES - $counted),
                    'OVERTIME_VALUE' => max(0, $counted - self::DUTY_MINUTES),
                    'DETAIL' => 'Present',
                ]);
            }
        }

        if ($missingHours) {
            $names = collect($missingHours)->values();
            $warnings[] = 'The department of '.$names->take(5)->implode(', ').($names->count() > 5 ? ' and '.($names->count() - 5).' more' : '')
                .' has no Work In / Work Out times, so short time / overtime was not calculated for them.'
                .' Set them under Settings > Heads > Departments.';
        }

        return $rows;
    }

    /**
     * Check-in and check-out of a day's punches: first and last; one punch is a check-in, or a
     * check-out when the device recorded it as OUT. [checkin|null, checkout|null]
     */
    private function inAndOut(array $dayPunches): array
    {
        if (empty($dayPunches)) {
            return [null, null];
        }
        $first = $dayPunches[0];
        if (count($dayPunches) >= 2) {
            return [$first['time'], $dayPunches[count($dayPunches) - 1]['time']];
        }

        return $first['type'] === 'O' ? [null, $first['time']] : [$first['time'], null];
    }

    /**
     * Drops punches made within $gap seconds of the previous kept punch (double presses). A punch
     * added by hand in the attendance software (a correction) is never dropped: it replaces a
     * machine punch it is close to, so the corrected time is the one used.
     */
    private function withoutRepeats(array $punches, int $gap): array
    {
        usort($punches, fn ($a, $b) => strcmp($a['time'], $b['time']));
        $kept = [];
        $lastTs = null;
        foreach ($punches as $punch) {
            $ts = strtotime($punch['time']);
            if ($lastTs !== null && $ts - $lastTs < $gap) {
                $last = count($kept) - 1;
                if (! empty($punch['manual']) && empty($kept[$last]['manual'])) {
                    $kept[$last] = $punch;
                    $lastTs = $ts;
                }

                continue;
            }
            $kept[] = $punch;
            $lastTs = $ts;
        }

        return $kept;
    }

    /**
     * Totals of daily rows (processAttendanceData), in minutes, plus hours with 2 decimals rounded
     * once from the minutes. Used by the Attendance page and monthTotals (the payroll sheet), so
     * both always show the same figures. Off days = Sundays + company holidays.
     */
    public function periodSummary(array $rows): array
    {
        $s = ['days' => 0, 'off_days' => 0, 'present' => 0, 'hold' => 0, 'absent' => 0, 'punched' => 0,
            'off_days_worked' => 0, 'short_days' => 0, 'overtime_days' => 0, 'late_days' => 0,
            'duty' => 0, 'counted' => 0, 'late_in' => 0, 'short' => 0, 'overtime' => 0];
        foreach ($rows as $row) {
            $s['days']++;
            match ($row['DETAIL']) {
                'Sunday', 'Holiday' => $s['off_days']++,
                'Present' => $s['present']++,
                'Hold' => $s['hold']++,
                default => $s['absent']++,
            };
            $s['punched'] += ! empty($row['PUNCHED']) && $row['HOLIDAY'] !== '1' ? 1 : 0;
            $s['off_days_worked'] += $row['HOLIDAY'] === '1' && ($row['COUNTED_VALUE'] ?? 0) > 0 ? 1 : 0;
            foreach (['duty' => 'DUTY_VALUE', 'counted' => 'COUNTED_VALUE', 'late_in' => 'LATE_IN_VALUE', 'short' => 'SHORT_VALUE', 'overtime' => 'OVERTIME_VALUE'] as $key => $field) {
                $s[$key] += (int) ($row[$field] ?? 0);
            }
            $s['short_days'] += ($row['SHORT_VALUE'] ?? 0) > 0 ? 1 : 0;
            $s['overtime_days'] += ($row['OVERTIME_VALUE'] ?? 0) > 0 ? 1 : 0;
            $s['late_days'] += ($row['LATE_IN_VALUE'] ?? 0) > 0 ? 1 : 0;
        }
        $s['working_days'] = $s['days'] - $s['off_days'];
        foreach (['duty', 'counted', 'short', 'overtime'] as $key) {
            $s[$key.'_hours'] = $this->hours($s[$key]);
        }

        return $s;
    }

    /** Minutes shown as hours with 2 decimals (75 -> "1.25"), the unit used on the payroll sheet. */
    public function hours($minutes): string
    {
        return number_format((int) $minutes / 60, 2);
    }

    private function isSunday($date)
    {
        return Carbon::parse($date)->isSunday();
    }

    private function getDateRange($start, $end)
    {
        $dateRange = [];
        $current = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();

        while ($current <= $end) {
            $dateRange[] = $current->toDateString();
            $current->addDay();
        }

        return $dateRange;
    }
}
