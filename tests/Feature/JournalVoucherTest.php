<?php

namespace Tests\Feature;

use App\Models\JournalVoucher;
use App\Models\Transaction;
use App\Models\User;
use App\Repositories\TransactionRepository;
use App\Support\FinancialDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Journal voucher (2026-12-18): two or more lines, total debit = total credit, posted to the party
 * ledgers and the Expense page, never to cash or a bank. Rolled back after each test.
 */
class JournalVoucherTest extends TestCase
{
    use DatabaseTransactions;

    private TransactionRepository $transactions;

    private int $vendor;

    private int $contractor;

    private int $employee;

    private int $customer;

    private int $head;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->transactions = app(TransactionRepository::class);
        $this->vendor = (int) DB::table('vendors')->where('vendor_type', '0')->value('vendor_id');
        $this->contractor = (int) DB::table('vendors')->where('vendor_type', '1')->value('vendor_id');
        $this->employee = (int) DB::table('employees')->value('employee_id');
        $this->customer = (int) DB::table('customers')->value('customer_id');
        $this->head = (int) DB::table('heads')->where('head_type_id', 7)->value('head_id');
    }

    private function form(array $lines, array $extra = []): array
    {
        return $extra + ['voucher_date' => FinancialDate::today(), 'description' => 'JV test', 'lines' => $lines];
    }

    private function line(string $account, $debit, $credit, array $extra = []): array
    {
        return $extra + ['account' => $account, 'debit' => $debit, 'credit' => $credit, 'description' => ''];
    }

    private function create(array $lines): JournalVoucher
    {
        $this->post(route('journalVoucher.store'), $this->form($lines))->assertSessionHasNoErrors()->assertSessionMissing('fails')->assertRedirect();

        return JournalVoucher::orderByDesc('journal_voucher_id')->firstOrFail();
    }

    /** An invoice: rent 1,000 owed to a vendor. */
    private function invoice(): array
    {
        $voucher = $this->create([$this->line("expense:{$this->head}", '1000.00', ''), $this->line("vendor:{$this->vendor}", '', '1000.00')]);

        return [$voucher, Transaction::where('journal_voucher_id', $voucher->journal_voucher_id)->where('transaction_to', 'vendor')->firstOrFail()];
    }

    private function vendorBalance(int $id): float
    {
        $rows = $this->transactions->vDetail($id);

        return (float) $rows->sum('debit') - (float) $rows->sum('credit');
    }

    private function employeeBalance(): float
    {
        $rows = $this->transactions->eDetail($this->employee);

        return (float) $rows->sum('debit') - (float) $rows->sum('credit');
    }

    private function customerBalance(): float
    {
        return $this->transactions->customerReceivable($this->transactions->cDetail($this->customer));
    }

    private function expense(): float
    {
        return $this->transactions->expenseTotal(FinancialDate::today(), FinancialDate::today());
    }

    private function money(): array
    {
        return [$this->transactions->cashBalance(), (float) DB::table('transactions')->where('ledger_flag', '!=', 0)->where('transaction_type', '!=', 'generalVoucher')
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->value('net')];
    }

    public function test_every_line_reaches_its_own_ledger_and_no_cash_or_bank(): void
    {
        $before = [$this->vendorBalance($this->vendor), $this->vendorBalance($this->contractor), $this->employeeBalance(), $this->customerBalance(), $this->expense()];
        $money = $this->money();

        $voucher = $this->create([
            $this->line("expense:{$this->head}", '1500.50', ''),
            $this->line("employee:{$this->employee}", '100', ''),
            $this->line("customer:{$this->customer}", '400', '', ['cc_amount' => '1.45']),
            $this->line("vendor:{$this->vendor}", '', '1200.50', ['description' => 'March rent']),
            $this->line("contractor:{$this->contractor}", '', '800'),
        ]);

        $this->assertMatchesRegularExpression('/^JV-\d{4}-\d{3,}$/', $voucher->jv_no);
        $this->assertEquals(2000.50, $voucher->total);
        $this->assertEqualsWithDelta($before[0] + 1200.50, $this->vendorBalance($this->vendor), 0.001, 'we owe the vendor more');
        $this->assertEqualsWithDelta($before[1] + 800, $this->vendorBalance($this->contractor), 0.001, 'we owe the contractor more');
        $this->assertEqualsWithDelta($before[2] - 100, $this->employeeBalance(), 0.001, 'we owe the employee less');
        $this->assertEqualsWithDelta($before[3] + 1.45, $this->customerBalance(), 0.001, 'the customer owes more, in their currency');
        $this->assertEqualsWithDelta($before[4] + 1500.50, $this->expense(), 0.001);
        $this->assertEquals($money, $this->money(), 'cash and banks do not move');

        $id = $voucher->journal_voucher_id;
        foreach ([route('journalVoucher.show', $id), route('journalVoucher.print', $id)] as $url) {
            $this->get($url)->assertOk()->assertSee($voucher->jv_no)->assertSee('March rent')->assertSee('1,200.50')->assertSee('2,000.50')->assertSee('1.45');
        }
        $this->get(route('generalVoucher'))->assertOk()->assertSee($voucher->jv_no);
        $this->get(route('journalVoucher.edit', $id))->assertOk()->assertSee('March rent');
        $this->get(route('transaction.addGeneralVoucher'))->assertOk()->assertSee(route('journalVoucher.store'), false);
        $this->get(route('expense'))->assertOk()->assertSee($voucher->jv_no);
        $this->get(route('vendor.detail', $this->vendor))->assertOk()->assertSee($voucher->jv_no);
        $this->get(route('transaction'))->assertOk()->assertDontSee($voucher->jv_no);
    }

    public function test_the_other_sides_reduce_what_is_owed(): void
    {
        $before = [$this->vendorBalance($this->vendor), $this->customerBalance(), $this->expense()];
        $this->create([
            $this->line("vendor:{$this->vendor}", '700', ''),
            $this->line("customer:{$this->customer}", '', '500', ['cc_amount' => '1.80']),
            $this->line("expense:{$this->head}", '', '200'),
        ]);
        $this->assertEqualsWithDelta($before[0] - 700, $this->vendorBalance($this->vendor), 0.001);
        $this->assertEqualsWithDelta($before[1] - 1.80, $this->customerBalance(), 0.001);
        $this->assertEqualsWithDelta($before[2] - 200, $this->expense(), 0.001);
    }

    public function test_long_vouchers_print_on_a_full_page(): void
    {
        $lines = array_fill(0, 8, $this->line("expense:{$this->head}", '10', ''));
        $lines[] = $this->line("vendor:{$this->vendor}", '', '80');
        $this->get(route('journalVoucher.print', $this->create($lines)->journal_voucher_id))->assertOk()->assertDontSee('class="half-sheet"', false)->assertSee('80.00');
    }

    public function test_unbalanced_or_incomplete_vouchers_are_refused(): void
    {
        $vendor = "vendor:{$this->vendor}";
        $head = "expense:{$this->head}";
        $bad = [
            'debit and credit differ' => [$this->line($head, '100', ''), $this->line($vendor, '', '99.99')],
            'one line' => [$this->line($head, '100', '')],
            'both sides on a line' => [$this->line($head, '100', '100'), $this->line($vendor, '50', '50')],
            'no amount' => [$this->line($head, '', ''), $this->line($vendor, '', '')],
            'cash is not an account' => [$this->line('cash:0', '100', ''), $this->line($vendor, '', '100')],
            'bank is not an account' => [$this->line('bank:1', '100', ''), $this->line($vendor, '', '100')],
            'a contractor is not a vendor' => [$this->line($head, '100', ''), $this->line("vendor:{$this->contractor}", '', '100')],
            'unknown account' => [$this->line($head, '100', ''), $this->line('vendor:99999999', '', '100')],
            'customer amount missing' => [$this->line("customer:{$this->customer}", '100', ''), $this->line($vendor, '', '100')],
            'three decimals' => [$this->line($head, '100.005', ''), $this->line($vendor, '', '100.005')],
            'negative' => [$this->line($head, '-100', ''), $this->line($vendor, '', '-100')],
        ];
        $count = [JournalVoucher::count(), Transaction::count()];
        foreach ($bad as $case => $lines) {
            $response = $this->post(route('journalVoucher.store'), $this->form($lines));
            $this->assertTrue($response->getSession()->has('errors'), $case);
            $this->flushSession();
            $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        }
        $this->post(route('journalVoucher.store'), $this->form([$this->line($head, '1', ''), $this->line($vendor, '', '1')], ['voucher_date' => '2026-01-05']))
            ->assertSessionHasErrors('voucher_date');
        $this->assertSame($count, [JournalVoucher::count(), Transaction::count()]);

        // The old one-line voucher can no longer be created
        $this->post(route('transaction.store'), ['transaction_to' => 'generalVoucher', 'transaction_type' => 'generalVoucher', 'payee_type' => 'vendor', 'payee_id' => $this->vendor,
            'bank_id' => 0, 'payee_bank_id' => 0, 'voucher_type' => 'debit', 'amount' => 5, 'transaction_date' => FinancialDate::today()])->assertSessionHasErrors('transaction_to');
    }

    public function test_paying_the_vendor_moves_cash_without_counting_the_expense_again(): void
    {
        [$voucher, $line] = $this->invoice();
        DB::table('transactions')->insert(['transaction_to' => 'brs', 'transaction_type' => 'brs', 'bank_id' => 0, 'payee_bank_id' => 0, 'debit' => 100000000,
            'transaction_date' => FinancialDate::today(), 'created_by' => 1]); // enough cash
        [$cash, $owed, $expense] = [$this->transactions->cashBalance(), $this->vendorBalance($this->vendor), $this->expense()];

        $option = collect($this->getJson(route('ajaxPurchase', ['vendorId' => $this->vendor]))->json('vouchers'))->firstWhere('value', 'jv:'.$line->transaction_id);
        $this->assertStringContainsString($voucher->jv_no, $option['label']);
        $this->assertEquals(1000, $option['outstanding']);

        $pay = fn ($amount) => $this->post(route('transaction.store'), ['transaction_to' => 'vendor', 'transaction_type' => 'payment', 'payee_id' => $this->vendor,
            'order_id' => 'jv:'.$line->transaction_id, 'bank_id' => 0, 'payee_bank_id' => 0, 'debit' => $amount, 'transaction_date' => FinancialDate::today()]);
        $pay(1000.5)->assertSessionHas('fails');
        $pay(600)->assertSessionHasNoErrors()->assertSessionMissing('fails');

        $this->assertEqualsWithDelta($cash - 600, $this->transactions->cashBalance(), 0.001);
        $this->assertEqualsWithDelta($owed - 600, $this->vendorBalance($this->vendor), 0.001);
        $this->assertEqualsWithDelta($expense, $this->expense(), 0.001, 'the expense was counted on the voucher date');

        // The paid line is locked: not removable, not below 600, not another vendor; the rest may change
        $expenseLine = Transaction::where('journal_voucher_id', $voucher->journal_voucher_id)->where('transaction_to', 'expense')->firstOrFail();
        $url = route('journalVoucher.update', $voucher->journal_voucher_id);
        $expenseRow = fn ($amount) => $this->line("expense:{$this->head}", $amount, '', ['transaction_id' => $expenseLine->transaction_id]);
        $paidRow = fn ($account, $debit, $credit) => $this->line($account, $debit, $credit, ['transaction_id' => $line->transaction_id]);
        $this->post($url, $this->form([$expenseRow('500'), $paidRow("vendor:{$this->vendor}", '', '500')]))->assertSessionHas('fails');
        $this->post($url, $this->form([$expenseRow('1000'), $paidRow("contractor:{$this->contractor}", '', '1000')]))->assertSessionHas('fails');
        $this->post($url, $this->form([$expenseRow('1000'), $this->line("vendor:{$this->vendor}", '', '1000')]))->assertSessionHas('fails');
        $this->assertEquals(1000, $line->fresh()->debit);
        $this->post($url, $this->form([$expenseRow('600'), $paidRow("vendor:{$this->vendor}", '', '600')]))->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->assertEquals(600, $line->fresh()->debit);
        $this->assertEquals(600, $voucher->fresh()->total);

        $this->getJson(route('journalVoucher.deleteCheck', $voucher->journal_voucher_id))->assertOk()->assertSee('delete those payments first');
        $this->delete(route('journalVoucher.destroy', $voucher->journal_voucher_id), ['confirmed' => 1])->assertSessionHas('fails');
        $this->assertNotNull($voucher->fresh());
    }

    public function test_edit_keeps_line_ids_and_adds_and_removes_lines(): void
    {
        [$voucher, $line] = $this->invoice();
        $id = $voucher->journal_voucher_id;
        $this->post(route('journalVoucher.update', $id), $this->form([
            $this->line("vendor:{$this->vendor}", '', '1200', ['transaction_id' => $line->transaction_id]),
            $this->line("employee:{$this->employee}", '1200', ''),
        ], ['description' => 'changed']))->assertSessionHasNoErrors()->assertRedirect(route('journalVoucher.show', $id));

        $rows = Transaction::where('journal_voucher_id', $id)->get();
        $this->assertEqualsCanonicalizing(['vendor', 'employee'], $rows->pluck('transaction_to')->all());
        $this->assertEquals(1200, $line->fresh()->debit);
        $this->assertSame([$voucher->jv_no, 'changed'], [$voucher->fresh()->jv_no, $voucher->fresh()->description]);
    }

    public function test_a_line_is_only_handled_on_its_voucher(): void
    {
        [$voucher, $line] = $this->invoice();
        $id = $voucher->journal_voucher_id;
        foreach (['showVPayment' => 'show', 'showGeneralVoucher' => 'show', 'editVPayment' => 'edit', 'editGeneralVoucher' => 'edit'] as $page => $target) {
            $this->get(route('transaction.'.$page, $line->transaction_id))->assertRedirect(route('journalVoucher.'.$target, $id));
        }
        $this->get(route('payment.print', $line->transaction_id))->assertRedirect(route('journalVoucher.print', $id));
        $this->post(route('transaction.update', $line->transaction_id), ['transaction_to' => 'vendor', 'transaction_type' => 'payment', 'payee_id' => $this->vendor,
            'bank_id' => 0, 'payee_bank_id' => 0, 'debit' => 1, 'transaction_date' => FinancialDate::today()]);
        $this->assertSame('generalVoucher', $line->fresh()->transaction_type);
        $this->delete(route('transaction.destroy', $line->transaction_id), ['confirmed' => 1])->assertSessionHas('fails');
        $this->assertNotNull($line->fresh());
    }

    public function test_delete_removes_the_lines_and_restores_every_balance(): void
    {
        $before = [$this->vendorBalance($this->vendor), $this->expense()];
        [$voucher] = $this->invoice();
        $this->delete(route('journalVoucher.destroy', $voucher->journal_voucher_id), ['confirmed' => 1])->assertRedirect(route('generalVoucher'))->assertSessionHas('success');
        $this->assertSame(0, Transaction::where('journal_voucher_id', $voucher->journal_voucher_id)->count());
        $this->assertEqualsWithDelta($before[0], $this->vendorBalance($this->vendor), 0.001);
        $this->assertEqualsWithDelta($before[1], $this->expense(), 0.001);
    }
}
