<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Employee ledger (2026-12-23): screen and print show the same rows and balance; a salary paid
 * comes with the salary owed for it, so paying a salary leaves the balance as it was.
 */
class EmployeeLedgerTest extends TestCase
{
    use DatabaseTransactions;

    private int $employeeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->employeeId = (int) DB::table('employees')->value('employee_id');
        if (! $this->employeeId) {
            $this->markTestSkipped('needs an employee');
        }
    }

    private function entry(string $type, string $date, array $amount): Transaction
    {
        return Transaction::create($amount + [
            'transaction_to' => 'employee', 'transaction_type' => $type, 'payee_id' => $this->employeeId,
            'bank_id' => 0, 'transaction_date' => $date, 'description' => 'Monthly Salary - January 2031', 'created_by' => auth()->id(),
        ]);
    }

    /** [screen balance, print balance, print running balance of the last row] */
    private function balances(array $filter = []): array
    {
        $screen = $this->get(route('employee.detail', $this->employeeId).($filter ? '?'.http_build_query($filter) : ''))->assertOk();
        $print = $this->get(route('employee.ledger.print', $this->employeeId).($filter ? '?'.http_build_query($filter) : ''))->assertOk();
        $this->assertEquals($screen->viewData('detail')->values()->all(), $print->viewData('detail')->values()->all(), 'same rows');
        $this->assertEquals($screen->viewData('oBalance'), $print->viewData('oBalance'), 'same opening balance');

        return [round($screen->viewData('balance'), 2), round($print->viewData('balance'), 2)];
    }

    public function test_paying_a_salary_leaves_the_balance_as_it_was_on_screen_and_print(): void
    {
        [$screen, $print] = $this->balances();
        $this->assertSame($screen, $print);

        $salary = $this->entry('salary', '2031-01-31', ['credit' => 30000, 'debit' => 0]);
        $this->assertSame([$screen, $screen], $this->balances());

        // Shown as a pair: owed (Credit column) and paid (Debit column)
        $rows = $this->get(route('employee.detail', $this->employeeId))->viewData('detail')->values();
        $owed = $rows->firstWhere('transaction_type', 'salaryDue');
        $this->assertEquals([30000, null], [$owed->debit, $owed->credit]);
        $this->assertEquals(30000, $rows->firstWhere('transaction_id', $salary->transaction_id)->credit);
        $this->get(route('employee.ledger.print', $this->employeeId))->assertSee('Salary owed');

        // An older salary entry holding its amount in debit is still a payment
        $this->entry('salary', '2031-01-31', ['debit' => 1000, 'credit' => null]);
        $this->assertSame([$screen, $screen], $this->balances());

        // An advance is owed back by the employee; its deduction from the salary settles it
        $this->entry('advance', '2031-01-05', ['credit' => 5000]);
        $this->assertSame([$screen - 5000, $screen - 5000], $this->balances());
        $this->entry('receiveAdvance', '2031-01-31', ['debit' => 5000]);
        $this->assertSame([$screen, $screen], $this->balances());
    }

    public function test_a_period_opens_with_the_balance_of_everything_before_it(): void
    {
        $this->entry('salary', '2031-01-31', ['credit' => 30000, 'debit' => 0]);
        $this->entry('advance', '2031-01-05', ['credit' => 5000]);
        [$all] = $this->balances();

        $period = ['dfrom' => '2031-02-01', 'dto' => '2031-02-28'];
        $page = $this->get(route('employee.detail', $this->employeeId).'?'.http_build_query($period))->assertOk();
        $this->assertEqualsWithDelta($all, $page->viewData('oBalance'), 0.001);
        $this->assertSame([$all, $all], $this->balances($period));
    }
}
