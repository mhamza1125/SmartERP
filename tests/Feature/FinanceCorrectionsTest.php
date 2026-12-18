<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Repositories\TransactionRepository;
use App\Support\FinancialDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Finance corrections of 2026-12-18: one test per fix. Rolled back after each test. */
class FinanceCorrectionsTest extends TestCase
{
    use DatabaseTransactions;

    private TransactionRepository $transactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->transactions = app(TransactionRepository::class);
    }

    private function entry(array $data): Transaction
    {
        return Transaction::create($data + ['transaction_to' => 'expense', 'transaction_type' => 'deliveryExpense', 'bank_id' => 0, 'payee_bank_id' => 0,
            'payee_id' => $this->expenseHead(), 'transaction_date' => FinancialDate::today(), 'created_by' => auth()->id()]);
    }

    private function expenseHead(): int
    {
        return (int) DB::table('heads')->where('head_type_id', 7)->value('head_id');
    }

    /** Delivery with an order line: delivery, customer, stock line, price. */
    private function delivery(): object
    {
        $delivery = DB::table('deliveries')
            ->join('stocks', 'stocks.stock_id', '=', 'deliveries.stock_id')
            ->join('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->join('stock_items', 'stock_items.stock_id', '=', 'stocks.stock_id')
            ->join('order_items', fn ($join) => $join->on('order_items.order_id', '=', DB::raw('COALESCE(stock_items.order_id, stocks.order_id)'))
                ->on('order_items.product_type_id', '=', 'stock_items.product_type_id'))
            ->where('stocks.stock_status', 3)->where('order_items.price', '>', 0)->where('stock_items.quantity', '>=', 2)
            ->first(['deliveries.delivery_id', 'orders.customer_id', 'stock_items.stock_item_id', 'order_items.price']);
        $this->assertNotNull($delivery, 'test data has a delivery');

        return $delivery;
    }

    public function test_editing_a_delivery_never_touches_other_entries_with_the_same_number(): void
    {
        $id = $this->delivery()->delivery_id;
        DB::table('transactions')->where('order_id', $id)->where('transaction_type', 'deliveryExpense')->delete();
        $vendor = (int) DB::table('vendors')->where('vendor_type', '0')->value('vendor_id');
        $payment = $this->entry(['transaction_to' => 'vendor', 'transaction_type' => 'payment', 'payee_id' => $vendor, 'order_id' => $id, 'credit' => 900]);
        $receipt = $this->entry(['transaction_to' => 'customer', 'transaction_type' => 'orderPayment', 'payee_id' => 1, 'order_id' => $id, 'debit' => 800]);
        $charges = $this->entry(['transaction_to' => 'bankCharges', 'transaction_type' => 'bankCharges', 'order_id' => $id, 'credit' => 7]);
        $kept = $this->entry(['order_id' => $id, 'credit' => 100]);
        $old = $this->entry(['order_id' => $id, 'debit' => 30]);
        $removed = $this->entry(['order_id' => $id, 'credit' => 50]);
        $this->assertEqualsCanonicalizing([$kept->transaction_id, $old->transaction_id, $removed->transaction_id],
            $this->transactions->delivery($id)->pluck('transaction_id')->all(), 'only the delivery\'s own expenses are listed');

        $this->transactions->updateDE($id, [
            'stock_date' => FinancialDate::today(),
            // the last line posts the id of another document's entry: it must be added, not overwrite it
            'transaction_id' => [$kept->transaction_id, $old->transaction_id, $payment->transaction_id],
            'payee_id' => array_fill(0, 3, $this->expenseHead()), 'bank_id' => [0, 0, 0],
            'debit' => ['120', '35', '60'], 'remarks' => ['a', 'b', 'c'],
        ]);

        $this->assertEquals([900, null, 'vendor'], [$payment->fresh()->credit, $payment->fresh()->debit, $payment->fresh()->transaction_to]);
        $this->assertEquals(800, $receipt->fresh()->debit);
        $this->assertEquals(7, $charges->fresh()->credit);
        $this->assertNull($removed->fresh(), 'the line taken off the form is removed');
        $this->assertEquals([null, 120], [$kept->fresh()->debit, $kept->fresh()->credit], 'money out');
        $this->assertEquals([35, null], [$old->fresh()->debit, $old->fresh()->credit], 'an old entry keeps its side until all are corrected');
        $this->assertEquals(3, $this->transactions->delivery($id)->count());

        // Without any expense on the form, still only the delivery's own entries go
        $this->transactions->updateDE($id, ['stock_date' => FinancialDate::today()]);
        $this->assertCount(0, $this->transactions->delivery($id));
        $this->assertNotNull($payment->fresh());
        $this->assertNotNull($receipt->fresh());
        $this->assertNotNull($charges->fresh());
    }

    public function test_a_delivery_expense_reduces_cash_and_counts_as_an_expense(): void
    {
        $id = $this->delivery()->delivery_id;
        $today = FinancialDate::today();
        $cash = $this->transactions->cashBalance();
        $expense = $this->transactions->expenseTotal($today, $today);
        $dashboard = fn () => (float) $this->get('/dashboard')->assertOk()->viewData('expenseThisMonth');
        $card = $dashboard();

        $row = $this->entry(['order_id' => $id, 'credit' => 40.5]);
        $this->entry(['transaction_to' => 'bankCharges', 'transaction_type' => 'bankCharges', 'order_id' => 0, 'credit' => 9.5]);
        $this->entry(['transaction_type' => 'expense', 'debit' => 10]); // reversal

        $this->assertEqualsWithDelta($cash - 40, $this->transactions->cashBalance(), 0.001);
        $this->assertEqualsWithDelta($expense + 40, $this->transactions->expenseTotal($today, $today), 0.001);
        $this->assertEqualsWithDelta($card + 40, $dashboard(), 0.001);

        // It is changed on its delivery, not as a plain expense
        $this->get(route('transaction.editExpense', $row->transaction_id))->assertRedirect(route('delivery.edit', $id));
        $this->post(route('transaction.update', $row->transaction_id), ['transaction_to' => 'expense', 'transaction_type' => 'expense', 'bank_id' => 0,
            'payee_bank_id' => 0, 'payee_id' => $this->expenseHead(), 'amount' => 1, 'transaction_date' => $today]);
        $this->assertSame('deliveryExpense', $row->fresh()->transaction_type);
        $this->assertEquals(40.5, $row->fresh()->credit);
    }

    public function test_bank_opening_balance_increases_the_bank_balance(): void
    {
        $no = 'ZZ-'.uniqid();
        $this->post(route('bank.store'), ['bank_holder' => 'admin', 'banker_id' => 0, 'account_title' => 'ZZ Test', 'account' => $no,
            'head_id' => DB::table('heads')->where('head_type_id', 6)->value('head_id'), 'credit' => '1500.75'])->assertSessionHasNoErrors();
        $bankId = (int) DB::table('banks')->where('account', $no)->value('bank_id');
        $this->assertEqualsWithDelta(1500.75, $this->transactions->accountBalance($bankId), 0.001);

        // The edit page shows it as an increase, so saving it unchanged keeps the balance
        $opening = Transaction::where('bank_id', $bankId)->firstOrFail();
        $this->get(route('transaction.editBRS', $opening->transaction_id))->assertOk()
            ->assertSee('<option value="1" selected>Increase</option>', false)->assertDontSee('<option value="2" selected>', false);
        $this->post(route('transaction.update', $opening->transaction_id), ['transaction_to' => 'admin', 'transaction_type' => 'openingBalance', 'payee_bank_id' => 0,
            'bank_id' => $bankId, 'debit' => '1500.75', 'brs_type' => 1, 'transaction_date' => $opening->transaction_date])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1500.75, $this->transactions->accountBalance($bankId), 0.001);
    }

    public function test_a_delivery_return_reduces_what_the_customer_owes(): void
    {
        $delivery = $this->delivery();
        $receivable = fn () => $this->transactions->customerReceivable($this->transactions->cDetail($delivery->customer_id));
        $before = $receivable();
        $opening = $this->transactions->cDetailFilter($delivery->customer_id, FinancialDate::today(), FinancialDate::today());

        $returnId = DB::table('delivery_returns')->insertGetId(['return_no' => 'DR-ZZ-1', 'delivery_id' => $delivery->delivery_id, 'return_date' => FinancialDate::today(),
            'return_reason' => 'test', 'created_by' => auth()->id(), 'created_at' => now()]);
        DB::table('delivery_return_items')->insert(['delivery_return_id' => $returnId, 'stock_item_id' => $delivery->stock_item_id, 'quantity' => 1.5, 'created_by' => auth()->id()]);
        $credit = round(1.5 * $delivery->price, 2);

        $this->assertEqualsWithDelta($before - $credit, $receivable(), 0.011);
        $filtered = $this->transactions->cDetailFilter($delivery->customer_id, FinancialDate::today(), FinancialDate::today());
        $this->assertEqualsWithDelta($opening['opening_balance'], $filtered['opening_balance'], 0.001);
        $this->assertEqualsWithDelta($opening['closing_balance'] + $credit, $filtered['closing_balance'], 0.011);

        // Screen, print and the payment form agree, filtered or not
        $range = ['dfrom' => FinancialDate::today(), 'dto' => FinancialDate::today()];
        foreach ([[], $range] as $query) {
            $page = $this->get(route('customer.detail', [$delivery->customer_id] + $query))->assertOk()->assertSee('DR-ZZ-1')->assertSee(route('delivery-return.show', $returnId), false);
            $this->assertEqualsWithDelta($receivable(), $page->viewData('balance'), 0.011);
            $print = $this->get(route('customer.ledger.print', [$delivery->customer_id] + $query))->assertOk()->assertSee('DR-ZZ-1');
            $this->assertEqualsWithDelta($receivable(), $print->viewData('balance'), 0.011);
        }
        $this->assertEqualsWithDelta($receivable(), $this->getJson(route('ajaxBalance', ['table' => 'customer', 'tableId' => $delivery->customer_id]))->json('balance'), 0.011);
    }

    public function test_more_than_was_delivered_cannot_be_returned(): void
    {
        $delivery = $this->delivery();
        $form = fn ($line, $quantity) => ['return_no' => 'x', 'delivery_id' => $delivery->delivery_id, 'return_date' => FinancialDate::today(), 'return_reason' => 'test',
            'stock_item_id' => [$line], 'return_quantity' => [$quantity], 'reason' => ['']];
        $this->post(route('delivery-return.store'), $form($delivery->stock_item_id, 99999999))->assertSessionHasErrors('return_quantity');
        $other = DB::table('stock_items')->where('stock_id', '!=', DB::table('deliveries')->where('delivery_id', $delivery->delivery_id)->value('stock_id'))->value('stock_item_id');
        $this->post(route('delivery-return.store'), $form($other, 1))->assertSessionHasErrors('stock_item_id');
    }

    public function test_filtered_contractor_ledger_opens_with_the_earlier_wages(): void
    {
        $contractor = (int) DB::table('vendors')->where('vendor_type', '1')->value('vendor_id');
        $line = DB::table('product_types')->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads', 'heads.head_id', '=', 'product_types.size_id')->first(['product_types.product_type_id', 'product_types.size_id']);
        $open = fn () => $this->get(route('vendor.detail', [$contractor, 'dfrom' => '2031-01-01', 'dto' => '2031-01-31']))->assertOk();
        $before = $open()->viewData('balance');
        $stockId = DB::table('stocks')->insertGetId(['stock_no' => 'ZZW-'.uniqid(), 'table_name' => 'vendor', 'employee_id' => $contractor,
            'stock_type' => 1, 'stock_status' => 1, 'stock_date' => '2026-02-01', 'order_id' => 0, 'created_by' => 1, 'created_at' => now()]);
        DB::table('stock_items')->insert(['stock_id' => $stockId, 'product_type_id' => $line->product_type_id, 'material_id' => 0, 'quantity' => 10,
            'stage_id' => $line->size_id, 'work_logs' => '1|2', 'work_wages' => '10|2.5', 'created_by' => 1]);

        $page = $open();
        $this->assertEqualsWithDelta($before + 125, $page->viewData('balance'), 0.001);
        $this->assertEqualsWithDelta($this->get(route('vendor.detail', $contractor))->viewData('balance'), $page->viewData('balance'), 0.001, 'same balance as the full ledger');
        $print = $this->get(route('vendor.ledger.print', [$contractor, 'dfrom' => '2031-01-01', 'dto' => '2031-01-31']))->assertOk();
        $this->assertEqualsWithDelta($page->viewData('balance'), $print->viewData('balance'), 0.001);
    }

    public function test_voucher_numbers_keep_the_year_of_the_entry(): void
    {
        $row = $this->entry(['transaction_type' => 'expense', 'credit' => 5, 'transaction_date' => '2024-03-05']);
        $number = 'SLE-2024-'.str_pad((string) $row->transaction_id, 4, '0', STR_PAD_LEFT);
        $this->assertSame($number, voucherNo($row->transaction_id, $row->transaction_date));
        $this->get(route('transaction.showExpense', $row->transaction_id))->assertOk()->assertSee($number);
        $this->get(route('expense.print', $row->transaction_id))->assertOk()->assertSee($number);
    }

    public function test_a_customer_voucher_prints_its_amount(): void
    {
        $customer = (int) DB::table('customers')->value('customer_id');
        $voucher = $this->entry(['transaction_to' => 'customer', 'transaction_type' => 'generalVoucher', 'payee_id' => $customer,
            'cc_amount' => 4321.5, 'debit' => 0, 'credit' => null, 'ledger_flag' => 0, 'description' => 'old voucher']);
        $this->get(route('payment.print', $voucher->transaction_id))->assertOk()->assertSee('4,321.50')->assertSee('Journal Adjustment');
        $this->get(route('generalVoucher'))->assertOk()->assertSee('4,321.50');
        $this->get(route('transaction.showGeneralVoucher', $voucher->transaction_id))->assertOk()->assertDontSee('Cash Payment');
    }

    public function test_edit_forms_are_checked_like_the_add_forms(): void
    {
        $cases = [
            ['bank.update', DB::table('banks')->value('bank_id'), 'account_title'],
            ['category.update', DB::table('categories')->value('category_id'), 'name'],
            ['customer.update', DB::table('customers')->value('customer_id'), 'fname'],
            ['vendor.update', DB::table('vendors')->value('vendor_id'), 'fname'],
            ['machine.update', DB::table('machines')->value('machine_id'), 'machine_type_id'],
            ['employee.update', DB::table('employees')->value('employee_id'), 'name'],
            ['igroup.update', DB::table('igroups')->value('igroup_id'), 'igroup_date'],
            ['productMaterial.update', DB::table('product_types')->value('product_type_id'), 'quantity'],
        ];
        $checked = 0;
        foreach ($cases as [$route, $id, $field]) {
            if ($id) {
                $this->post(route($route, $id), ['x' => 1])->assertSessionHasErrors($field);
                $checked++;
            }
        }
        $this->assertGreaterThan(5, $checked);
    }

    public function test_contractor_edit_form_shows_and_keeps_the_opening_balance(): void
    {
        $contractor = DB::table('vendors')->where('vendor_type', '1')->first();
        DB::table('transactions')->where('payee_id', $contractor->vendor_id)->whereIn('transaction_to', ['vendor', 'contractor'])->where('transaction_type', 'openingBalance')->delete();
        $this->entry(['transaction_to' => 'vendor', 'transaction_type' => 'openingBalance', 'payee_id' => $contractor->vendor_id, 'credit' => null, 'debit' => 777.25]);
        $this->get(route('vendor.edit2', $contractor->vendor_id))->assertOk()->assertSee('777.25');
        $this->post(route('vendor.update', $contractor->vendor_id), ['vendor_type' => 1, 'vendor_type_id' => 0, 'vendor_no' => $contractor->vendor_no,
            'city_id' => $contractor->city_id, 'name' => 'ZZ Name', 'fname' => $contractor->fname ?: 'F', 'phone1' => '1', 'address' => 'A',
            'credit' => '777.25', 'balance_type' => 'debit'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(777.25, $this->transactions->getOB($contractor->vendor_id, 'vendor')->debit);
        $this->assertSame('ZZ Name', DB::table('vendors')->where('vendor_id', $contractor->vendor_id)->value('name'));
    }

    public function test_wrong_side_entries_are_listed_first_and_corrected_only_with_apply(): void
    {
        $bank = DB::table('banks')->insertGetId(['bank_holder' => 'admin', 'banker_id' => 0, 'head_id' => DB::table('heads')->where('head_type_id', 6)->value('head_id'),
            'account' => 'ZZ-'.uniqid(), 'account_title' => 'ZZ Test', 'created_by' => 1]);
        $opening = $this->entry(['transaction_to' => 'admin', 'transaction_type' => 'openingBalance', 'bank_id' => $bank, 'payee_id' => null, 'credit' => 1000]);
        $expense = $this->entry(['order_id' => $this->delivery()->delivery_id, 'bank_id' => $bank, 'debit' => 100]);
        $left = $this->entry(['order_id' => $this->delivery()->delivery_id, 'bank_id' => $bank, 'debit' => 10]);
        $balance = fn () => $this->transactions->accountBalance($bank);
        $this->assertEqualsWithDelta(-890, $balance(), 0.001);

        $this->artisan('finance:fix-entry-sides')->expectsOutputToContain('Nothing was changed')->assertSuccessful();
        $this->assertEqualsWithDelta(-890, $balance(), 0.001);

        $this->artisan('finance:fix-entry-sides', ['--apply' => true, '--except' => (string) $left->transaction_id])->assertSuccessful();
        $this->assertEqualsWithDelta(1000 - 100 + 10, $balance(), 0.001);
        $this->assertEquals([1000, 100, 10], [$opening->fresh()->debit, $expense->fresh()->credit, $left->fresh()->debit]);
        $this->artisan('finance:fix-entry-sides', ['--apply' => true, '--except' => (string) $left->transaction_id])->expectsOutputToContain('Nothing to correct')->assertSuccessful();
    }

    public function test_paid_wages_open_from_the_ledger_and_print_from_their_view_page(): void
    {
        $contractor = (int) DB::table('vendors')->where('vendor_type', '1')->value('vendor_id');
        $employee = (int) DB::table('employees')->value('employee_id');
        foreach (['contractor' => [$contractor, 'vendor.detail', 'transaction.showCPayment'], 'employee' => [$employee, 'employee.detail', 'transaction.showEPayment']] as $party => [$id, $ledger, $view]) {
            $paid = $this->entry(['transaction_to' => $party, 'transaction_type' => 'wages', 'payee_id' => $id, 'credit' => 432.10]);
            $print = route('payment.print', $paid->transaction_id);

            $this->get(route($ledger, $id))->assertOk()->assertSee(route($view, $paid->transaction_id))->assertDontSee($print); // printed from its View page
            $this->get(route($view, $paid->transaction_id))->assertOk()->assertSee($print);
            $this->get($print)->assertOk()->assertSee('Payment Voucher')->assertSee('432.10');
        }
    }
}
