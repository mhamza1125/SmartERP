<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\User;
use App\Models\WorkHoliday;
use App\Repositories\AttendanceRepository;
use App\Repositories\PayrollRepository;
use App\Repositories\WorkHolidayRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Company holidays (HR / Payroll > Work Holidays): the register, attendance (holiday, not absent)
 * and payroll (paid per month, also for a period crossing two months).
 * Uses Dec 2031 / Jan 2032, months no real data uses. Rolled back after each test.
 *
 * Period used: Sat 27 Dec 2031 - Mon 5 Jan 2032 = 10 calendar days; Sun 28 Dec and Sun 4 Jan are
 * Sundays (already off), so each month has 4 paid holidays. Dec and Jan have 27 non-Sunday days.
 */
class WorkHolidayTest extends TestCase
{
    use DatabaseTransactions;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('role_id', User::ROLE_ADMIN)->first();
        $employee = Employee::where('employee_type_id', 39)->first();
        if (! $admin || ! $employee) {
            $this->markTestSkipped('Needs an admin user and a salary employee.');
        }
        $this->actingAs($admin);
        $employee->update(['salary' => 10000]);
        $this->employee = $employee->fresh();
        WorkHoliday::where('date_to', '>=', '2031-11-01')->where('date_from', '<=', '2032-02-29')->delete();
    }

    public function test_a_holiday_period_crossing_two_months_is_split_by_calendar_month(): void
    {
        $this->post(route('holiday.store'), [
            'date_from' => '2031-12-27', 'date_to' => '2032-01-05', 'description' => 'Annual closure',
        ])->assertSessionHasNoErrors()->assertRedirect(route('holiday.index'));

        $repo = app(WorkHolidayRepository::class);
        $this->assertSame(['2031-12-27', '2031-12-29', '2031-12-30', '2031-12-31'], array_keys($repo->monthHolidays('2031-12')));
        $this->assertSame(['2032-01-01', '2032-01-02', '2032-01-03', '2032-01-05'], array_keys($repo->monthHolidays('2032-01')));
        $this->assertSame(0, $repo->paidHolidayDays('2032-02'));

        $listed = $repo->all()->firstWhere('description', 'Annual closure');
        $this->assertSame(10, $listed->days);
        $this->assertSame(8, $listed->paid_days);
        $this->assertSame(['2031-12' => 4, '2032-01' => 4], $listed->months);

        $this->get(route('holiday.index'))->assertOk()->assertSee('Annual closure')->assertSee('Dec 2031');
    }

    public function test_overlapping_or_reversed_dates_are_refused(): void
    {
        WorkHoliday::create(['date_from' => '2031-12-27', 'date_to' => '2032-01-05', 'description' => 'Annual closure', 'created_by' => auth()->id()]);

        $this->post(route('holiday.store'), ['date_from' => '2032-01-05', 'date_to' => '2032-01-06', 'description' => 'Overlap'])
            ->assertSessionHasErrors('date_from');
        $this->post(route('holiday.store'), ['date_from' => '2032-01-10', 'date_to' => '2032-01-09', 'description' => 'Reversed'])
            ->assertSessionHasErrors('date_to');
        $this->assertSame(0, WorkHoliday::whereIn('description', ['Overlap', 'Reversed'])->count());
    }

    public function test_holidays_are_shown_on_attendance_and_never_counted_absent(): void
    {
        WorkHoliday::create(['date_from' => '2031-12-27', 'date_to' => '2032-01-05', 'description' => 'Annual closure', 'created_by' => auth()->id()]);
        $employee = (object) ['employee_id' => 1, 'employee_no' => 'E1', 'name' => 'Test', 'salary' => 10000, 'attendance_id' => '9999', 'department_id' => 0];

        // processAttendanceData is the shared calculation behind the attendance pages and the payroll
        $method = new \ReflectionMethod(AttendanceRepository::class, 'processAttendanceData');
        $method->setAccessible(true);
        $warnings = [];
        $rows = collect($method->invokeArgs(app(AttendanceRepository::class), [[], collect([$employee]), '2031-12-26', '2031-12-29', &$warnings]))
            ->keyBy('DATE');

        $this->assertSame('Absent', $rows['2031-12-26']['DETAIL']);      // a working day without a punch
        $this->assertSame('Holiday', $rows['2031-12-27']['DETAIL']);
        $this->assertSame('Annual closure', $rows['2031-12-27']['HOLIDAY_NAME']);
        $this->assertSame('Sunday', $rows['2031-12-28']['DETAIL']);
        $this->assertSame('Holiday', $rows['2031-12-29']['DETAIL']);
    }

    public function test_each_month_pays_its_own_holidays_without_deduction(): void
    {
        WorkHoliday::create(['date_from' => '2031-12-27', 'date_to' => '2032-01-05', 'description' => 'Annual closure', 'created_by' => auth()->id()]);
        $id = $this->employee->employee_id;

        foreach (['2031-12', '2032-01'] as $month) {
            $row = collect(app(PayrollRepository::class)->sheet($month)['rows'])->firstWhere('employee.employee_id', $id);
            $this->assertSame(4, $row->paid_holidays, "{$month} shows its own 4 holidays");
            $this->get(route('payroll.create', ['month' => $month]))->assertOk()
                ->assertSee('4 paid holidays this month')->assertSee('Annual closure (4)')->assertSee('Paid days')->assertSee('Do not add them to Worked');

            // Worked every other day (27 working days - 4 holidays): full salary, nothing deducted
            $this->post(route('payroll.store'), $this->sheet($month, 23))->assertSessionHasNoErrors();
            $item = $this->item($month);
            $this->assertEqualsWithDelta(4, $item->paid_holidays, 0.001);
            $this->assertEqualsWithDelta(10000, $item->salary_for_days, 0.001);
            $this->assertEqualsWithDelta(10000, $item->net_salary, 0.001);
        }

        // Re-saved (Edit; Create never replaces a saved month). One real absence is still deducted, the holidays are not: 10,000 x (22 + 4) / 27
        $this->put(route('payroll.update', '2031-12'), $this->sheet('2031-12', 22))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(9629.63, $this->item('2031-12')->salary_for_days, 0.001);
        $this->get(route('payroll.slip', $this->item('2031-12')->payroll_item_id))->assertOk()->assertSee('Paid Holidays');
    }

    public function test_holidays_cannot_also_be_entered_as_worked_days(): void
    {
        WorkHoliday::create(['date_from' => '2031-12-27', 'date_to' => '2032-01-05', 'description' => 'Annual closure', 'created_by' => auth()->id()]);

        // 27 worked + 4 holidays > 27 total days
        $this->post(route('payroll.store'), $this->sheet('2031-12', 27))
            ->assertSessionHasErrors("employees.{$this->employee->employee_id}.actual_working_days");
        $this->assertStringContainsString('Worked can be at most 23', session('errors')->first("employees.{$this->employee->employee_id}.actual_working_days"));
    }

    public function test_payroll_without_holidays_is_unchanged(): void
    {
        $this->post(route('payroll.store'), $this->sheet('2032-02', 25, 25))->assertSessionHasNoErrors();
        $item = $this->item('2032-02');
        $this->assertEqualsWithDelta(0, $item->paid_holidays, 0.001);
        $this->assertEqualsWithDelta(10000, $item->salary_for_days, 0.001);
    }

    public function test_a_holiday_can_be_deleted(): void
    {
        $holiday = WorkHoliday::create(['date_from' => '2031-12-27', 'date_to' => '2031-12-27', 'description' => 'One day', 'created_by' => auth()->id()]);

        $this->getJson(route('holiday.deleteCheck', $holiday->work_holiday_id))->assertOk()->assertJsonPath('success', true);
        $this->delete(route('holiday.destroy', $holiday->work_holiday_id), ['confirmed' => 1])->assertRedirect(route('holiday.index'));
        $this->assertNull(WorkHoliday::find($holiday->work_holiday_id));
    }

    private function sheet(string $month, float $worked, float $totalDays = 27): array
    {
        return [
            'month' => $month, 'total_working_days' => $totalDays,
            'overtime_multiplier' => 2, 'late_multiplier' => 1, 'payment_date' => \App\Support\FinancialDate::today(), 'bank_id' => 0,
            'employee_ids' => [$this->employee->employee_id],
            'employees' => [$this->employee->employee_id => [
                'actual_working_days' => $worked, 'paid_leaves' => 0, 'overtime_hours' => 0, 'late_hours' => 0,
                'temp_advance' => 0, 'fixed_advance' => 0, 'fixed_advance_deduction' => 0,
            ]],
        ];
    }

    private function item(string $month): PayrollItem
    {
        return PayrollItem::join('payrolls', 'payrolls.payroll_id', '=', 'payroll_items.payroll_id')
            ->where('payrolls.month', $month)
            ->where('payroll_items.employee_id', $this->employee->employee_id)
            ->select('payroll_items.*')
            ->firstOrFail();
    }
}
