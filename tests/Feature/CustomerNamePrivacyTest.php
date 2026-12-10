<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Customer names on the cash / transaction pages: Admin only; everyone else (e.g. the accountant,
 * even with customer access) sees the customer number. User decision 2026-12-10.
 * Uses DatabaseTransactions: nothing is kept in the database.
 */
class CustomerNamePrivacyTest extends TestCase
{
    use DatabaseTransactions;

    private const NAME = 'Zqxprivatename';

    private function accountant(): User
    {
        // Same permissions as the Accountant role: transactions + customer access / show
        $role = Role::create(['name' => 'Test accountant '.uniqid()]);
        $ids = DB::table('permissions')->whereIn('name', [
            'transactions_access', 'transactions_create', 'transactions_show', 'customers_access', 'customers_show',
        ])->pluck('id');
        foreach ($ids as $id) {
            DB::table('permission_role')->insert(['role_id' => $role->id, 'permission_id' => $id]);
        }

        return User::create(['name' => 'Tester', 'email' => uniqid().'@test.local', 'password' => 'secret123', 'role_id' => $role->id]);
    }

    private function admin(): User
    {
        return User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail();
    }

    /** An existing customer payment, its customer renamed to a unique name. */
    private function payment(): object
    {
        $payment = DB::table('transactions')->where('transaction_to', 'customer')->where('transaction_type', 'orderPayment')
            ->where('payee_id', '>', 0)->orderByDesc('transaction_id')->first();
        if (! $payment) {
            $this->markTestSkipped('No customer payment in the test data.');
        }
        DB::table('customers')->where('customer_id', $payment->payee_id)->update(['fname' => self::NAME, 'lname' => 'Lastzq']);
        $payment->customer_no = DB::table('customers')->where('customer_id', $payment->payee_id)->value('customer_no');

        return $payment;
    }

    private function pages(object $payment): array
    {
        return [
            route('oPayment'),
            route('transaction.addOPayment'),
            route('transaction.showOPayment', $payment->transaction_id),
            route('transaction.editOPayment', $payment->transaction_id),
            route('payment.print', $payment->transaction_id),
            route('transaction'),
            route('ajaxOrder', ['customerId' => $payment->payee_id]),
        ];
    }

    public function test_accountant_sees_customer_numbers_not_names(): void
    {
        $payment = $this->payment();
        $user = $this->accountant();

        foreach ($this->pages($payment) as $url) {
            $response = $this->actingAs($user)->get($url);
            if ($response->status() === 403) {
                continue; // a page this role may not open shows nothing at all
            }
            $response->assertOk();
            $this->assertStringNotContainsString(self::NAME, $response->getContent(), "customer name shown on $url");
        }
        $this->actingAs($user)->get(route('transaction.showOPayment', $payment->transaction_id))
            ->assertSee($payment->customer_no);
    }

    public function test_admin_still_sees_customer_names(): void
    {
        $payment = $this->payment();

        $this->actingAs($this->admin())->get(route('transaction.showOPayment', $payment->transaction_id))
            ->assertOk()->assertSee($payment->customer_no.' - '.self::NAME);
        $this->actingAs($this->admin())->get(route('oPayment'))->assertSee(self::NAME);
    }
}
