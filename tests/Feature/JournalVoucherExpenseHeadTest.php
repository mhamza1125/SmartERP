<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Support\FinancialDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One-line journal vouchers saved before 2026-12-18 (new ones: JournalVoucherTest) can still be
 * opened and edited, with their optional Expense Head. Rolled back after each test.
 */
class JournalVoucherExpenseHeadTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
    }

    private function vendor(): int
    {
        return (int) DB::table('vendors')->where('vendor_type', '0')->value('vendor_id');
    }

    /** A voucher as the old form stored it. */
    private function voucher(?int $head): Transaction
    {
        return Transaction::create(['transaction_to' => 'vendor', 'transaction_type' => 'generalVoucher', 'payee_id' => $this->vendor(), 'bank_id' => 0, 'payee_bank_id' => 0,
            'credit' => 1234.5, 'ledger_flag' => 1, 'expense_head_id' => $head, 'transaction_date' => FinancialDate::today(), 'description' => 'JV expense head test', 'created_by' => auth()->id()]);
    }

    private function form(array $extra = []): array
    {
        return $extra + ['transaction_to' => 'generalVoucher', 'transaction_type' => 'generalVoucher', 'payee_bank_id' => 0, 'bank_id' => 0, 'payee_type' => 'vendor',
            'payee_id' => $this->vendor(), 'transaction_date' => FinancialDate::today(), 'voucher_type' => 'debit', 'amount' => 1234.5, 'description' => 'JV expense head test'];
    }

    public function test_expense_head_is_shown_and_can_be_changed_and_cleared(): void
    {
        [$first, $second] = DB::table('heads')->where('head_type_id', 7)->orderBy('head_id')->limit(2)->pluck('head_id')->all();
        $voucher = $this->voucher($first);
        $name = DB::table('heads')->where('head_id', $first)->value('name');
        $this->get(route('transaction.showGeneralVoucher', $voucher->transaction_id))->assertOk()->assertSee('Expense Head:')->assertSee($name);
        $this->get(route('generalVoucher'))->assertOk()->assertSee($name);
        $this->get(route('transaction.editGeneralVoucher', $voucher->transaction_id))->assertOk()->assertSee('name="expense_head_id"', false);

        $this->post(route('transaction.update', $voucher->transaction_id), $this->form(['expense_head_id' => $second]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame((int) $second, (int) $voucher->fresh()->expense_head_id);
        $this->assertEquals(1234.5, (float) $voucher->fresh()->credit);

        $this->post(route('transaction.update', $voucher->transaction_id), $this->form(['expense_head_id' => '']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($voucher->fresh()->expense_head_id);
    }

    public function test_only_expense_heads_are_accepted_and_it_stays_a_voucher(): void
    {
        $voucher = $this->voucher(null);
        $notExpense = DB::table('heads')->where('head_type_id', '!=', 7)->value('head_id');
        $this->post(route('transaction.update', $voucher->transaction_id), $this->form(['expense_head_id' => $notExpense]))->assertSessionHasErrors('expense_head_id');
        $this->post(route('transaction.update', $voucher->transaction_id), $this->form(['transaction_to' => 'vendor', 'transaction_type' => 'payment']))->assertSessionHasErrors('transaction_to');
        $this->assertSame('generalVoucher', $voucher->fresh()->transaction_type);
    }
}
