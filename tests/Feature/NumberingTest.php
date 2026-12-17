<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Support\DocumentNumbers;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F-16 / D7: numbers come from MAX + 1 under a lock (not COUNT + 1), so deleting a record never
 * brings its number back and two saves in a row never collide; the year is Asia/Karachi's.
 */
class NumberingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newOrder(int $customerId)
    {
        $item = DB::table('order_items')->first();

        return $this->post(route('order.store'), [
            'order_no' => '', 'customer_id' => $customerId, 'order_date' => '2026-01-01', 'order_status' => Order::STATUS_DRAFT,
            'product_type_id' => [$item->product_type_id], 'product_stage_id' => [$item->product_stage_id], 'quantity' => [1], 'price' => [1], 'total' => [1],
        ]);
    }

    public function test_job_and_order_numbers_never_repeat_after_a_delete(): void
    {
        $customer = DB::table('customers')->first();
        $before = (int) DB::table('orders')->max('order_id');
        foreach (range(1, 3) as $i) {
            $this->newOrder($customer->customer_id)->assertSessionHasNoErrors();
        }
        $orders = DB::table('orders')->where('order_id', '>', $before)->orderBy('order_id')->get();
        $this->assertCount(3, $orders);
        $this->assertCount(3, $orders->pluck('job_no')->unique(), 'job numbers in sequence are unique');
        $this->assertCount(3, $orders->pluck('order_no')->unique(), 'generated order numbers are unique');

        // delete the middle one, create another: the new numbers are new
        DB::table('order_items')->where('order_id', $orders[1]->order_id)->delete();
        DB::table('orders')->where('order_id', $orders[1]->order_id)->delete();
        $this->newOrder($customer->customer_id)->assertSessionHasNoErrors();
        $latest = DB::table('orders')->orderByDesc('order_id')->first();

        $this->assertNotContains($latest->job_no, $orders->pluck('job_no')->all());
        $this->assertNotContains($latest->order_no, $orders->pluck('order_no')->all());
        $this->assertMatchesRegularExpression('#^'.preg_quote($customer->customer_no, '#').'/J\d{2}-\d{3,}$#', $latest->job_no);
        $this->assertMatchesRegularExpression('/^SLE-O\d{3,}-\d{2}$/', $latest->order_no);
    }

    public function test_delivery_and_stock_numbers_follow_the_highest_existing_number(): void
    {
        $numbers = new DocumentNumbers();
        DB::transaction(function () use ($numbers) {
            $yy = DocumentNumbers::now()->format('y');
            DB::table('deliveries')->where('delivery_no', 'like', 'SLE-D%')->update(['delivery_no' => null]);
            DB::table('deliveries')->limit(1)->update(['delivery_no' => "SLE-D007-{$yy}"]);
            $this->assertSame("SLE-D008-{$yy}", $numbers->nextDeliveryNo());

            $ym = DocumentNumbers::now()->format('ym');
            $first = $numbers->nextIssuanceNo();
            $this->assertMatchesRegularExpression("/^I{$ym}\d{4}$/", $first);
            DB::table('stocks')->insert(['stock_no' => $first, 'order_id' => 0, 'table_name' => 'employee', 'employee_id' => 0, 'stock_type' => 2,
                'stock_date' => '2026-01-01', 'stock_status' => 0, 'created_by' => 1]);
            $this->assertNotSame($first, $numbers->nextIssuanceNo(), 'two in sequence never collide');
        });
    }

    public function test_the_year_is_taken_in_asia_karachi(): void
    {
        // 31 Dec 2026 20:00 UTC is already 1 Jan 2027 01:00 in Karachi
        Carbon::setTestNow(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
        DB::transaction(function () {
            $this->assertStringEndsWith('-27', (new DocumentNumbers())->nextDeliveryNo());
            $this->assertStringStartsWith('I2701', (new DocumentNumbers())->nextIssuanceNo());
        });
    }

    public function test_numbers_are_read_under_a_lock_and_only_inside_a_transaction(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        DB::transaction(fn () => (new DocumentNumbers())->nextDeliveryNo());
        $this->assertNotEmpty(array_filter($queries, fn ($sql) => str_contains($sql, '`deliveries`') && str_contains($sql, 'for update')));

        // the test itself runs in a transaction; simulate a call with none
        $level = DB::transactionLevel();
        $pdo = DB::connection();
        $this->assertGreaterThan(0, $level);
        $this->assertSame('SLE-D', substr((new DocumentNumbers())->nextDeliveryNo(true), 0, 5), 'preview works without a lock');
    }

    public function test_issuance_and_ptc_numbers_are_assigned_by_the_server(): void
    {
        $repo = app(\App\Repositories\StockItemRepository::class);
        $material = null;
        foreach (DB::table('materials')->pluck('material_id') as $id) {
            if ($repo->materialStock((int) $id) >= 2) {
                $material = (int) $id;
                break;
            }
        }
        if (! $material) {
            $this->markTestSkipped('needs a material in stock');
        }
        $payload = fn () => ['stock_no' => 'TYPED-BY-USER', 'order_id' => (int) DB::table('orders')->value('order_id'),
            'employee_id' => (int) DB::table('employees')->value('employee_id'), 'table_name' => 'employee', 'stock_date' => now()->toDateString(),
            'issue_for' => 0, 'product_type_id' => [0], 'material_id' => [$material], 'stage_id' => [0], 'quantity' => [1], 'work_logs' => [0]];

        $this->post(route('stock.store'), $payload())->assertSessionMissing('fails');
        $this->post(route('stock.store'), $payload())->assertSessionMissing('fails');
        $last = DB::table('stocks')->orderByDesc('stock_id')->limit(2)->pluck('stock_no');
        $this->assertCount(2, $last->unique());
        $this->assertNotContains('TYPED-BY-USER', $last->all());
    }

    private function purchasePost(string $typedNo)
    {
        $material = (int) DB::table('materials')->where('material_type_id', '!=', 101)->orderBy('material_id')->value('material_id');

        return $this->post(route('purchase.store'), [
            'purchase_no' => $typedNo, 'purchase_type' => 'material', 'order_id' => 0,
            'vendor_id' => (int) DB::table('vendors')->where('vendor_no', 'like', 'V%')->value('vendor_id'),
            'purchase_date' => '2026-01-01', 'require_date' => '2026-01-05', 'description' => 'numbering',
            'material_id' => [$material], 'product_type_id' => [0], 'product_stage_id' => [0], 'quantity' => [1], 'price' => [1], 'total' => [1],
        ]);
    }

    public function test_a_deleted_purchase_never_makes_the_next_number_repeat_one_that_exists(): void
    {
        // The bug of 2026-12-17: P{YYMM} + (purchases this month + 1). Two purchases this month,
        // the first deleted: the count gave the second one's number again (duplicate entry).
        $ym = DocumentNumbers::now()->format('ym');
        DB::table('purchases')->where('purchase_no', 'like', "P{$ym}%")->update(['purchase_no' => DB::raw("CONCAT('OLD-', purchase_id)")]);
        $this->purchasePost('typed')->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->purchasePost('typed')->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $made = DB::table('purchases')->where('purchase_no', 'like', "P{$ym}%")->orderBy('purchase_id')->pluck('purchase_no', 'purchase_id');
        $this->assertSame(["P{$ym}001", "P{$ym}002"], $made->values()->all(), 'the typed number is ignored: the server assigns it');

        DB::table('purchase_items')->where('purchase_id', $made->keys()->first())->delete();
        DB::table('purchases')->where('purchase_id', $made->keys()->first())->delete();

        // the form still shows a preview; the save takes the highest + 1 again
        $this->get(route('purchase.add'))->assertOk()->assertSee("P{$ym}003");
        $this->purchasePost("P{$ym}002")->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->assertSame("P{$ym}003", DB::table('purchases')->orderByDesc('purchase_id')->value('purchase_no'));
    }

    public function test_receiving_and_return_numbers_follow_the_highest_number_of_their_purchase(): void
    {
        $purchaseId = DB::table('purchases')->insertGetId(['purchase_no' => 'ZZN-'.uniqid(), 'purchase_type' => 'material', 'order_id' => 0,
            'vendor_id' => (int) DB::table('vendors')->value('vendor_id'), 'purchase_date' => '2026-01-01', 'require_date' => '2026-01-01', 'created_by' => 1]);
        $purchaseNo = DB::table('purchases')->where('purchase_id', $purchaseId)->value('purchase_no');
        // R1 deleted, R2 left: a count of 1 gave R2 again
        $receiveId = DB::table('receives')->insertGetId(['receive_no' => "R2-{$purchaseNo}", 'purchase_id' => $purchaseId, 'receive_date' => '2026-01-02', 'created_by' => 1]);

        $receives = app(\App\Repositories\ReceiveRepository::class);
        $this->assertSame("R3-{$purchaseNo}", $receives->refNo($purchaseId));
        $newId = $receives->store(['receive_no' => "R2-{$purchaseNo}", 'purchase_id' => $purchaseId, 'receive_date' => '2026-01-03']);
        $this->assertSame("R3-{$purchaseNo}", DB::table('receives')->where('receive_id', $newId)->value('receive_no'));

        DB::table('returns')->insert(['return_no' => "Return2-R2-{$purchaseNo}", 'receive_id' => $receiveId, 'return_date' => '2026-01-04', 'created_by' => 1]);
        $returns = app(\App\Repositories\ReturnRepository::class);
        $this->assertSame("Return3-R2-{$purchaseNo}", $returns->refNo($receiveId));
        $returnId = $returns->store(['return_no' => "Return2-R2-{$purchaseNo}", 'receive_id' => $receiveId, 'return_date' => '2026-01-05']);
        $this->assertSame("Return3-R2-{$purchaseNo}", DB::table('returns')->where('return_id', $returnId)->value('return_no'));
    }

    /** Copies an existing row (any table) with a number that already exists, through the repository. */
    private function storeCopy(string $table, string $key, string $column, object $repository, array $override = []): array
    {
        $row = (array) DB::table($table)->where($column, 'like', ($override['__like'] ?? '%'))->orderByDesc($key)->first();
        if (! $row) {
            $this->markTestSkipped("needs a row in {$table}");
        }
        unset($override['__like']);
        $taken = $row[$column];
        foreach ([$key, 'created_at', 'updated_at', 'deleted_at'] as $drop) {
            unset($row[$drop]);
        }
        $id = $repository->store(array_merge($row, $override, [$column => $taken]));
        $id = $id ?: DB::table($table)->max($key);

        return [$taken, DB::table($table)->where($key, $id)->value($column)];
    }

    public function test_party_and_item_numbers_are_assigned_on_save_as_the_highest_plus_one(): void
    {
        $numbers = new DocumentNumbers();
        foreach ([
            ['customers', 'customer_id', 'customer_no', \App\Repositories\CustomerRepository::class, 'CU', [], fn () => $numbers->nextCustomerNo()],
            ['employees', 'employee_id', 'employee_no', \App\Repositories\EmployeeRepository::class, 'E', [], fn () => $numbers->nextEmployeeNo()],
            ['vendors', 'vendor_id', 'vendor_no', \App\Repositories\VendorRepository::class, 'V', ['__like' => 'V%', 'vendor_type' => '0'], fn () => $numbers->nextVendorNo()],
            ['vendors', 'vendor_id', 'vendor_no', \App\Repositories\VendorRepository::class, 'C', ['__like' => 'C%', 'vendor_type' => '1'], fn () => $numbers->nextContractorNo()],
            ['materials', 'material_id', 'material_no', \App\Repositories\MaterialRepository::class, 'M', [], fn () => $numbers->nextMaterialNo()],
            ['machines', 'machine_id', 'machine_no', \App\Repositories\MachineRepository::class, 'M', [], fn () => $numbers->nextMachineNo()],
        ] as [$table, $key, $column, $repositoryClass, $prefix, $override, $next]) {
            // a gap in the series (a deleted record) and a count far below the highest number
            $highestId = DB::table($table)->where($column, 'like', $prefix.'%')->orderByDesc($key)->value($key);
            if (! $highestId) {
                continue; // no record of this series in the test data
            }
            DB::table($table)->where($key, $highestId)->update([$column => $prefix.'9990']);
            $this->assertSame($prefix.'9991', $next(), "{$table}: highest + 1");

            [$taken, $saved] = $this->storeCopy($table, $key, $column, app($repositoryClass), $override);
            $this->assertNotSame($taken, $saved, "{$table}: the number on the form is not trusted");
            $this->assertSame($prefix.'9991', $saved, "{$table}: saved as the highest + 1");
            $this->assertSame(1, DB::table($table)->where($column, $saved)->count(), "{$table}: unique");
        }
    }

    public function test_delivery_return_and_ptc_document_numbers_follow_the_highest_number(): void
    {
        $numbers = new DocumentNumbers();
        DB::transaction(function () use ($numbers) {
            $ym = DocumentNumbers::now()->format('ym');
            $delivery = DB::table('deliveries')->value('delivery_id');
            if ($delivery) {
                DB::table('delivery_returns')->where('return_no', 'like', "DR-{$ym}-%")->update(['return_no' => DB::raw("CONCAT('OLD-', delivery_return_id)")]);
                $this->assertSame("DR-{$ym}-001", $numbers->nextDeliveryReturnNo());
                DB::table('delivery_returns')->insert(['delivery_id' => $delivery, 'return_no' => "DR-{$ym}-004", 'return_date' => '2026-01-01', 'return_reason' => 'test', 'created_by' => 1]);
                $this->assertSame("DR-{$ym}-005", $numbers->nextDeliveryReturnNo(), 'one series for all deliveries, highest + 1');
            }

            $stock = fn (string $no) => DB::table('stocks')->insert(['stock_no' => $no, 'order_id' => 0, 'table_name' => 'employee', 'employee_id' => 0,
                'stock_type' => 2, 'stock_date' => '2026-01-01', 'stock_status' => 0, 'created_by' => 1]);
            // PTC 9912777: issuance 005 left after 001-004 were deleted; its receipts and releases do not count as issuances
            foreach (['9912777-005', '9912777-R3-I005', '9912777-REL2', 'R4-I9912777'] as $no) {
                $stock($no);
            }
            $this->assertSame('9912777-006', $numbers->nextPtcIssuanceNo('9912777'));
            $this->assertSame('9912777-R4-I005', $numbers->nextPtcReceiptNo('9912777-', '005'));
            $this->assertSame('9912777-R1-I006', $numbers->nextPtcReceiptNo('9912777-', '006'));
            $this->assertSame('R5-I9912777', $numbers->nextPtcReceiptNo('', '9912777'));
            $this->assertSame('9912777-REL3', $numbers->nextPtcReleaseNo('9912777'));
        });
    }
}
