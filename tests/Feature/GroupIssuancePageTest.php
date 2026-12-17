<?php

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\StockItemRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Add Group Issuance page (it called a missing StockItemRepository::gstock() and crashed) and the
 * old /admin route (rendered the dashboard without its data and crashed).
 */
class GroupIssuancePageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
    }

    public function test_add_group_issuance_page_opens(): void
    {
        $this->get(route('stock.gadd'))->assertOk()->assertSee('gstockData', false);
    }

    public function test_max_issuable_is_the_lowest_stock_per_group_quantity(): void
    {
        $repo = app(StockItemRepository::class);
        $material = null;
        foreach (DB::table('materials')->orderBy('material_id')->pluck('material_id') as $id) {
            if ($repo->materialStock((int) $id) >= 3) {
                $material = (int) $id;
                break;
            }
        }
        if (! $material) {
            $this->markTestSkipped('needs a material with stock');
        }
        $stock = $repo->materialStock($material);
        $igroupId = DB::table('igroups')->insertGetId(['igroup_no' => 'ZZG-'.uniqid(), 'order_id' => 0, 'igroup_status' => 1, 'igroup_date' => '2026-01-01', 'created_by' => 1]);
        DB::table('igroup_items')->insert(['igroup_id' => $igroupId, 'product_type_id' => 0, 'material_id' => $material, 'quantity' => 3, 'stage_id' => 0, 'created_by' => 1]);

        $this->assertEqualsWithDelta(floor($stock / 3 * 100) / 100, $repo->gstock()[$igroupId]['max_issuable'], 0.0001);

        $inactive = DB::table('igroups')->insertGetId(['igroup_no' => 'ZZG-'.uniqid(), 'order_id' => 0, 'igroup_status' => 0, 'igroup_date' => '2026-01-01', 'created_by' => 1]);
        DB::table('igroup_items')->insert(['igroup_id' => $inactive, 'product_type_id' => 0, 'material_id' => $material, 'quantity' => 1, 'stage_id' => 0, 'created_by' => 1]);
        $this->assertArrayNotHasKey($inactive, $repo->gstock(), 'only active groups are offered');
    }

    public function test_old_admin_address_goes_to_the_dashboard(): void
    {
        $this->get('/admin')->assertRedirect(route('dashboard'));
    }
}
