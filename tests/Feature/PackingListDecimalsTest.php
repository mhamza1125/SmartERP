<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-18: a packing list takes pieces with up to 2 decimals (it refused even "450.00", the way
 * delivered quantities are read since 2026-12-02), stores them exactly and totals them with decimals.
 */
class PackingListDecimalsTest extends TestCase
{
    use DatabaseTransactions;

    private int $deliveryId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $this->deliveryId = (int) DB::table('deliveries')
            ->join('stocks', 'stocks.stock_id', '=', 'deliveries.stock_id')
            ->join('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->join('customers', 'customers.customer_id', '=', 'orders.customer_id')
            ->value('deliveries.delivery_id');
        $this->assertGreaterThan(0, $this->deliveryId);
        // The print page opens by order, so the order may have no other packing list here
        DB::table('packing_lists')->where('order_id', DB::table('deliveries')->join('stocks', 'stocks.stock_id', '=', 'deliveries.stock_id')
            ->where('delivery_id', $this->deliveryId)->value('stocks.order_id'))->delete();
        DB::table('packing_lists')->where('delivery_id', $this->deliveryId)->delete();
        $this->productId = (int) DB::table('products')->value('product_id');
    }

    /** @param array<int, string> $pieces pieces per carton, one carton group (3 cartons) each */
    private function payload(array $pieces, string $total): array
    {
        $groups = [];
        foreach ($pieces as $i => $pcs) {
            $groups[] = ['carton_from' => $i * 3 + 1, 'carton_to' => $i * 3 + 3, 'box_weight' => '4.32', 'products' => [
                ['product_id' => $this->productId, 'pcs_each_carton' => $pcs, 'total_pcs' => $total],
            ]];
        }

        return ['delivery_id' => $this->deliveryId, 'pallet_qty' => 2, 'pallet_weight' => '7.55', 'groups' => $groups];
    }

    private function listId(): int
    {
        return (int) DB::table('packing_lists')->where('delivery_id', $this->deliveryId)->value('packing_list_id');
    }

    private function pieces(): array
    {
        return DB::table('packing_carton_items')
            ->join('packing_cartons', 'packing_cartons.packing_carton_id', '=', 'packing_carton_items.packing_carton_id')
            ->where('packing_list_id', $this->listId())->orderBy('carton_from')->pluck('pcs_each_carton')->all();
    }

    public function test_create_edit_show_and_print_keep_decimals(): void
    {
        $this->post(route('packingList.store'), $this->payload(['10.37', '400.25'], '450.00'))
            ->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->assertSame(['10.37', '400.25'], $this->pieces());

        $id = $this->listId();
        $order = DB::table('packing_lists')->where('packing_list_id', $id)->value('order_id');
        // 3 x 10.37 = 31.11, 3 x 400.25 = 1,200.75, together 1,231.86
        foreach ([route('packingList.show', $id), route('packingList.print', $order)] as $url) {
            $this->get($url)->assertOk()->assertSee('10.37')->assertSee('31.11')->assertSee('1,200.75')->assertSee('1,231.86');
        }
        $this->get(route('packingList.edit', $id))->assertOk()->assertSee('10.37');

        $this->post(route('packingList.update', $id), $this->payload(['12.5', '20'], '450.00'))
            ->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->assertSame(['12.50', '20.00'], $this->pieces());
    }

    public function test_allocation_is_compared_at_two_decimals(): void
    {
        // 0.1 + 0.2 is 0.30000000000000004 as a float: not more than 0.3
        $this->post(route('packingList.store'), $this->payload(['0.1', '0.2'], '0.3'))
            ->assertSessionHasNoErrors()->assertSessionMissing('fails');
        $this->assertSame(['0.10', '0.20'], $this->pieces());

        $this->post(route('packingList.update', $this->listId()), $this->payload(['0.1', '0.21'], '0.3'))->assertSessionHas('fails');
        $this->assertSame(['0.10', '0.20'], $this->pieces());
    }

    public function test_a_third_decimal_zero_and_part_cartons_are_refused(): void
    {
        $this->post(route('packingList.store'), $this->payload(['1.234'], '450.00'))->assertSessionHasErrors('groups.0.products.0.pcs_each_carton');
        $this->post(route('packingList.store'), $this->payload(['0'], '450.00'))->assertSessionHasErrors('groups.0.products.0.pcs_each_carton');
        $data = $this->payload(['1'], '450.00');
        $data['groups'][0]['carton_to'] = '2.5';
        $this->post(route('packingList.store'), $data)->assertSessionHasErrors('groups.0.carton_to');
        $this->assertSame(0, $this->listId());
    }
}
