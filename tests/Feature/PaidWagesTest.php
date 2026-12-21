<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Repositories\TransactionRepository;
use App\Support\DocumentNumbers;
use App\Support\FinancialDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Wage payments carry their own slip number (WS-YYMM-NNN) and are listed on HR / Payroll > Paid Wages. */
class PaidWagesTest extends TestCase
{
    use DatabaseTransactions;

    private int $employeeId;

    private int $contractorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->employeeId = (int) DB::table('employees')->value('employee_id');
        $this->contractorId = (int) DB::table('vendors')->where('vendor_type', '1')->value('vendor_id');
        if (! $this->employeeId || ! $this->contractorId) {
            $this->markTestSkipped('needs an employee and a contractor');
        }
        // Money to pay from
        Transaction::create(['transaction_to' => 'brs', 'transaction_type' => 'brs', 'bank_id' => 0, 'debit' => 90000000,
            'transaction_date' => FinancialDate::today(), 'created_by' => auth()->id()]);
    }

    private function pay(string $to, array $data = []): Transaction
    {
        $amount = $to === 'employee' ? ['credit' => 1234.5] : ['debit' => 1234.5];
        $this->post(route('transaction.store'), $data + $amount + [
            'transaction_to' => $to, 'transaction_type' => 'wages', 'transaction_date' => FinancialDate::today(),
            'bank_id' => 0, 'payee_id' => $to === 'employee' ? $this->employeeId : $this->contractorId,
        ])->assertSessionHasNoErrors()->assertSessionMissing('fails');

        return Transaction::orderByDesc('transaction_id')->firstOrFail();
    }

    private function sequence(Transaction $payment): int
    {
        $this->assertMatchesRegularExpression('/^WS-'.DocumentNumbers::now()->format('ym').'-\d{3,}$/', (string) $payment->wage_slip_no);

        return (int) substr($payment->wage_slip_no, 8);
    }

    public function test_only_wage_payments_get_the_next_slip_number_and_the_form_cannot_set_it(): void
    {
        $first = $this->pay('employee', ['wage_slip_no' => 'WS-FAKE']);
        $second = $this->pay('contractor');
        $this->assertSame($this->sequence($first) + 1, $this->sequence($second));
        $this->assertNull($this->pay('employee', ['transaction_type' => 'payment'])->wage_slip_no);
    }

    public function test_edits_keep_the_number_and_a_payment_changed_to_wages_gets_one(): void
    {
        $edit = fn (Transaction $payment, array $data) => $this->post(route('transaction.update', $payment->transaction_id), $data + [
            'transaction_to' => 'employee', 'transaction_type' => 'wages', 'transaction_date' => FinancialDate::today(),
            'bank_id' => 0, 'payee_id' => $this->employeeId, 'credit' => 500, 'wage_slip_no' => 'WS-FAKE',
        ])->assertSessionHasNoErrors()->assertSessionMissing('fails');

        $wages = $this->pay('employee');
        $edit($wages, []);
        $this->assertSame($wages->wage_slip_no, $wages->fresh()->wage_slip_no);
        $this->assertEquals(500, $wages->fresh()->credit);

        $payment = $this->pay('employee', ['transaction_type' => 'payment']);
        $edit($payment, []);
        $this->assertSame($this->sequence($wages) + 1, $this->sequence($payment->fresh()));

        // No longer wages: not a wage slip any more, on the list or anywhere else
        $edit($payment, ['transaction_type' => 'payment']);
        $this->assertNull(wageSlipNo($payment->fresh()));
        $this->get(route('paidWages', ['slip_no' => $payment->fresh()->wage_slip_no]))->assertOk()->assertSee('No wage payments match');
    }

    public function test_the_number_is_shown_everywhere_the_payment_is(): void
    {
        $employee = $this->pay('employee');
        $contractor = $this->pay('contractor');
        foreach ([
            [$employee, [route('transaction.showEPayment', $employee->transaction_id), route('ePayment'),
                route('employee.detail', $this->employeeId), route('employee.ledger.print', $this->employeeId)]],
            [$contractor, [route('transaction.showCPayment', $contractor->transaction_id), route('cPayment'),
                route('vendor.detail', $this->contractorId), route('vendor.ledger.print', $this->contractorId)]],
        ] as [$payment, $pages]) {
            foreach (array_merge($pages, [route('transaction'), route('cashBalance'), route('paidWages')]) as $page) {
                $this->assertStringContainsString($payment->wage_slip_no, $this->get($page)->assertOk()->getContent(), $page);
            }
            $this->get(route('payment.print', $payment->transaction_id))->assertOk()->assertSee('Wage Payment Slip')->assertSee($payment->wage_slip_no);
        }
        // Other payments keep the Payment Voucher
        $other = $this->pay('employee', ['transaction_type' => 'payment']);
        $this->get(route('payment.print', $other->transaction_id))->assertOk()->assertSee('Payment Voucher')->assertDontSee('Wage Payment Slip');
    }

    public function test_the_page_filters_pages_and_totals_in_the_database(): void
    {
        $row = ['transaction_type' => 'wages', 'bank_id' => 0, 'created_by' => auth()->id(), 'credit' => 10.25];
        $repository = app(TransactionRepository::class);
        for ($i = 0; $i < 27; $i++) {
            $repository->store(['transaction_to' => 'employee', 'payee_id' => $this->employeeId, 'transaction_date' => '2031-05-10'] + $row);
        }
        $repository->store(['transaction_to' => 'contractor', 'payee_id' => $this->contractorId, 'transaction_date' => '2031-05-11'] + $row);
        $range = ['dfrom' => '2031-05-01', 'dto' => '2031-05-31'];

        $page = $this->get(route('paidWages', $range))->assertOk()->assertSee('287.00');
        $this->assertCount(25, $page->viewData('payments'));
        $this->assertSame(28, $page->viewData('payments')->total());
        $this->assertCount(3, $this->get(route('paidWages', $range + ['page' => 2]))->assertOk()->viewData('payments'));
        foreach (['contractor' => 1, 'employee' => 27, "contractor-{$this->contractorId}" => 1, "employee-{$this->employeeId}" => 27, 'employee-999999999' => 0] as $person => $count) {
            $this->assertSame($count, $this->get(route('paidWages', $range + ['person' => $person]))->assertOk()->viewData('payments')->total(), $person);
        }
        $this->assertSame(0, $repository->paidWages(['slip_no' => '%'])->total(), 'wildcards are searched as text');
        $this->get(route('paidWages', ['dfrom' => 'x']))->assertSessionHasErrors('dfrom');
    }

    public function test_older_payments_are_numbered_in_the_month_they_were_paid(): void
    {
        $old = fn (string $date) => Transaction::create(['transaction_to' => 'employee', 'transaction_type' => 'wages', 'payee_id' => $this->employeeId,
            'bank_id' => 0, 'credit' => 5, 'transaction_date' => $date, 'created_by' => auth()->id()]);
        [$later, $earlier, $next] = [$old('2031-05-20'), $old('2031-05-02'), $old('2031-06-01')];

        $this->artisan('wages:number-slips', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($later->fresh()->wage_slip_no);
        $this->artisan('wages:number-slips')->assertSuccessful();
        $this->assertSame(['WS-3105-002', 'WS-3105-001', 'WS-3106-001'], [$later->fresh()->wage_slip_no, $earlier->fresh()->wage_slip_no, $next->fresh()->wage_slip_no]);
        $this->artisan('wages:number-slips')->assertSuccessful();
        $this->assertSame('WS-3105-002', $later->fresh()->wage_slip_no);
    }

    public function test_needs_the_transactions_permission(): void
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'ZZ no access']);
        $user = User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail()->replicate();
        $user->forceFill(['email' => uniqid('zz').'@example.test', 'role_id' => $roleId])->save();
        $this->actingAs($user)->get(route('paidWages'))->assertForbidden();
    }
}
