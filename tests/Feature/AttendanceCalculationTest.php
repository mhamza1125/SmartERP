<?php

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\AttendanceRepository;
use App\Repositories\PayrollRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The shared attendance calculation (AttendanceRepository::processAttendanceData) that the
 * Attendance page, the salary summary and the payroll sheet all read. Rules: user decisions
 * 2026-12-10 (8-hour duty, netting within the day, Sunday / holiday work = overtime, one punch =
 * hold, seconds dropped). Punches are passed in directly, so no attendance machine is needed.
 * Uses DatabaseTransactions: nothing is kept in the database.
 */
class AttendanceCalculationTest extends TestCase
{
    use DatabaseTransactions;

    private int $departmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        // Office department 09:00-18:00: 8 h duty + 1 h break
        $this->departmentId = DB::table('heads')->insertGetId([
            'head_type_id' => 3, 'name' => 'Test office '.uniqid(), 'head_status' => 1,
            'work_start_time' => '09:00:00', 'work_end_time' => '18:00:00', 'break_minutes' => 0,
            'action' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function employee(?int $departmentId = null): object
    {
        return (object) ['employee_id' => 990001, 'employee_no' => 'T0001', 'name' => 'Test', 'salary' => 50000,
            'attendance_id' => '9901', 'department_id' => $departmentId ?? $this->departmentId];
    }

    /**
     * Daily rows for punches: [['2026-11-02 08:57:39', 'I'], ...] (manual = 3rd item true).
     */
    private function rows(array $punches, string $from, string $to, ?object $employee = null): array
    {
        $list = array_map(fn ($p) => ['badge' => '9901', 'time' => $p[0], 'type' => $p[1] ?? 'I', 'manual' => $p[2] ?? false], $punches);
        $method = new ReflectionMethod(AttendanceRepository::class, 'processAttendanceData');
        $method->setAccessible(true);
        $warnings = [];

        return $method->invokeArgs(app(AttendanceRepository::class), [$list, collect([$employee ?? $this->employee()]), $from, $to, &$warnings]);
    }

    private function day(string $date, string $in, ?string $out): array
    {
        $punches = [[$date.' '.$in, 'I']];
        if ($out) {
            $punches[] = [$date.' '.$out, 'O'];
        }

        return $this->rows($punches, $date, $date)[0];
    }

    private function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2);
    }

    /** The six acceptance rows (E0030, Nov 2026): counted, late-in, short, overtime. */
    public function test_acceptance_days(): void
    {
        $cases = [
            ['2026-11-02', '08:57:39', '18:05:08', '8.08', 0, '0.00', '0.08'],
            ['2026-11-06', '09:04:55', '18:05:50', '8.02', 4, '0.00', '0.02'],
            ['2026-11-14', '09:01:20', '17:43:00', '7.70', 1, '0.30', '0.00'],
            ['2026-11-20', '10:05:21', '18:11:30', '7.10', 65, '0.90', '0.00'],
            ['2026-11-26', '09:20:34', '18:00:23', '7.67', 20, '0.33', '0.00'],
            ['2026-11-30', '09:44:25', '18:20:51', '7.60', 44, '0.40', '0.00'],
        ];
        foreach ($cases as [$date, $in, $out, $counted, $late, $short, $overtime]) {
            $row = $this->day($date, $in, $out);
            $this->assertSame(
                [$counted, $late, $short, $overtime, 'Present', '8.00'],
                [$this->hours($row['COUNTED_VALUE']), $row['LATE_IN_VALUE'], $this->hours($row['SHORT_VALUE']), $this->hours($row['OVERTIME_VALUE']), $row['DETAIL'], $this->hours($row['DUTY_VALUE'])],
                "acceptance row $date"
            );
        }
    }

    /** E0030's whole November: the month totals the payroll sheet takes. */
    public function test_acceptance_month_totals(): void
    {
        DB::table('work_holidays')->insert(['date_from' => '2026-11-09', 'date_to' => '2026-11-09', 'description' => 'Test holiday', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $days = [
            '02' => ['08:57:39', '18:05:08'], '03' => ['09:00:00', '17:59:58'], '04' => ['08:55:28', '18:01:17'], '05' => ['09:00:10', '18:05:03'],
            '06' => ['09:04:55', '18:05:50'], '07' => ['09:02:43', '18:12:40'], '10' => ['09:01:09', '19:42:00'], '11' => ['09:14:55', '18:28:31'],
            '12' => ['08:56:30', '19:14:10'], '13' => ['09:04:38', '18:39:22'], '14' => ['09:01:20', '17:43:00'], '16' => ['09:09:48', '19:11:10'],
            '17' => ['08:59:19', '18:30:39'], '18' => ['09:02:23', '18:22:58'], '19' => ['09:03:15', '18:23:12'], '20' => ['10:05:21', '18:11:30'],
            '21' => ['09:00:01', '18:47:49'], '24' => ['08:56:09', '18:40:19'], '25' => ['08:56:13', '18:15:00'], '26' => ['09:20:34', '18:00:23'],
            '27' => ['09:01:01', '18:07:34'], '28' => ['08:56:39', '18:30:41'], '30' => ['09:44:25', '18:20:51'],
        ];
        $punches = [];
        foreach ($days as $d => [$in, $out]) {
            $punches[] = ["2026-11-$d $in", 'I'];
            $punches[] = ["2026-11-$d $out", 'I'];
        }
        $s = app(AttendanceRepository::class)->periodSummary($this->rows($punches, '2026-11-01', '2026-11-30'));

        $this->assertSame([23, 1, 5, 0], [$s['present'], $s['absent'], $s['off_days'] - 1, $s['hold']], 'present / absent / weekly off / hold');
        $this->assertSame(6, $s['off_days'], '5 Sundays + 1 holiday');
        $this->assertSame('1.95', $s['short_hours']);
        // 516 minutes; the check sheet adds daily 2-dp values (8.58): within the agreed ±0.02
        $this->assertSame('8.60', $s['overtime_hours']);
        $this->assertSame(170, $s['late_in']);
    }

    public function test_early_arrival_is_never_counted(): void
    {
        $row = $this->day('2026-11-02', '08:00:00', '18:00:00');
        $this->assertSame([480, 0, 0, 0], [$row['COUNTED_VALUE'], $row['LATE_IN_VALUE'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
    }

    public function test_early_leave_is_short_time(): void
    {
        $row = $this->day('2026-11-02', '09:00:00', '17:00:00');
        $this->assertSame([420, 60, 0], [$row['COUNTED_VALUE'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
    }

    public function test_late_arrival_made_up_the_same_day_is_netted(): void
    {
        // 1 h late, 1 h longer: full duty, no short time, no overtime
        $row = $this->day('2026-11-02', '10:00:00', '19:00:00');
        $this->assertSame([480, 60, 0, 0], [$row['COUNTED_VALUE'], $row['LATE_IN_VALUE'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);

        // Overtime only after the full 8 hours: 1 h late, 2 h longer = 1 h overtime
        $row = $this->day('2026-11-02', '10:00:00', '20:00:00');
        $this->assertSame([0, 60], [$row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
    }

    public function test_netting_is_per_day_not_across_days(): void
    {
        $rows = $this->rows([
            ['2026-11-02 09:00:00', 'I'], ['2026-11-02 17:00:00', 'O'],   // 1 h short
            ['2026-11-03 09:00:00', 'I'], ['2026-11-03 19:00:00', 'O'],   // 1 h overtime
        ], '2026-11-02', '2026-11-03');
        $s = app(AttendanceRepository::class)->periodSummary($rows);
        $this->assertSame(['1.00', '1.00'], [$s['short_hours'], $s['overtime_hours']]);
    }

    public function test_half_hour_break_department(): void
    {
        // 09:00-17:30 = 8 h duty + 0.5 h break
        DB::table('heads')->where('head_id', $this->departmentId)->update(['work_end_time' => '17:30:00']);
        $row = $this->day('2026-11-02', '09:00:00', '17:30:00');
        $this->assertSame([480, 0, 0], [$row['COUNTED_VALUE'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
    }

    public function test_sunday_and_holiday_work_is_all_overtime(): void
    {
        $sunday = $this->day('2026-11-08', '10:00:00', '14:30:00');
        $this->assertSame(['Sunday', 270, 0], [$sunday['DETAIL'], $sunday['OVERTIME_VALUE'], $sunday['SHORT_VALUE']]);

        DB::table('work_holidays')->insert(['date_from' => '2026-11-09', 'date_to' => '2026-11-09', 'description' => 'Test holiday', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $holiday = $this->day('2026-11-09', '09:00:00', '13:00:00');
        $this->assertSame(['Holiday', 240], [$holiday['DETAIL'], $holiday['OVERTIME_VALUE']]);

        $notWorked = $this->rows([], '2026-11-09', '2026-11-09')[0];
        $this->assertSame(['Holiday', 0], [$notWorked['DETAIL'], $notWorked['OVERTIME_VALUE']], 'a holiday is never absent');
    }

    public function test_one_punch_is_hold_with_no_hours(): void
    {
        $row = $this->day('2026-11-02', '09:30:00', null);
        $this->assertSame(['Hold', 0, 0, 0], [$row['DETAIL'], $row['COUNTED_VALUE'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
        $s = app(AttendanceRepository::class)->periodSummary([$row]);
        $this->assertSame([1, 0, 1], [$s['hold'], $s['absent'], $s['punched']], 'hold is not absent (paid as worked)');
    }

    public function test_a_31_day_month(): void
    {
        $rows = $this->rows([], '2026-12-01', '2026-12-31');
        $s = app(AttendanceRepository::class)->periodSummary($rows);
        // December 2026: 31 days, 4 Sundays (6, 13, 20, 27)
        $this->assertSame([31, 4, 27, 27], [$s['days'], $s['off_days'], $s['working_days'], $s['absent']]);
    }

    public function test_manual_correction_replaces_a_nearby_machine_punch(): void
    {
        // The supervisor appended 19:30:00 next to the machine's 19:29:18 (badge 19, 02-11-2026)
        $rows = $this->rows([
            ['2026-11-02 07:45:04', 'I'], ['2026-11-02 07:45:06', 'I'],
            ['2026-11-02 19:29:18', 'I'], ['2026-11-02 19:29:20', 'I'],
            ['2026-11-02 19:30:00', 'O', true],
        ], '2026-11-02', '2026-11-02');
        $this->assertSame(['2026-11-02 07:45:04', '2026-11-02 19:30:00'], [$rows[0]['CHECKIN'], $rows[0]['CHECKOUT']]);
    }

    public function test_department_without_times_gets_no_short_or_overtime(): void
    {
        $noTimes = DB::table('heads')->insertGetId(['head_type_id' => 3, 'name' => 'No times '.uniqid(), 'head_status' => 1,
            'break_minutes' => 0, 'action' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $row = $this->rows([['2026-11-02 09:00:00', 'I'], ['2026-11-02 20:00:00', 'O']], '2026-11-02', '2026-11-02', $this->employee($noTimes))[0];
        $this->assertSame(['Present', 0, 0], [$row['DETAIL'], $row['SHORT_VALUE'], $row['OVERTIME_VALUE']]);
    }

    public function test_payroll_uses_8_hours_and_the_normal_rate_for_short_time(): void
    {
        $payroll = app(PayrollRepository::class);
        $employee = (object) ['employee_id' => 1, 'department_id' => $this->departmentId];
        $hours = $payroll->hoursPerDay(collect([$employee]))[1];
        $this->assertSame([8.0, '09:00', '18:00', 60], [(float) $hours['hours'], $hours['from'], $hours['to'], $hours['break']]);
        $this->assertSame(1.0, $payroll->settings()['late_multiplier']);

        // E0030 by the rules: 50,000 / 30 days / 8 h = 208.33 an hour; short 1.95 h, overtime 8.58 h x 2
        $item = $payroll->calculate(50000, ['total_working_days' => 30, 'actual_working_days' => 29, 'hours_per_day' => 8,
            'overtime_hours' => 8.58, 'late_hours' => 1.95], ['total_working_days' => 30, 'overtime_multiplier' => 2, 'late_multiplier' => 1]);
        $this->assertSame([48333.33, 3575.0, 406.25], [$item['salary_for_days'], $item['overtime_amount'], $item['late_deduction']]);
        $this->assertSame(51500.0, $item['net_salary']); // 51,502.08 rounded to the nearest 10
    }
}
