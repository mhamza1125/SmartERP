<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 2026-12-02: prices, quantities and amounts take any value with up to 2 decimal places
 * (10.37, 10.99 - not only .25 / .50 steps), are stored and calculated at 2 places and shown
 * with 2 places (450.00). Counts (cartons, pieces per carton, pallets, ages, years) stay whole
 * numbers; per-piece recipe ratios keep their finer precision.
 */
class DecimalValuesTest extends TestCase
{
    use DatabaseTransactions;

    private int $purchaseId;

    /** @var array<int, int> */
    private array $materials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->materials = DB::table('materials')->where('material_type_id', '!=', 101)->orderBy('material_id')->limit(2)
            ->pluck('material_id')->map(fn ($v) => (int) $v)->all();
        $this->purchaseId = DB::table('purchases')->insertGetId([
            'purchase_no' => 'ZZD-'.uniqid(), 'purchase_type' => 'material', 'order_id' => 0,
            'vendor_id' => (int) DB::table('vendors')->value('vendor_id'), 'purchase_date' => '2026-01-01', 'require_date' => '2026-01-01', 'created_by' => 1,
        ]);
    }

    /** @param array<int, array{0:int,1:mixed,2:mixed}> $lines [material, quantity, price] */
    private function savePurchase(array $lines)
    {
        $purchase = DB::table('purchases')->where('purchase_id', $this->purchaseId)->first();

        return $this->post(route('purchase.update', $this->purchaseId), [
            'purchase_no' => $purchase->purchase_no, 'purchase_type' => 'material', 'vendor_id' => $purchase->vendor_id, 'order_id' => 0,
            'purchase_date' => '2026-01-01', 'require_date' => '2026-01-05', 'description' => 'decimals',
            'material_id' => array_column($lines, 0), 'product_type_id' => array_fill(0, count($lines), 0), 'product_stage_id' => array_fill(0, count($lines), 0),
            'quantity' => array_column($lines, 1), 'price' => array_column($lines, 2), 'total' => array_fill(0, count($lines), 0),
        ]);
    }

    private function line(int $material): object
    {
        return DB::table('purchase_items')->where('purchase_id', $this->purchaseId)->where('material_id', $material)->first();
    }

    public function test_any_two_decimal_quantity_and_price_is_stored_exactly_with_its_total(): void
    {
        $this->savePurchase([[$this->materials[0], '10.37', '12.99'], [$this->materials[1], '450', '10.89']])
            ->assertSessionHasNoErrors()->assertSessionMissing('fails');

        $first = $this->line($this->materials[0]);
        $this->assertSame('10.37', $first->quantity);
        $this->assertSame('12.99', $first->price);
        $this->assertSame('134.71', $first->total, '10.37 x 12.99 = 134.7063, rounded to 2 places');

        $second = $this->line($this->materials[1]);
        $this->assertSame('450.00', $second->quantity);
        $this->assertSame('4900.50', $second->total);
    }

    public function test_more_than_two_decimals_is_refused(): void
    {
        $this->savePurchase([[$this->materials[0], '10.375', '12.99']])->assertSessionHasErrors('quantity.0');
        $this->savePurchase([[$this->materials[0], '10', '12.999']])->assertSessionHasErrors('price.0');
        $this->assertSame(0, DB::table('purchase_items')->where('purchase_id', $this->purchaseId)->count());
    }

    public function test_every_form_refuses_a_third_decimal_on_the_server_too(): void
    {
        $customer = (int) DB::table('customers')->value('customer_id');
        $employee = (int) DB::table('employees')->value('employee_id');
        $vendor = (int) DB::table('vendors')->value('vendor_id');
        $ptc = (int) (DB::table('stocks')->where('is_ptc_master', 1)->value('stock_id') ?? 1);

        // [route, parameters, posted fields, field that must be refused]
        foreach ([
            ['customer.update', [$customer], ['credit' => '10.375'], 'credit'],
            ['employee.update', [$employee], ['salary' => '1000.123'], 'salary'],
            ['vendor.update', [$vendor], ['credit' => '5.555'], 'credit'],
            ['delivery.store', [], ['debit' => ['12.345'], 'totalQty' => ['1.111']], 'debit.0'],
            ['delivery.store', [], ['totalQty' => ['1.111']], 'totalQty.0'],
            ['ptc.store', [], ['product_quantity' => '2.505'], 'product_quantity'],
            ['ptc.store', [], ['quantity' => ['3.333']], 'quantity.0'],
            ['ptc.receive.store', [$ptc], ['r_quantity' => ['4.444']], 'r_quantity.0'],
            ['packingList.store', [], ['pallet_weight' => '7.777'], 'pallet_weight'],
            ['productCost.update', [1], ['amount' => ['9.999']], 'amount.0'],
        ] as [$route, $params, $fields, $field]) {
            $this->post(route($route, $params), $fields)->assertSessionHasErrors($field);
        }
    }

    public function test_purchase_page_shows_two_decimals(): void
    {
        $this->savePurchase([[$this->materials[0], '10.37', '12.99'], [$this->materials[1], '450', '2']])->assertSessionHasNoErrors();

        $this->get(route('purchase.show', $this->purchaseId))->assertOk()
            ->assertSee('10.37')->assertSee('12.99')->assertSee('134.71')
            ->assertSee('450.00')->assertSee('900.00')->assertSee('1,034.71');
    }

    public function test_price_and_quantity_columns_hold_two_decimals_and_recipe_ratios_keep_theirs(): void
    {
        $type = fn (string $table, string $column) => strtolower((string) DB::selectOne(
            'SELECT COLUMN_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        )?->t);

        foreach ([['purchase_items', 'price'], ['purchase_items', 'quantity'], ['order_items', 'price'], ['order_items', 'quantity'],
            ['stock_items', 'quantity'], ['receive_materials', 'approved_qty'], ['party_prices', 'price'], ['salaries', 'amount'],
            ['materials', 'cprice'], ['product_costs', 'amount'], ['employees', 'salary']] as [$table, $column]) {
            $this->assertStringStartsWith('decimal(15,2)', $type($table, $column), "{$table}.{$column}");
        }
        $this->assertStringStartsWith('double', $type('product_materials', 'quantity'), 'per-piece ratio (1/12 box) keeps its precision');
        $this->assertStringStartsWith('varchar', $type('stock_items', 'work_wages'), '"|"-separated wage list');
    }

    public function test_every_price_quantity_and_amount_input_takes_two_decimals(): void
    {
        // Whole numbers by nature, or per-piece ratios with finer precision
        $exempt = '/name="[^"]*(siblings_count|\[age\]|year_of_passing|break_hours|break_mins|pallet_qty)|id="bqty"|bqty-input|step="0\.0000000001"/';
        $wrong = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            $html = preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', 'x', $view->getContents());
            preg_match_all('/<input\b[^>]*type=["\']number["\'][^>]*>/i', $html, $inputs);
            foreach ($inputs[0] as $input) {
                if (preg_match($exempt, $input)) {
                    continue;
                }
                $step = preg_match('/\bstep=["\']([^"\']*)["\']/', $input, $m) ? $m[1] : 'none';
                // The browser counts steps from min: min="0.0001" with step 0.01 would refuse 10.37
                $min = preg_match('/\bmin=["\']([^"\']*)["\']/', $input, $m) ? $m[1] : '0';
                $minOk = ! is_numeric($min) || abs((float) $min * 100 - round((float) $min * 100)) < 1e-9;
                if ($step !== '0.01' || ! $minOk) {
                    $wrong[] = $view->getRelativePathname().': '.(preg_match('/name="([^"]*)"/', $input, $n) ? $n[1] : $input)." (step {$step}, min {$min})";
                }
            }
        }

        $this->assertSame([], $wrong, 'Number inputs that would refuse values such as 10.37');
    }
}
