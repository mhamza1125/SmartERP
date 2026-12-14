<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockItem;
use App\Models\User;
use App\Repositories\PtcStockRepository;
use App\Repositories\StockBatchRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\StockRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PTC issuance / receiving / virtual stock / release / close, end to end through
 * the HTTP routes. Runs inside a transaction that is rolled back.
 */
class PtcVirtualStockTest extends TestCase
{
    use DatabaseTransactions;

    private int $pt;          // PTC product type

    private array $stages;    // first three product stages

    private int $materialId;

    private int $componentPt; // another product type used as a component

    private int $employeeId;  // issue / receive forms require an employee

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('role_id', User::ROLE_ADMIN)->first();
        $product = DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->whereRaw("(LENGTH(products.stage_ids) - LENGTH(REPLACE(products.stage_ids, '|', ''))) >= 2")
            ->select('product_types.product_type_id', 'products.stage_ids')
            ->first();
        $material = DB::table('materials')->value('material_id');
        $employee = DB::table('employees')->value('employee_id');

        if (! $admin || ! $product || ! $material || ! $employee) {
            $this->markTestSkipped('Needs an admin user, a product with 3+ stages, a material and an employee.');
        }

        $this->actingAs($admin);
        $this->pt = $product->product_type_id;
        $this->stages = array_map('intval', array_slice(explode('|', $product->stage_ids), 0, 3));
        $this->materialId = $material;
        $this->employeeId = $employee;
        $this->componentPt = DB::table('product_types')->where('product_type_id', '!=', $this->pt)->value('product_type_id');

        // Issuing product from general stock now needs stock in a (free) batch: seed opening stock
        foreach ([$this->pt, $this->componentPt] as $productTypeId) {
            foreach (array_merge([0], $this->stages) as $stageId) {
                StockItem::create([
                    'stock_id' => 1, 'product_type_id' => $productTypeId, 'material_id' => 0, 'quantity' => 100000,
                    'stage_id' => $stageId, 'work_logs' => '0', 'work_wages' => '0', 'created_by' => $admin->id,
                ]);
            }
        }
        // Material stock may never go below 0 (D3): seed opening stock of the issued material too
        StockItem::create([
            'stock_id' => 1, 'product_type_id' => 0, 'material_id' => $this->materialId, 'quantity' => 100000,
            'stage_id' => 0, 'work_logs' => '0', 'work_wages' => '0', 'created_by' => $admin->id,
        ]);
    }

    public function test_full_ptc_flow_keeps_stock_accurate(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $rejected = Stock::STAGE_REJECTED;
        $generalBefore = $this->generalProductStock();
        $materialBefore = $this->generalMaterialStock();
        $componentBefore = $this->generalComponentStock();

        // 1. Stage 1 is the starting stock: the initial issuance takes 100 Stage 1 pieces
        //    from general stock and issues them for Stage 2
        $ptcId = $this->createPtc($s1, [$this->productRow(100, $s1)]);
        $ptc = Stock::find($ptcId);
        $this->assertSame([$s1, $s2, $s2, $s3], [(int) $ptc->start_stage_id, (int) $ptc->issue_for, (int) $ptc->current_stage_id, (int) $ptc->next_stage_id]);
        $this->assertNull(StockItem::where('stock_id', $ptcId)->value('component_product_type_id'), 'no component must be stored as NULL');
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100]);

        // 2. Receive 100 pieces into Stage 2 -> PTC stock, not general stock
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(100, $s2)])->assertSessionHas('success');
        $this->assertVirtual($ptcId, [$s2 => 100]);
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100]);
        $this->assertSame(0.0, $this->balance($ptcId, $ptcId)['outstanding']);

        // Duplicate / over-receipt is rejected and writes nothing
        $receiptsBefore = Stock::where('ptc_id', $ptcId)->where('stock_type', 1)->count();
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(1, $s2)])->assertSessionHas('fails');
        $this->assertSame($receiptsBefore, Stock::where('ptc_id', $ptcId)->where('stock_type', 1)->count());

        // 3. Issue 60 Stage 2 pieces (this PTC's stock) for Stage 3; the current stage follows
        $this->issue($ptcId, $s3, [$this->productRow(41 + 19, $s2, 'ptc')])->assertSessionHas('success');
        $i2 = $this->latestIssuance($ptcId);
        $this->assertVirtual($ptcId, [$s2 => 40]);
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100]);
        $this->assertSame($s3, (int) Stock::find($ptcId)->current_stage_id, 'issuing for a later stage advances the current stage');
        // cannot transfer more than the PTC holds
        $this->issue($ptcId, $s3, [$this->productRow(41, $s2, 'ptc')])->assertSessionHas('fails');
        // the starting stock stage is not a work stage
        $this->issue($ptcId, $s1, [$this->materialRow(1)])->assertSessionHas('fails');

        // 4. Receive 40 into Stage 3 -> 20 remain outstanding; close is blocked
        $this->receive($ptcId, $i2, [$this->receiveProductRow(40, $s3)])->assertSessionHas('success');
        $this->assertSame(20.0, $this->balance($ptcId, $i2)['outstanding']);
        $this->assertSame('partial', $this->balance($ptcId, $i2)['status']);
        $this->post(route('ptc.close', $ptcId))->assertSessionHas('fails');
        $this->receive($ptcId, $i2, [$this->receiveProductRow(21, $s3)])->assertSessionHas('fails');

        // 5. Receive the remaining 20
        $this->receive($ptcId, $i2, [$this->receiveProductRow(20, $s3)])->assertSessionHas('success');
        $this->assertSame(0.0, $this->balance($ptcId, $i2)['outstanding']);
        $this->assertVirtual($ptcId, [$s2 => 40, $s3 => 60]);

        // Material-only issuance (+ a component) for Stage 3; output is new product, not capped
        $this->issue($ptcId, $s3, [$this->materialRow(5), $this->componentRow(10)])->assertSessionHas('success');
        $i3 = $this->latestIssuance($ptcId);
        $this->receive($ptcId, $i3, [$this->receiveComponentRow(7)])->assertSessionHas('success');
        $this->receive($ptcId, $i3, [$this->receiveComponentRow(4)])->assertSessionHas('fails'); // only 3 left
        $this->receive($ptcId, $i3, [
            $this->receiveProductRow(940, $s3),
            $this->receiveMaterialRow(2),
            $this->receiveComponentRow(3),
        ])->assertSessionHas('success');
        $this->assertVirtual($ptcId, [$s2 => 40, $s3 => 1000]);

        // 6. Release 800 of 1,000 at Stage 3 -> exactly 800 enter general stock
        $this->release($ptcId, $s3, 800)->assertSessionHas('success');
        $this->assertVirtual($ptcId, [$s2 => 40, $s3 => 200]);
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100, "{$this->pt}_{$s3}" => 800]);
        $this->release($ptcId, $s3, 201)->assertSessionHas('fails');

        // 7. The remaining 200 are re-worked at Stage 3; some come back rejected
        $this->issue($ptcId, $s3, [$this->productRow(200, $s3, 'ptc')])->assertSessionHas('success');
        $i4 = $this->latestIssuance($ptcId);
        $this->assertVirtual($ptcId, [$s2 => 40, $s3 => 0]);
        $this->receive($ptcId, $i4, [$this->receiveProductRow(150, $s3), $this->receiveProductRow(50, $rejected)])->assertSessionHas('success');
        $this->assertVirtual($ptcId, [$s2 => 40, $s3 => 150, $rejected => 50]);

        // PTC stock is never visible to general stock until released
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100, "{$this->pt}_{$s3}" => 800]);

        // 8. Close is blocked while PTC stock remains; release it all, then close
        $this->post(route('ptc.close', $ptcId))->assertSessionHas('fails');
        $this->release($ptcId, $s2, 40)->assertSessionHas('success');
        $this->release($ptcId, $s3, 150)->assertSessionHas('success');
        $this->release($ptcId, $rejected, 50)->assertSessionHas('success');

        $movementsBeforeClose = Stock::where('ptc_id', $ptcId)->count();
        $this->post(route('ptc.close', $ptcId))->assertSessionHas('success');
        $ptc = Stock::find($ptcId);
        $this->assertSame(Stock::STATUS_PTC_COMPLETED, (int) $ptc->stock_status);
        $this->assertSame($s3, (int) $ptc->current_stage_id, 'closing keeps the stage production reached');
        $this->assertSame($movementsBeforeClose, Stock::where('ptc_id', $ptcId)->count(), 'closing creates no stock movement');

        // 9. Actual stage status after close: Stage 1 was the starting stock, 2 and 3 were worked
        $summary = $this->stageSummary($ptc);
        $this->assertSame(['start', 'completed', 'completed'], array_column($summary['stages'], 'status'));
        $this->assertSame($s3, (int) $summary['ended_at']->head_id);

        // 10. Nothing duplicated or lost: 100 in from general + 940 produced = 1,040 released
        $this->assertVirtual($ptcId, [$s2 => 0, $s3 => 0, $rejected => 0]);
        $this->assertGeneralDelta($generalBefore, [
            "{$this->pt}_{$s1}" => -100,
            "{$this->pt}_{$s2}" => 40,
            "{$this->pt}_{$s3}" => 950,
            "{$this->pt}_{$rejected}" => 50,
        ]);
        $materialAfter = $this->generalMaterialStock();
        $this->assertEqualsWithDelta(-3, ($materialAfter[$this->materialId] ?? 0) - ($materialBefore[$this->materialId] ?? 0), 0.0001, '5 issued - 2 returned = 3 consumed');
        $componentAfter = $this->generalComponentStock();
        $this->assertEqualsWithDelta(0, ($componentAfter[$this->componentPt] ?? 0) - ($componentBefore[$this->componentPt] ?? 0), 0.0001, '10 issued - 10 returned');

        $consumption = app(PtcStockRepository::class)->consumption($ptcId);
        $this->assertEquals(3, $consumption['materials']->firstWhere('material_id', $this->materialId)->consumed);
        $this->assertEquals(0, $consumption['components']->first()->consumed);
    }

    /**
     * Components issued on a PTC come back unused (to the stage they were issued from) or
     * damaged (to the component's Rejected stage); together capped at what is still out.
     */
    public function test_component_returns_unused_and_damaged(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $rejected = Stock::STAGE_REJECTED;
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');

        $before = $this->generalProductStock();
        $this->issue($ptcId, $s3, [$this->materialRow(1), $this->componentRow(10)])->assertSessionHas('success');
        $issuance = $this->latestIssuance($ptcId);
        $issuedStage = (int) StockItem::where('stock_id', $issuance)->where('component_product_type_id', $this->componentPt)->value('stage_id');

        // 6 unused and 3 damaged in one receiving; then only 1 is left to return
        $this->receive($ptcId, $issuance, [$this->receiveComponentRow(6), $this->receiveComponentRow(3, $rejected)])->assertSessionHas('success');
        $this->receive($ptcId, $issuance, [$this->receiveComponentRow(2, $rejected)])->assertSessionHas('fails');

        $line = $this->balance($ptcId, $issuance)['components'][$this->componentPt];
        $this->assertEquals([10, 9, 6, 3, 1], [$line['issued'], $line['received'], $line['unused'], $line['damaged'], $line['returnable']]);

        // General stock: 10 out of the issued stage, 6 back there, 3 into Rejected (outside usable stock)
        $after = $this->generalProductStock();
        $delta = fn (int $stage) => ($after["{$this->componentPt}_{$stage}"] ?? 0) - ($before["{$this->componentPt}_{$stage}"] ?? 0);
        $this->assertEqualsWithDelta(-4, $delta($issuedStage), 0.0001, '10 issued - 6 unused returned');
        $this->assertEqualsWithDelta(3, $delta($rejected), 0.0001, '3 damaged returned to Rejected');
        $this->assertSame($rejected, (int) StockItem::join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->where('stocks.issue_id', $issuance)->where('stock_items.component_product_type_id', $this->componentPt)
            ->where('stock_items.quantity', 3)->value('stock_items.stage_id'));

        $row = app(PtcStockRepository::class)->consumption($ptcId)['components']->firstWhere('component_product_type_id', $this->componentPt);
        $this->assertEquals([10, 9, 6, 3, 1], [$row->issued, $row->returned, $row->unused, $row->damaged, $row->consumed]);

        // The last unused piece can still come back
        $this->receive($ptcId, $issuance, [$this->receiveComponentRow(1)])->assertSessionHas('success');
        $this->assertEquals(0, $this->balance($ptcId, $issuance)['components'][$this->componentPt]['returnable']);
    }

    public function test_closing_early_keeps_actual_stage_status(): void
    {
        [$s1, $s2] = $this->stages;

        // Stage 1 stock issued for Stage 2; part of it still with the worker -> close blocked
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(6, $s2)])->assertSessionHas('success');
        $this->post(route('ptc.close', $ptcId))->assertSessionHas('fails');
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(4, $s2)])->assertSessionHas('success');
        $this->release($ptcId, $s2, 10)->assertSessionHas('success');

        $this->post(route('ptc.close', $ptcId))->assertSessionHas('success', 'PTC closed early - production stopped before its end stage');
        $this->assertSame(Stock::STATUS_PTC_CLOSED, (int) Stock::find($ptcId)->stock_status, 'end stage not reached -> Closed Early, not Completed');

        $summary = $this->stageSummary(Stock::find($ptcId));
        $this->assertSame(['start', 'completed', 'not_started'], array_column($summary['stages'], 'status'));
        $this->assertSame($s2, (int) $summary['ended_at']->head_id);

        // A closed PTC accepts no further issues or receipts
        $this->issue($ptcId, $s2, [$this->materialRow(1)])->assertSessionHas('fails');
    }

    public function test_ptc_completes_when_its_end_stage_is_received(): void
    {
        [$s1, $s2, $s3] = $this->stages;

        // PTC planned for stages 1..2 only (the product has more stages): Stage 1 stock -> Stage 2
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)], $s2);
        $ptc = Stock::find($ptcId);
        $this->assertSame([$s2, $s2, $s2], [(int) $ptc->end_stage_id, (int) $ptc->issue_for, (int) $ptc->current_stage_id]);
        $this->assertNull($ptc->next_stage_id);
        $this->post(route('ptc.next.stage', $ptcId))->assertSessionHas('fails'); // already at end stage

        // Stage 3 is outside this PTC (after its end stage)
        $this->issue($ptcId, $s3, [$this->materialRow(1)])->assertSessionHas('fails');

        $this->get(route('ptc.show', $ptcId))->assertSee('Close PTC (stop early)');
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');
        $this->release($ptcId, $s2, 10)->assertSessionHas('success');

        $this->get(route('ptc.show', $ptcId))->assertSee('Complete PTC')->assertDontSee('Close PTC (stop early)');
        $this->post(route('ptc.close', $ptcId))->assertSessionHas('success', 'PTC completed');
        $this->assertSame(Stock::STATUS_PTC_COMPLETED, (int) Stock::find($ptcId)->stock_status);
        $this->get(route('ptc.show', $ptcId))->assertSee('Completed');
        $summary = $this->stageSummary(Stock::find($ptcId));
        $this->assertSame(['start', 'completed', 'outside'], array_column($summary['stages'], 'status'));
    }

    /** A PTC moved to its end stage by hand can be completed, or still closed early by choice. */
    public function test_ptc_moved_to_its_end_stage_can_be_completed(): void
    {
        [$s1, $s2] = $this->stages;
        foreach ([[[], Stock::STATUS_PTC_COMPLETED], [['early' => 1], Stock::STATUS_PTC_CLOSED]] as [$data, $status]) {
            $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
            $this->receive($ptcId, $ptcId, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');
            $this->release($ptcId, $s2, 10)->assertSessionHas('success');
            $this->get(route('ptc.show', $ptcId))->assertOk()->assertDontSee('ready to complete')->assertSee('Close PTC (stop early)');

            $this->post(route('ptc.next.stage', $ptcId))->assertSessionHas('success');
            $this->get(route('ptc.show', $ptcId))->assertOk()->assertSee('ready to complete')
                ->assertSee('Complete PTC')->assertSee('Close PTC (stop early)');
            $this->post(route('ptc.close', $ptcId), $data)->assertSessionHas('success');
            $this->assertSame($status, (int) Stock::find($ptcId)->stock_status);
            $this->assertSame('not_started', $this->stageSummary(Stock::find($ptcId))['stages'][2]->status, 'no work is made up');
        }

        // Nothing received yet: being at the end stage is not enough
        $ptcId = $this->createPtc($s1, [$this->materialRow(1)], $s2);
        $this->assertFalse($this->stageSummary(Stock::find($ptcId))['can_complete']);
    }

    /** Released stock is free without an order, reserved for the order with one; the form says which. */
    public function test_released_stock_follows_the_ptc_order(): void
    {
        [$s1, $s2] = $this->stages;
        $orders = DB::table('orders')->orderBy('order_id')->limit(2)->get(['order_id', 'job_no']);
        $usable = fn ($orderId) => (float) (app(StockBatchRepository::class)->allowedStock($orderId)
            ->first(fn ($row) => $row->product_type_id == $this->pt && $row->stage_id == $s2)->stockIn ?? 0);

        foreach ([0, $orders[0]->order_id] as $orderId) {
            $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
            Stock::find($ptcId)->update(['order_id' => $orderId]);
            $this->receive($ptcId, $ptcId, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');
            $this->get(route('ptc.show', $ptcId))->assertOk()
                ->assertSee($orderId ? 'reserved for order '.$orders[0]->job_no : 'free stock');

            $before = [$usable($orders[0]->order_id), $usable($orders[1]->order_id)];
            $this->release($ptcId, $s2, 10)->assertSessionHas('success');
            $this->assertEqualsWithDelta($before[0] + 10, $usable($orders[0]->order_id), 0.001);
            $this->assertEqualsWithDelta($before[1] + ($orderId ? 0 : 10), $usable($orders[1]->order_id), 0.001);
        }
    }

    public function test_references_stage_moves_and_current_stage(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $repository = app(PtcStockRepository::class);

        // Stage 1 stock -> issued for Stage 2 -> received into Stage 2
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
        $stages = $repository->productStages($ptcId);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');
        $r1 = (int) Stock::where('issue_id', $ptcId)->max('stock_id');

        // New issuance defaults to the stage after the current one (Stage 2 -> Stage 3)
        $this->assertSame($s3, (int) $repository->nextStageId(Stock::find($ptcId), $stages));
        $this->assertSame([$s2, $s3], $repository->issueStages(Stock::find($ptcId), $stages)->pluck('head_id')->map(fn ($id) => (int) $id)->all());

        // Stage 2 PTC stock -> issued for Stage 3 -> received into Stage 3
        $this->issue($ptcId, $s3, [$this->productRow(10, $s2, 'ptc')])->assertSessionHas('success');
        $i2 = $this->latestIssuance($ptcId);
        $this->receive($ptcId, $i2, [$this->receiveProductRow(4, $s3)])->assertSessionHas('success');
        $r2 = (int) Stock::where('issue_id', $i2)->max('stock_id');

        // Stored numbers skip the master (I002 is stored as -001); display numbers do not
        $this->assertStringEndsWith('-001', Stock::find($i2)->stock_no);
        $refs = $repository->references($ptcId);
        $this->assertSame(['I001', 'R1-I001', 'I002', 'R1-I002'], [$refs[$ptcId], $refs[$r1], $refs[$i2], $refs[$r2]]);
        $this->get(route('ptc.show', $ptcId))->assertOk()->assertSee('/ R1-I002');

        // Every movement reads From -> To
        $moves = $repository->movementStages($ptcId);
        $this->assertSame(['from' => [$s1], 'to' => [$s2]], $this->moveStageIds($moves[$ptcId]));
        $this->assertSame(['from' => [$s1], 'to' => [$s2]], $this->moveStageIds($moves[$r1]));
        $this->assertSame(['from' => [$s2], 'to' => [$s3]], $this->moveStageIds($moves[$i2]));
        $this->assertSame(['from' => [$s2], 'to' => [$s3]], $this->moveStageIds($moves[$r2]));
        $this->assertSame(['Received into PTC stock'], array_column($moves[$r2]['to'], 'note'));

        // Current Stage moved to Stage 3 and never moves back for re-work at an earlier stage
        $this->assertSame($s3, (int) Stock::find($ptcId)->current_stage_id);
        $this->issue($ptcId, $s2, [$this->materialRow(1)])->assertSessionHas('success');
        $this->assertSame($s3, (int) Stock::find($ptcId)->current_stage_id);

        // "Show all": any of the product's stages can be received into for a manual flow,
        // but not a stage that is not one of the product's stages
        $this->receive($ptcId, $i2, [$this->receiveProductRow(1, $s2)])->assertSessionHas('success');
        $otherHead = (int) DB::table('heads')->whereNotIn('head_id', $stages->pluck('head_id')->push(Stock::STAGE_REJECTED))->value('head_id');
        $this->receive($ptcId, $i2, [$this->receiveProductRow(1, $otherHead)])->assertSessionHas('fails');
    }

    /**
     * Rejected pieces sent back for re-work: the printed card keeps QTY at the first-time quantity,
     * shows the repeated pieces under Re-Work on every stage they go through again, and counts
     * each passed piece once.
     */
    public function test_rejected_pieces_are_reworked_and_shown_on_the_card(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $rejected = Stock::STAGE_REJECTED;
        $repository = app(PtcStockRepository::class);
        $generalBefore = $this->generalProductStock();
        $ptcId = $this->createPtc($s1, [$this->productRow(100, $s1)]);
        $card = fn () => $repository->stageCard(Stock::find($ptcId))->keyBy('head_id')
            ->map(fn ($row) => [(float) $row->issued, (float) $row->rework, (float) $row->rejected, (float) $row->passed]);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(100, $s2)])->assertSessionHas('success');
        $this->issue($ptcId, $s3, [$this->productRow(100, $s2, 'ptc')])->assertSessionHas('success');
        $this->receive($ptcId, $this->latestIssuance($ptcId), [$this->receiveProductRow(90, $s3), $this->receiveProductRow(10, $rejected)])->assertSessionHas('success');
        $this->assertSame([100.0, 0.0, 0.0, 100.0], $card()[$s2]);
        $this->assertSame([100.0, 0.0, 10.0, 90.0], $card()[$s3]);

        // The PTC page offers the re-work; the form lists Rejected and defaults to the stage rejected at
        $this->get(route('ptc.show', $ptcId))->assertOk()->assertSee('Send for Re-Work');
        $form = $this->get(route('ptc.issue.form', ['id' => $ptcId, 'source' => 'ptc', 'stage' => $rejected]))->assertOk()
            ->assertSee('<option value="'.$rejected.'">Rejected</option>', false);
        $this->assertSame($s3, (int) $form->viewData('defaultIssueFor'));

        // Back to Stage 2 (not the stage it failed at), more than is rejected is refused
        $this->issue($ptcId, $s2, [$this->productRow(11, $rejected, 'ptc')])->assertSessionHas('fails');
        $this->issue($ptcId, $s2, [$this->productRow(10, $rejected, 'ptc')])->assertSessionHas('success');
        $rework = $this->latestIssuance($ptcId);
        $this->assertSame([100.0, 10.0, 0.0, 90.0], $card()[$s2], '10 pieces are being re-worked');
        $this->assertVirtual($ptcId, [$rejected => 0, $s3 => 90]);
        $this->receive($ptcId, $rework, [$this->receiveProductRow(10, $s2)])->assertSessionHas('success');
        $this->issue($ptcId, $s3, [$this->productRow(10, $s2, 'ptc')])->assertSessionHas('success');
        $second = $this->latestIssuance($ptcId);
        $this->receive($ptcId, $second, [$this->receiveProductRow(10, $s3)])->assertSessionHas('success');

        $this->assertSame([100.0, 10.0, 0.0, 100.0], $card()[$s2]);
        $this->assertSame([100.0, 10.0, 10.0, 100.0], $card()[$s3]);
        $this->assertSame([$rework => 10.0, $second => 10.0], $repository->pieceFlow($ptcId, $repository->productStages($ptcId))->reworkByIssuance());
        $this->get(route('ptc.show', $ptcId))->assertOk()->assertSee('Re-Work 10.00');
        $this->get(route('ptc.print', $ptcId))->assertOk();

        // Good pieces sent back, some rejected a second time, and released stock keeps its result
        $this->issue($ptcId, $s3, [$this->productRow(5, $s3, 'ptc')])->assertSessionHas('success');
        $this->receive($ptcId, $this->latestIssuance($ptcId), [$this->receiveProductRow(3, $s3), $this->receiveProductRow(2, $rejected)])->assertSessionHas('success');
        $this->assertSame([100.0, 15.0, 12.0, 98.0], $card()[$s3]);
        $this->release($ptcId, $s3, 98)->assertSessionHas('success');
        $this->release($ptcId, $rejected, 2)->assertSessionHas('success');
        $this->assertSame([100.0, 15.0, 12.0, 98.0], $card()[$s3]);
        $this->assertGeneralDelta($generalBefore, ["{$this->pt}_{$s1}" => -100, "{$this->pt}_{$s3}" => 98, "{$this->pt}_{$rejected}" => 2]);
    }

    /** Only part of the rejected pieces re-worked: the fresh pieces stay first-time work. */
    public function test_partial_rework_does_not_mark_fresh_pieces(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $rejected = Stock::STAGE_REJECTED;
        $ptcId = $this->createPtc($s1, [$this->productRow(100, $s1)]);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(80, $s2), $this->receiveProductRow(20, $rejected)])->assertSessionHas('success');
        $this->issue($ptcId, $s2, [$this->productRow(5, $rejected, 'ptc')])->assertSessionHas('success');
        $this->receive($ptcId, $this->latestIssuance($ptcId), [$this->receiveProductRow(5, $s2)])->assertSessionHas('success');
        $this->issue($ptcId, $s3, [$this->productRow(85, $s2, 'ptc')])->assertSessionHas('success');

        $card = app(PtcStockRepository::class)->stageCard(Stock::find($ptcId))->keyBy('head_id');
        $this->assertSame([100.0, 5.0, 20.0, 85.0], [(float) $card[$s2]->issued, (float) $card[$s2]->rework, (float) $card[$s2]->rejected, (float) $card[$s2]->passed]);
        $this->assertSame([85.0, null], [(float) $card[$s3]->issued, $card[$s3]->rework], 'these pieces reach Stage 3 for the first time');
    }

    /** Old PTCs: the initial issuance may be for a stage before its stock's stage; it is still first-time work. */
    public function test_initial_issuance_is_never_rework(): void
    {
        [$s1, $s2] = $this->stages;
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s2)]);
        DB::table('stocks')->where('stock_id', $ptcId)->update(['issue_for' => $s1, 'start_stage_id' => null]);

        $row = app(PtcStockRepository::class)->stageCard(Stock::find($ptcId))->firstWhere('head_id', $s1);
        $this->assertSame([10.0, null], [(float) $row->issued, $row->rework]);
    }

    /** Stage ids of a movement's from/to endpoints, resolved by name. */
    /**
     * A component's stock sits at the component's own stage, which the PTC product does not
     * have: issuing it must take it from there, not look for it at the PTC's stage.
     */
    public function test_component_is_issued_from_its_own_stage(): void
    {
        [$s1, $s2] = $this->stages;
        $component = DB::table('product_types')->whereNotIn('product_type_id', [$this->pt, $this->componentPt])->value('product_type_id');
        $componentStage = (int) DB::table('heads')->whereNotIn('head_id', array_merge($this->stages, [Stock::STAGE_REJECTED]))->value('head_id');
        StockItem::create([
            'stock_id' => 1, 'product_type_id' => $component, 'material_id' => 0, 'quantity' => 30,
            'stage_id' => $componentStage, 'work_logs' => '0', 'work_wages' => '0', 'created_by' => auth()->id(),
        ]);
        $row = fn (float $qty) => ['quantity' => $qty, 'product_type_id' => $this->pt, 'material_id' => 0, 'stage_id' => 0, 'component_id' => $component, 'source' => 'general'];
        $componentLines = fn (int $stockId) => StockItem::where('stock_id', $stockId)->where('component_product_type_id', $component)
            ->get(['stage_id', 'quantity'])->map(fn ($line) => [(int) $line->stage_id, (float) $line->quantity])->all();

        // Issued from its own stage
        $ptcId = $this->createPtc($s1, [$this->materialRow(1)]);
        $this->issue($ptcId, $s2, [$row(20)])->assertSessionHas('success');
        $this->assertSame([[$componentStage, 20.0]], $componentLines($this->latestIssuance($ptcId)));

        // Only 10 left: more is refused with a clear message, nothing saved
        $issuances = Stock::where('ptc_id', $ptcId)->count();
        $this->issue($ptcId, $s2, [$row(11)])->assertSessionHas('fails');
        $this->assertSame($issuances, Stock::where('ptc_id', $ptcId)->count());

        // Creating a PTC with the component takes it from the same stage
        $secondPtcId = $this->createPtc($s1, [$this->materialRow(1), $row(10)]);
        $this->assertSame([[$componentStage, 10.0]], $componentLines($secondPtcId));
    }

    /**
     * Started from raw materials: the first issuance is for the start stage itself and is received
     * there; a PTC started from stock still works from the stage after its start (unchanged).
     */
    public function test_raw_material_ptc_works_at_its_start_stage(): void
    {
        [$s1, $s2, $s3] = $this->stages;

        $ptcId = $this->createPtc($s1, [$this->materialRow(5)], $s3, Stock::START_FROM_MATERIALS);
        $ptc = Stock::find($ptcId);
        $this->assertSame(Stock::START_FROM_MATERIALS, $ptc->start_from);
        $this->assertSame([$s1, $s1, $s1], [(int) $ptc->start_stage_id, (int) $ptc->issue_for, (int) $ptc->current_stage_id]);
        $this->assertSame($s2, (int) $ptc->next_stage_id);
        $this->assertSame([$s1, $s2, $s3], app(PtcStockRepository::class)->issueStages($ptc, collect($this->stages)->map(fn ($id) => (object) ['head_id' => $id, 'name' => (string) $id]))->pluck('head_id')->map(fn ($id) => (int) $id)->all());

        // The start stage is a work stage: received into it, and more can be issued for it
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(5, $s1)])->assertSessionHas('success');
        $this->assertVirtual($ptcId, [$s1 => 5]);
        $this->issue($ptcId, $s1, [$this->materialRow(1)])->assertSessionHas('success');
        $summary = $this->stageSummary(Stock::find($ptcId));
        $this->assertNotSame('start', $summary['stages'][0]->status);
        $this->assertSame('Raw Materials', app(PtcStockRepository::class)->movementStages($ptcId)[$ptcId]['from'][0]['label']);

        // Started from stock (the default): unchanged - Stage 1 stock is issued for Stage 2
        $stockPtc = Stock::find($this->createPtc($s1, [$this->productRow(5, $s1)], $s3, Stock::START_FROM_STOCK));
        $this->assertSame([$s2, $s2], [(int) $stockPtc->issue_for, (int) $stockPtc->current_stage_id]);
        $this->issue($stockPtc->stock_id, $s1, [$this->materialRow(1)])->assertSessionHas('fails');
        $this->assertSame('start', $this->stageSummary($stockPtc)['stages'][0]->status);
    }

    private function moveStageIds(array $move): array
    {
        $ids = DB::table('heads')->whereIn('head_id', $this->stages)->pluck('head_id', 'name');

        return [
            'from' => array_map(fn ($point) => (int) $ids[$point['label']], $move['from']),
            'to' => array_map(fn ($point) => (int) $ids[$point['label']], $move['to']),
        ];
    }

    public function test_editing_ptc_keeps_item_keys(): void
    {
        [$s1] = $this->stages;
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1), $this->materialRow(3)]);
        $before = StockItem::where('stock_id', $ptcId)->orderBy('stock_item_id')->get(['stock_item_id', 'product_type_id', 'stage_id']);

        // editPTC posts material rows with product_type_id = 0 and stage_id = 0
        $this->put(route('ptc.update', $ptcId), [
            'stock_date' => now()->toDateString(),
            'table_name' => 'employee',
            'employee_id' => $this->employeeId,
            'description' => '[QTY:10]',
            'quantity' => [10, 3],
            'product_type_id' => [$this->pt, 0],
            'material_id' => [0, $this->materialId],
            'stage_id' => [$s1, 0],
            'component_id' => ['', ''],
        ])->assertSessionHas('success');

        $after = StockItem::where('stock_id', $ptcId)->orderBy('stock_item_id')->get(['stock_item_id', 'product_type_id', 'stage_id']);
        $this->assertEquals($before->toArray(), $after->toArray());
    }

    public function test_ptc_pages_render(): void
    {
        [$s1, $s2] = $this->stages;
        $ptcId = $this->createPtc($s1, [$this->productRow(10, $s1)]);
        $this->receive($ptcId, $ptcId, [$this->receiveProductRow(6, $s2)]);
        $this->release($ptcId, $s2, 2);

        foreach (Stock::where('is_ptc_master', 1)->pluck('stock_id') as $id) {
            $this->get(route('ptc.show', $id))->assertOk();
            $this->get(route('ptc.print', $id))->assertOk();
            $this->get(route('ptc.issue.form', ['id' => $id, 'source' => 'ptc', 'stage' => $s2]))->assertStatus(Stock::find($id)->stock_status != Stock::STATUS_PTC_IN_PROGRESS ? 302 : 200);
            foreach (app(PtcStockRepository::class)->issuanceBalances($id) as $issuanceId => $balance) {
                $response = $this->get(route('ptc.receive.issuance', [$id, $issuanceId]));
                $balance['can_receive'] && Stock::find($id)->stock_status == Stock::STATUS_PTC_IN_PROGRESS
                    ? $response->assertOk()
                    : $response->assertRedirect();
            }
        }

        $this->get(route('ptc.show', $ptcId))->assertSee('PTC Stock')->assertSee('Release to Stock')->assertSee('Released to Stock')
            ->assertSee('Close PTC (stop early)')->assertDontSee('Issue for Stage')->assertDontSee('Receive from Stage');
        $this->get(route('ptc'))->assertOk();
    }

    // ------------------------------------------------------------------

    private function createPtc(int $startStage, array $rows, ?int $endStage = null, ?string $startFrom = null): int
    {
        $this->post(route('ptc.store'), array_merge([
            'start_from' => $startFrom,
            'stock_no' => app(StockRepository::class)->ptcRefNo().'T',
            'stock_date' => now()->toDateString(),
            'ptc_product_type_id' => $this->pt,
            'start_stage_id' => $startStage,
            'end_stage_id' => $endStage ?? $this->stages[2],
            'order_id' => 0,
            'table_name' => 'employee',
            'employee_id' => $this->employeeId,
            'product_quantity' => 100,
        ], $this->columns($rows, ['quantity', 'product_type_id', 'material_id', 'stage_id', 'component_id'])));

        return (int) Stock::where('is_ptc_master', 1)->max('stock_id');
    }

    private function issue(int $ptcId, int $issueFor, array $rows)
    {
        return $this->post(route('ptc.issue.store', $ptcId), array_merge([
            'stock_date' => now()->toDateString(),
            'issue_for' => $issueFor,
            'table_name' => 'employee',
            'employee_id' => $this->employeeId,
        ], $this->columns($rows, ['quantity', 'product_type_id', 'material_id', 'stage_id', 'component_id', 'source'])));
    }

    private function receive(int $ptcId, int $issuanceId, array $rows)
    {
        return $this->post(route('ptc.receive.store', $ptcId), array_merge([
            'issue_id' => $issuanceId,
            'stock_date' => now()->toDateString(),
            'table_name' => 'employee',
            'employee_id' => $this->employeeId,
        ], $this->columns($rows, ['r_quantity', 'r_product_type_id', 'r_material_id', 'r_stage_id', 'r_work_logs', 'r_component_product_type_id'])));
    }

    private function release(int $ptcId, int $stageId, float $quantity)
    {
        return $this->post(route('ptc.release', $ptcId), [
            'product_type_id' => $this->pt,
            'stage_id' => $stageId,
            'quantity' => $quantity,
            'stock_date' => now()->toDateString(),
        ]);
    }

    private function productRow(float $qty, int $stage, string $source = 'general'): array
    {
        return ['quantity' => $qty, 'product_type_id' => $this->pt, 'material_id' => 0, 'stage_id' => $stage, 'component_id' => '', 'source' => $source];
    }

    private function materialRow(float $qty): array
    {
        return ['quantity' => $qty, 'product_type_id' => 0, 'material_id' => $this->materialId, 'stage_id' => 0, 'component_id' => '', 'source' => 'general'];
    }

    private function componentRow(float $qty): array
    {
        return ['quantity' => $qty, 'product_type_id' => $this->pt, 'material_id' => 0, 'stage_id' => 0, 'component_id' => $this->componentPt, 'source' => 'general'];
    }

    private function receiveProductRow(float $qty, int $stage): array
    {
        return ['r_quantity' => $qty, 'r_product_type_id' => $this->pt, 'r_material_id' => 0, 'r_stage_id' => $stage, 'r_work_logs' => '0', 'r_component_product_type_id' => ''];
    }

    private function receiveMaterialRow(float $qty): array
    {
        return ['r_quantity' => $qty, 'r_product_type_id' => $this->pt, 'r_material_id' => $this->materialId, 'r_stage_id' => 0, 'r_work_logs' => '0', 'r_component_product_type_id' => ''];
    }

    /** A component returned unused (stage 0 = back to its issued stage) or damaged (Rejected stage). */
    private function receiveComponentRow(float $qty, int $stage = 0): array
    {
        return ['r_quantity' => $qty, 'r_product_type_id' => 0, 'r_material_id' => 0, 'r_stage_id' => $stage, 'r_work_logs' => '0', 'r_component_product_type_id' => $this->componentPt];
    }

    /** Turn row arrays into the parallel "name[]" arrays the forms post. */
    private function columns(array $rows, array $names): array
    {
        $data = [];
        foreach ($names as $name) {
            $data[$name] = array_column($rows, $name);
        }

        return $data;
    }

    private function latestIssuance(int $ptcId): int
    {
        return (int) Stock::where('ptc_id', $ptcId)->where('stock_type', 2)->max('stock_id');
    }

    private function balance(int $ptcId, int $issuanceId): array
    {
        return app(PtcStockRepository::class)->issuanceBalances($ptcId)->get($issuanceId);
    }

    private function stageSummary(Stock $ptc): array
    {
        $stages = collect($this->stages)->map(fn ($id) => (object) ['head_id' => $id, 'name' => (string) $id]);

        return app(PtcStockRepository::class)->stageSummary($ptc, $stages);
    }

    private function assertVirtual(int $ptcId, array $expected): void
    {
        $available = app(PtcStockRepository::class)->virtualAvailableMap($ptcId);
        foreach ($expected as $stage => $qty) {
            $this->assertEqualsWithDelta($qty, $available["{$this->pt}_{$stage}"] ?? 0, 0.0001, "PTC stock at stage {$stage}");
        }
    }

    /** General product stock (the /stock page calculation) keyed "pt_stage" => in - out. */
    private function generalProductStock(): array
    {
        return app(StockItemRepository::class)->pStock()
            ->mapWithKeys(fn ($row) => [$row->product_type_id.'_'.$row->stage_id => $row->stockIn - $row->stockOut])
            ->all();
    }

    private function generalMaterialStock(): array
    {
        return app(StockItemRepository::class)->stock()
            ->mapWithKeys(fn ($row) => [$row->material_id => $row->total_received - $row->total_returned + $row->stockIn - $row->stockOut])
            ->all();
    }

    private function generalComponentStock(): array
    {
        $totals = [];
        foreach (app(StockItemRepository::class)->pStock() as $row) {
            $totals[$row->product_type_id] = ($totals[$row->product_type_id] ?? 0) + $row->stockIn - $row->stockOut;
        }

        return $totals;
    }

    /** Every product/stage balance equals the baseline plus exactly the expected deltas. */
    private function assertGeneralDelta(array $before, array $expected): void
    {
        $after = $this->generalProductStock();
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            if (str_starts_with($key, $this->componentPt.'_')) {
                continue; // component balance is asserted separately
            }
            $delta = ($after[$key] ?? 0) - ($before[$key] ?? 0);
            $this->assertEqualsWithDelta($expected[$key] ?? 0, $delta, 0.0001, "general stock change at {$key}");
        }
    }
}
