<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Support\FinancialDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Cash Balance and Bank Balance show each entry's voucher no and details, as the Transactions page does. */
class BalancePageDetailsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_cash_and_bank_balance_show_voucher_party_and_details(): void
    {
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $employee = DB::table('employees')->first(['employee_id', 'name']);
        $bankId = (int) (app(\App\Repositories\BankRepository::class)->self()->first()->bank_id ?? 0);
        if (! $employee || ! $bankId) {
            $this->markTestSkipped('needs an employee and a bank account');
        }

        foreach ([0 => route('cashBalance'), $bankId => route('transaction.showBBalance', $bankId)] as $account => $page) {
            $payment = Transaction::create([
                'transaction_to' => 'employee', 'transaction_type' => 'wages', 'payee_id' => $employee->employee_id,
                'bank_id' => $account, 'credit' => 123.45, 'transaction_date' => FinancialDate::today(),
                'description' => 'Balance page check', 'created_by' => auth()->id(),
            ]);
            $info = app(\App\Repositories\TransactionRepository::class)->describe([$payment->transaction_id])->first();

            $html = $this->get($page)->assertOk()->assertViewHas('details')->getContent();
            foreach ([voucherNo($payment->transaction_id, $payment->transaction_date), $employee->name, 'Balance page check', e($info->narration)] as $text) {
                $this->assertStringContainsString($text, $html, $page);
            }
        }
    }
}
