<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockItem;
use App\Models\User;
use App\Repositories\StockRepository;
use App\Repositories\VendorRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Wages pages: Work Done shows the works picked on the receiving (stage heads on PTC receivings,
 * costing heads on older ones), and a line received with work log None earns no wages anywhere.
 */
class WagesWorkLogTest extends TestCase
{
    use DatabaseTransactions;

    private int $productTypeId;

    private int $stageId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->productTypeId = (int) DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads as s', 's.head_id', '=', 'product_types.size_id')
            ->join('heads as u', 'u.head_id', '=', 'products.unit_id')
            ->value('product_types.product_type_id');
        $this->stageId = (int) DB::table('heads')->where('head_type_id', 12)->where('head_id', '!=', Stock::STAGE_REJECTED)->value('head_id');
        if (! $this->productTypeId || ! $this->stageId) {
            $this->markTestSkipped('needs a product size and a product stage');
        }
    }

    /** A receiving of 4 pieces with one line per [work_logs, work_wages]. */
    private function receiving(string $table, int $workerId, array $lines): int
    {
        $stockId = Stock::create([
            'stock_no' => 'ZZW-'.uniqid(), 'stock_type' => 1, 'stock_status' => 1, 'order_id' => 0,
            'table_name' => $table, 'employee_id' => $workerId, 'stock_date' => '2031-05-10', 'created_by' => auth()->id(),
        ])->stock_id;
        foreach ($lines as [$logs, $wages]) {
            StockItem::create([
                'stock_id' => $stockId, 'product_type_id' => $this->productTypeId, 'material_id' => 0, 'quantity' => 4,
                'stage_id' => $this->stageId, 'work_logs' => $logs, 'work_wages' => $wages, 'created_by' => auth()->id(),
            ]);
        }

        return $stockId;
    }

    public function test_work_done_shows_the_stage_picked_and_none_lines_earn_nothing(): void
    {
        $employeeId = (int) DB::table('employees')->value('employee_id');
        $stageName = DB::table('heads')->where('head_id', $this->stageId)->value('name');
        // valid work (25 x 4 = 100), None with a stray rate, None with no rate
        $stockId = $this->receiving('employee', $employeeId, [[(string) $this->stageId, '25'], ['0', '30'], ['0', '0']]);

        $lines = app(StockRepository::class)->wagesInfo(app(StockRepository::class)->get($stockId));
        $this->assertCount(1, $lines, 'only the line with a work log');
        $this->assertSame($stageName, $lines->first()->work_names);
        $this->assertEqualsWithDelta(100, $lines->sum('total_wages'), 0.001);

        $this->get(route('wages.show', $stockId))->assertOk()->assertSee($stageName)->assertSee('100.00');
        $this->get(route('wages'))->assertOk();
    }

    public function test_contractor_wages_and_balance_skip_none_lines(): void
    {
        $vendorId = (int) DB::table('vendors')->where('vendor_type', '1')->value('vendor_id');
        if (! $vendorId) {
            $this->markTestSkipped('needs a contractor');
        }
        $before = app(VendorRepository::class)->contractorWageLines($vendorId)->count();
        $stockId = $this->receiving('vendor', $vendorId, [[(string) $this->stageId, '10'], ['0', '30']]);

        $this->assertSame($before + 1, app(VendorRepository::class)->contractorWageLines($vendorId)->count());
        $lines = app(StockRepository::class)->wagesInfo(app(StockRepository::class)->get($stockId));
        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta(40, $lines->sum('total_wages'), 0.001);
        $this->get(route('wages.show', $stockId))->assertOk()->assertSee('40.00');
    }
}
