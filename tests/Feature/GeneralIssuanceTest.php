<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\User;
use App\Repositories\StockItemRepository;
use App\Repositories\StockRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * General Issuance: material only, no PTC / product; worker and order optional. Stock goes out on
 * issue, comes back on return, never below zero; returned material locks the issued quantity.
 */
class GeneralIssuanceTest extends TestCase
{
    use DatabaseTransactions;

    private int $materialId;

    private float $onHand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $repo = app(StockItemRepository::class);
        foreach (DB::table('materials')->orderBy('material_id')->pluck('material_id') as $id) {
            if ($repo->materialStock((int) $id) >= 5) {
                $this->materialId = (int) $id;
                $this->onHand = $repo->materialStock((int) $id);

                return;
            }
        }
        $this->markTestSkipped('needs a material with at least 5 in stock');
    }

    private function stockNow(): float
    {
        return app(StockItemRepository::class)->materialStock($this->materialId);
    }

    private function issue(float $quantity, array $extra = [])
    {
        return $this->post(route('generalIssuance.store'), array_merge([
            'stock_date' => now()->toDateString(),
            'issued_to' => '',
            'order_id' => 0,
            'description' => 'test',
            'lines' => [['material_id' => $this->materialId, 'quantity' => $quantity]],
        ], $extra));
    }

    private function lastIssuance(): Stock
    {
        return Stock::where('stock_status', Stock::STATUS_GENERAL_ISSUANCE)->where('stock_type', 2)->orderByDesc('stock_id')->firstOrFail();
    }

    public function test_issue_without_worker_or_order_takes_stock_and_shows_on_its_pages(): void
    {
        $this->issue(2)->assertSessionHasNoErrors()->assertSessionMissing('fails')->assertRedirect();
        $issuance = $this->lastIssuance();

        $this->assertStringStartsWith('GI-', $issuance->stock_no);
        $this->assertSame('', (string) $issuance->table_name);
        $this->assertSame(0, (int) $issuance->employee_id);
        $this->assertSame(0, (int) $issuance->order_id);
        $this->assertEqualsWithDelta($this->onHand - 2, $this->stockNow(), 0.0001);
        $this->assertSame(0, (int) DB::table('stock_items')->where('stock_id', $issuance->stock_id)->value('product_type_id'));

        $this->get(route('generalIssuance'))->assertOk()->assertSee($issuance->stock_no);
        $this->get(route('generalIssuance.show', $issuance->stock_id))->assertOk()->assertSee($issuance->stock_no);
        $this->get(route('generalIssuance.edit', $issuance->stock_id))->assertOk();
        $this->get(route('generalIssuance.return.add', $issuance->stock_id))->assertOk();
        $this->get(route('print.generalIssuance', $issuance->stock_id))->assertOk();
        $this->get(route('generalIssuance.add'))->assertOk();
    }

    public function test_issue_to_an_employee_with_an_order_is_kept_out_of_the_old_issuance_lists(): void
    {
        $employeeId = (int) DB::table('employees')->value('employee_id');
        $orderId = (int) DB::table('orders')->value('order_id');
        $this->issue(1, ['issued_to' => 'employee:'.$employeeId, 'order_id' => $orderId])->assertSessionMissing('fails');
        $issuance = $this->lastIssuance();

        $this->assertSame('employee', $issuance->table_name);
        $this->assertSame($employeeId, (int) $issuance->employee_id);
        $this->assertSame($orderId, (int) $issuance->order_id);
        $this->assertFalse(app(StockRepository::class)->receiveIssue()->contains('stock_id', $issuance->stock_id));
        $this->assertNull(app(StockRepository::class)->documentKind($issuance));
    }

    public function test_issuing_more_than_on_hand_is_refused(): void
    {
        $count = Stock::count();
        $this->issue($this->onHand + 1)->assertSessionHas('fails');
        $this->assertSame($count, Stock::count());
        $this->assertEqualsWithDelta($this->onHand, $this->stockNow(), 0.0001);
    }

    public function test_return_puts_stock_back_and_cannot_exceed_what_is_out(): void
    {
        $this->issue(3)->assertSessionMissing('fails');
        $issuance = $this->lastIssuance();

        $this->post(route('generalIssuance.return.store', $issuance->stock_id), [
            'stock_date' => now()->toDateString(), 'quantities' => [$this->materialId => 4],
        ])->assertSessionHasErrors('quantities');

        $this->post(route('generalIssuance.return.store', $issuance->stock_id), [
            'stock_date' => now()->toDateString(), 'quantities' => [$this->materialId => 1.5],
        ])->assertSessionHasNoErrors()->assertRedirect(route('generalIssuance.show', $issuance->stock_id));

        $return = Stock::where('issue_id', $issuance->stock_id)->firstOrFail();
        $this->assertStringStartsWith('GR-', $return->stock_no);
        $this->assertSame(1, (int) $return->stock_type);
        $this->assertEqualsWithDelta($this->onHand - 1.5, $this->stockNow(), 0.0001);
        $this->get(route('generalIssuance.show', $issuance->stock_id))->assertOk()->assertSee($return->stock_no);
    }

    public function test_edit_cannot_go_below_returned_and_issuance_with_returns_cannot_be_deleted(): void
    {
        $this->issue(3)->assertSessionMissing('fails');
        $issuance = $this->lastIssuance();
        $this->post(route('generalIssuance.return.store', $issuance->stock_id), [
            'stock_date' => now()->toDateString(), 'quantities' => [$this->materialId => 2],
        ])->assertSessionHasNoErrors();

        $payload = fn ($qty) => ['stock_date' => now()->toDateString(), 'lines' => [['material_id' => $this->materialId, 'quantity' => $qty]]];
        $this->post(route('generalIssuance.update', $issuance->stock_id), $payload(1))->assertSessionHas('fails', fn ($m) => str_contains($m, 'ask an admin'));
        $this->post(route('generalIssuance.update', $issuance->stock_id), $payload(2.5))->assertSessionMissing('fails');
        $this->assertEqualsWithDelta($this->onHand - 0.5, $this->stockNow(), 0.0001);

        $this->getJson(route('generalIssuance.deleteCheck', $issuance->stock_id))->assertJsonPath('data.can_delete', false);
        $this->delete(route('generalIssuance.destroy', $issuance->stock_id), ['confirmed' => 1])->assertSessionHas('fails');

        $return = Stock::where('issue_id', $issuance->stock_id)->firstOrFail();
        $this->delete(route('generalIssuance.return.destroy', $return->stock_id), ['confirmed' => 1])->assertSessionMissing('fails');
        $this->delete(route('generalIssuance.destroy', $issuance->stock_id), ['confirmed' => 1])->assertSessionMissing('fails');
        $this->assertNull(Stock::find($issuance->stock_id));
        $this->assertEqualsWithDelta($this->onHand, $this->stockNow(), 0.0001);
    }
}
