<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Repositories\AttendanceRepository;
use App\Repositories\PayrollRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Attendance Summary on the payroll's own rules (AttendanceRepository::rangeTotals +
 * PayrollRepository::estimate -> calculate), total salary rounded to the nearest 10, and the
 * report context the attendance pages hand to their print / export buttons.
 * Punches are passed in directly, so no attendance machine is needed. Nothing is kept.
 */
class AttendanceSummaryTest extends TestCase
{
    use DatabaseTransactions;

    private int $departmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        // 09:00-18:00: 8 h duty + 1 h break
        $this->departmentId = DB::table('heads')->insertGetId([
            'head_type_id' => 3, 'name' => 'Test office '.uniqid(), 'head_status' => 1,
            'work_start_time' => '09:00:00', 'work_end_time' => '18:00:00', 'break_minutes' => 0,
            'action' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_total_salary_is_rounded_to_the_nearest_10(): void
    {
        foreach ([[1234, 1230], [1235, 1240], [6139.42, 6140], [9999.99, 10000], [4.99, 0], [-3, 0], [0, 0]] as [$amount, $expected]) {
            $this->assertSame((float) $expected, PayrollRepository::roundSalary($amount), "{$amount}");
        }

        // Only the total is rounded: the parts keep their decimals, the difference is the round off
        $line = app(PayrollRepository::class)->calculate(10000, [
            'total_working_days' => 26, 'actual_working_days' => 24, 'hours_per_day' => 8,
            'overtime_hours' => 5, 'late_hours' => 1.5, 'temp_advance' => 2000, 'fixed_advance' => 100000, 'fixed_advance_deduction' => 1500,
        ], ['total_working_days' => 26, 'overtime_multiplier' => 2, 'late_multiplier' => 1]);
        $this->assertEqualsWithDelta(9230.77, $line['salary_for_days'], 0.001);
        $this->assertEqualsWithDelta(6140, $line['net_salary'], 0.001);
        $this->assertEqualsWithDelta(0.58, PayrollRepository::roundOff($line), 0.001);
    }

    /** Mon 2 - Sun 8 Nov 2026, last machine punch Sat 7 Nov. */
    public function test_range_totals_count_the_way_the_payroll_does(): void
    {
        $rows = $this->rows([
            ['2026-11-02 09:00:00'], ['2026-11-02 18:00:00'],   // Mon: full day
            // Tue 3: no punch -> absent
            ['2026-11-04 09:00:00'],                            // Wed: one punch -> hold (worked)
            ['2026-11-05 09:00:00'], ['2026-11-05 19:00:00'],   // Thu: 1 h overtime
            ['2026-11-06 10:00:00'], ['2026-11-06 18:00:00'],   // Fri: 1 h short
            ['2026-11-07 09:00:00'], ['2026-11-07 18:00:00'],   // Sat: full day
        ], '2026-11-02', '2026-11-10');
        $repo = app(AttendanceRepository::class);

        $range = $repo->rangeTotals($rows, '2026-11-10');
        $t = $range['totals'][990001];
        $this->assertSame('2026-11-07', $range['until'], 'counted up to the last machine punch');
        $this->assertTrue($range['synced']);
        // Mon 9 / Tue 10 have no machine data yet: worked, not absent (as on the payroll sheet)
        $this->assertSame([8, 7, 1, 1, 0], [$t['working_days'], $t['worked_days'], $t['absent_days'], $t['hold_days'], $t['holidays']]);
        $this->assertEqualsWithDelta(1.0, $t['short_hours'], 0.001);
        $this->assertEqualsWithDelta(1.0, $t['overtime_hours'], 0.001);

        // No punch at all in the period (machine not downloaded): full attendance
        $empty = $repo->rangeTotals($this->rows([], '2026-11-02', '2026-11-07'), '2026-11-07');
        $this->assertFalse($empty['synced']);
        $this->assertSame([6, 6, 0], [$empty['totals'][990001]['working_days'], $empty['totals'][990001]['worked_days'], $empty['totals'][990001]['absent_days']]);
    }

    public function test_summary_salary_is_the_payroll_calculation(): void
    {
        $employee = Employee::where('employee_type_id', 39)->firstOrFail();
        $employee->update(['salary' => 26000, 'department_id' => $this->departmentId]);
        $payroll = app(PayrollRepository::class);
        $month = '2031-03'; // no real payroll uses it
        $id = $employee->employee_id;
        $totals = [$id => ['worked_days' => 20, 'holidays' => 2, 'short_hours' => 2.5, 'overtime_hours' => 4]];

        $estimate = $payroll->estimate('2031-03-01', '2031-03-31', $totals)[$id];
        $this->assertSame('estimate', $estimate['source']);
        $openLoan = $payroll->openFixedLoan($id);
        $expected = $payroll->calculate(26000, [
            'total_working_days' => 26, 'actual_working_days' => 20, 'paid_leaves' => 0, 'paid_holidays' => 2, 'hours_per_day' => 8,
            'overtime_hours' => 4, 'late_hours' => 2.5, 'temp_advance' => 0, 'fixed_advance' => $openLoan,
            'fixed_advance_deduction' => $estimate['line']['fixed_advance_deduction'],
        ], ['total_working_days' => 26] + $payroll->settings());
        $this->assertEquals($expected, $estimate['line']);
        // 26,000 x 22 / 26 = 22,000; 125 an hour
        $this->assertEqualsWithDelta(22000, $estimate['line']['salary_for_days'], 0.001);
        $this->assertEqualsWithDelta(312.5, $estimate['line']['late_deduction'], 0.001);
        $this->assertEquals(0, fmod($estimate['line']['net_salary'], 10), 'total salary rounded to 10');

        // A range across months has no salary (worked out per month)
        $this->assertSame([], $payroll->estimate('2031-03-20', '2031-04-05', $totals));

        // Once the payroll line is saved the summary shows the saved line
        $this->post(route('payroll.store'), [
            'month' => $month, 'total_working_days' => 26, 'overtime_multiplier' => 2, 'late_multiplier' => 1,
            'payment_date' => \App\Support\FinancialDate::today(), 'bank_id' => 0, 'employee_ids' => [$id],
            'employees' => [$id => ['actual_working_days' => 26, 'temp_advance' => 0, 'fixed_advance_deduction' => 0]],
        ])->assertSessionHasNoErrors();
        $saved = $payroll->estimate('2031-03-01', '2031-03-31', $totals)[$id];
        $this->assertSame('payroll', $saved['source']);
        $this->assertEqualsWithDelta(26000, $saved['line']['net_salary'], 0.001);
    }

    public function test_pages_hand_their_context_to_print_and_export(): void
    {
        $employee = Employee::where('employee_type_id', 39)->firstOrFail();

        $this->post(route('attendance.filter'), ['employee_id' => $employee->employee_id, 'dfrom' => '2026-11-01', 'dto' => '2026-11-30'])
            ->assertOk()
            ->assertSee('data-export-meta', false)
            ->assertSee('Attendance_'.$employee->employee_no.'_2026-11-01_2026-11-30', false)
            ->assertSee($employee->name);

        $this->post(route('attendance.summary'), ['employee_id' => 0, 'dfrom' => '2026-11-01', 'dto' => '2026-11-30'])
            ->assertOk()
            ->assertSee('Attendance_Summary_2026-11-01_2026-11-30', false)
            ->assertSee('Salary Month');
    }

    /** Daily rows of the test employee for punches [['Y-m-d H:i:s'], ...]. */
    private function rows(array $punches, string $from, string $to): array
    {
        $employee = (object) ['employee_id' => 990001, 'employee_no' => 'T0001', 'name' => 'Test', 'salary' => 26000,
            'attendance_id' => '9901', 'department_id' => $this->departmentId];
        $list = array_map(fn ($p) => ['badge' => '9901', 'time' => $p[0], 'type' => 'I', 'manual' => false], $punches);
        $method = new ReflectionMethod(AttendanceRepository::class, 'processAttendanceData');
        $method->setAccessible(true);
        $warnings = [];

        return $method->invokeArgs(app(AttendanceRepository::class), [$list, collect([$employee]), $from, $to, &$warnings]);
    }
}
