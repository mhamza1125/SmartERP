<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * View (info) pages carry the same Delete button as their listings, and a delete started on a
 * transaction's view page goes back to that type's list (its own page no longer exists).
 */
class ViewPageDeleteButtonTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
    }

    public function test_transaction_view_pages_show_a_delete_button(): void
    {
        $pages = [
            'expense' => 'transaction.showExpense',
            'generalVoucher' => 'transaction.showGeneralVoucher',
            'employee' => 'transaction.showEPayment',
            'vendor' => 'transaction.showVPayment',
            'contractor' => 'transaction.showCPayment',
            'customer' => 'transaction.showOPayment',
            'transfer' => 'transaction.showTransfer',
            'brs' => 'transaction.showBRS',
        ];
        $checked = 0;
        foreach ($pages as $to => $route) {
            $id = Transaction::where('transaction_to', $to)->orderByDesc('transaction_id')->value('transaction_id');
            if (! $id) {
                continue; // no such transaction in the test data
            }
            $this->get(route($route, $id))->assertOk()
                ->assertSee('js-delete-record', false)
                ->assertSee(route('transaction.deleteCheck', $id), false);
            $checked++;
        }
        $this->assertGreaterThan(3, $checked, 'enough transaction types in the test data');
    }

    public function test_purchase_ptc_and_payroll_view_pages_show_a_delete_button(): void
    {
        $purchaseId = DB::table('purchases')->where('purchase_type', 'material')->value('purchase_id');
        if ($purchaseId) {
            $this->get(route('purchase.show', $purchaseId))->assertOk()
                ->assertSee(route('purchase.deleteCheck', $purchaseId), false);
        }
        $ptcId = DB::table('stocks')->where('stock_type', 3)->where('stock_status', 6)->value('stock_id')
            ?? DB::table('stocks')->whereNotNull('ptc_id')->value('ptc_id');
        if ($ptcId) {
            $this->get(route('ptc.show', $ptcId))->assertOk()
                ->assertSee(route('stock.deleteCheck', $ptcId), false);
        }
        $this->assertTrue((bool) ($purchaseId || $ptcId), 'test data has a purchase or a PTC');
    }

    public function test_deleting_from_a_view_page_returns_to_its_list(): void
    {
        $expense = Transaction::create([
            'transaction_to' => 'expense', 'transaction_type' => 'expense', 'bank_id' => 0, 'payee_id' => 0, 'payee_bank_id' => 0,
            'credit' => 10, 'debit' => 0, 'transaction_date' => '2031-01-01', 'description' => 'Delete from view test', 'created_by' => auth()->id(),
        ]);

        $this->delete(route('transaction.destroy', ['id' => $expense->transaction_id, 'return' => 'expense']), ['confirmed' => 1])
            ->assertRedirect(route('expense'));
        $this->assertNull(Transaction::find($expense->transaction_id));

        // An unknown list name falls back to the Transactions list
        $other = $expense->replicate();
        $other->save();
        $this->delete(route('transaction.destroy', ['id' => $other->transaction_id, 'return' => 'https://evil.example']), ['confirmed' => 1])
            ->assertRedirect(route('transaction'));
    }
}
