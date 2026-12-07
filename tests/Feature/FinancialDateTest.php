<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Support\FinancialDate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Financial entries take only yesterday or today (App\Support\FinancialDate), checked on the
 * server for every entry point; editing an older entry keeps its own date allowed.
 */
class FinancialDateTest extends TestCase
{
    use DatabaseTransactions;

    private string $today;

    private string $yesterday;

    private string $tooOld;

    private string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->today = FinancialDate::today();
        $this->yesterday = FinancialDate::earliest();
        $this->tooOld = Carbon::parse($this->today)->subDays(2)->toDateString();
        $this->tomorrow = Carbon::parse($this->today)->addDay()->toDateString();
        // Enough cash for the test payments
        Transaction::create(['transaction_to' => 'brs', 'transaction_type' => 'brs', 'transaction_date' => $this->yesterday, 'bank_id' => 0,
            'payee_id' => 0, 'debit' => 100000, 'ledger_flag' => 1, 'description' => 'test float', 'created_by' => auth()->id()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_window_is_yesterday_to_today_in_company_time(): void
    {
        $this->assertTrue(FinancialDate::allows($this->today));
        $this->assertTrue(FinancialDate::allows($this->yesterday));
        $this->assertFalse(FinancialDate::allows($this->tooOld));
        $this->assertFalse(FinancialDate::allows($this->tomorrow));
        $this->assertFalse(FinancialDate::allows('not a date'));
        // An edit keeps its own older date, unchanged only
        $this->assertTrue(FinancialDate::allows('2026-01-05', '2026-01-05'));
        $this->assertFalse(FinancialDate::allows('2026-01-04', '2026-01-05'));
    }

    public function test_the_window_moves_at_the_companys_midnight_not_utcs(): void
    {
        // 23:30 in Karachi on 10 March (18:30 UTC): today = 10 March
        Carbon::setTestNow(Carbon::parse('2031-03-10 23:30:00', FinancialDate::TIMEZONE));
        $this->assertSame('2031-03-10', FinancialDate::today());
        $this->assertSame('2031-03-09', FinancialDate::earliest());

        // 00:30 in Karachi on 11 March = still 10 March in UTC: the company's day has moved on
        Carbon::setTestNow(Carbon::parse('2031-03-11 00:30:00', FinancialDate::TIMEZONE));
        $this->assertSame('2031-03-10', Carbon::now('UTC')->toDateString());
        $this->assertSame('2031-03-11', FinancialDate::today());
        $this->assertFalse(FinancialDate::allows('2031-03-09'));
        $this->assertTrue(FinancialDate::allows('2031-03-10'));
    }

    public function test_payments_expenses_and_vouchers_refuse_older_and_future_dates(): void
    {
        foreach ([$this->tooOld, $this->tomorrow] as $date) {
            $this->post(route('transaction.store'), $this->expense($date))->assertSessionHasErrors('transaction_date');
        }
        $this->post(route('transaction.store'), $this->expense($this->yesterday))->assertSessionHasNoErrors();
        $this->post(route('transaction.store'), $this->expense($this->today))->assertSessionHasNoErrors();
    }

    public function test_an_older_entry_can_be_edited_while_its_date_is_unchanged(): void
    {
        $old = Transaction::create(['transaction_to' => 'expense', 'transaction_type' => 'expense', 'bank_id' => 0, 'payee_id' => $this->expenseHead(),
            'payee_bank_id' => 0, 'credit' => 10, 'debit' => null, 'transaction_date' => '2026-01-05', 'description' => 'old', 'created_by' => auth()->id()]);

        $this->post(route('transaction.update', $old->transaction_id), $this->expense('2026-01-05', 12))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(12, (float) $old->fresh()->credit, 0.001);

        // Moving it to another old date is refused; to today it is fine
        $this->post(route('transaction.update', $old->transaction_id), $this->expense('2026-01-04'))->assertSessionHasErrors('transaction_date');
        $this->post(route('transaction.update', $old->transaction_id), $this->expense($this->today))->assertSessionHasNoErrors();
    }

    public function test_transfers_refuse_older_dates(): void
    {
        $bankId = (int) DB::table('banks')->where('bank_holder', 'admin')->value('bank_id');
        if (! $bankId) {
            $this->markTestSkipped('Needs a company bank account.');
        }
        $this->post(route('transaction.storeTransfer'), ['from_bank_id' => 0, 'to_bank_id' => $bankId, 'amount' => 5, 'transaction_date' => $this->tooOld])
            ->assertSessionHasErrors('transaction_date');
        $this->post(route('transaction.storeTransfer'), ['from_bank_id' => 0, 'to_bank_id' => $bankId, 'amount' => 5, 'transaction_date' => $this->today])
            ->assertSessionHasNoErrors();
    }

    public function test_payroll_payment_date_is_checked(): void
    {
        $employeeId = (int) DB::table('employees')->where('employee_type_id', 39)->value('employee_id');
        $sheet = fn ($date) => [
            'month' => '2031-05', 'total_working_days' => 26, 'overtime_multiplier' => 2, 'late_multiplier' => 1,
            'payment_date' => $date, 'bank_id' => 0, 'employee_ids' => [$employeeId],
            'employees' => [$employeeId => ['actual_working_days' => 26, 'paid_leaves' => 0, 'overtime_hours' => 0, 'late_hours' => 0,
                'temp_advance' => 0, 'fixed_advance' => 0, 'fixed_advance_deduction' => 0]],
        ];
        $this->post(route('payroll.store'), $sheet($this->tooOld))->assertSessionHasErrors('payment_date');
        $this->post(route('payroll.store'), $sheet($this->tomorrow))->assertSessionHasErrors('payment_date');
        $this->post(route('payroll.store'), $sheet($this->today))->assertSessionDoesntHaveErrors('payment_date');
    }

    public function test_asset_entries_are_checked_only_when_they_move_money(): void
    {
        $entry = fn ($date, $money, $type) => [
            'asset_name' => 'ZZ date test', 'transaction_type' => $type, 'transaction_date' => $date, 'amount' => 100,
            'affects_money' => $money ? 1 : 0, 'bank_id' => 0,
        ];
        $this->post(route('asset.store'), $entry($this->tooOld, true, 'purchase'))->assertSessionHasErrors('transaction_date');
        $this->post(route('asset.store'), $entry($this->today, true, 'purchase'))->assertSessionDoesntHaveErrors('transaction_date');
        // An entry that moves no money (e.g. depreciation) may be dated earlier
        $this->post(route('asset.store'), $entry($this->tooOld, false, 'depreciation'))->assertSessionDoesntHaveErrors('transaction_date');
    }

    public function test_forms_carry_the_allowed_range(): void
    {
        $this->get(route('transaction.addExpense'))->assertOk()
            ->assertSee('data-min-date="'.$this->yesterday.'"', false)
            ->assertSee('data-max-date="'.$this->today.'"', false)
            ->assertSee('Yesterday or today only');
    }

    private function expense(string $date, float $amount = 10): array
    {
        return [
            'transaction_to' => 'expense', 'transaction_type' => 'expense', 'expense_type' => 'credit', 'transaction_date' => $date,
            'bank_id' => 0, 'payee_id' => $this->expenseHead(), 'amount' => $amount, 'description' => 'date test',
        ];
    }

    private function expenseHead(): int
    {
        return (int) DB::table('heads')->where('head_type_id', 7)->value('head_id');
    }
}
