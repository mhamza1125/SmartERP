<?php

namespace Tests\Feature;

use App\Models\StockItem;
use App\Models\User;
use App\Repositories\StockBatchRepository;
use App\Repositories\StockItemRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Opening stock on Add / Edit Product and Add / Edit Material: after a save, what is stored
 * (stocks row 1 lines), what the stock figures count and what the OPEN batch holds are exactly
 * the rows of the form. Editing, removing and re-adding rows never leaves an old line behind.
 */
class OpeningStockEditTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int> two active size heads */
    private array $sizes;

    /** @var array<int> three active stage heads */
    private array $stages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        $this->sizes = DB::table('heads')->where('head_type_id', 1)->where('head_status', 1)->orderBy('head_id')->limit(2)->pluck('head_id')->all();
        $this->stages = DB::table('heads')->where('head_type_id', 12)->where('head_status', 1)->orderBy('head_id')->limit(3)->pluck('head_id')->all();
        $this->assertCount(2, $this->sizes);
        $this->assertCount(3, $this->stages);
    }

    // ---------------------------------------------------------------- helpers

    /** @param  array<array{0:int,1:int,2:float|string}>  $rows  [size, stage, quantity] */
    private function productForm(array $rows, array $sizes, array $extra = []): array
    {
        return array_merge([
            'category_id' => (int) DB::table('categories')->value('category_id'),
            'article_no' => 'ZZ-OPEN-'.uniqid(), 'name' => 'Opening stock test',
            'unit_id' => (int) DB::table('heads')->where('head_type_id', 4)->value('head_id'),
            'product_status' => 1,
            'size_id' => $sizes,
            'stage_ids' => $this->stages,
            'material_id' => [(int) DB::table('materials')->value('material_id')],
            'opening_stock_size_id' => array_column($rows, 0),
            'opening_stock_stage_id' => array_column($rows, 1),
            'opening_stock_quantity' => array_column($rows, 2),
        ], $extra);
    }

    private function createProduct(array $rows, ?array $sizes = null): int
    {
        $this->post(route('product.store'), $this->productForm($rows, $sizes ?? [$this->sizes[0]]))
            ->assertSessionHasNoErrors();

        return (int) DB::table('products')->max('product_id');
    }

    private function updateProduct(int $productId, array $rows, ?array $sizes = null)
    {
        $article = DB::table('products')->where('product_id', $productId)->value('article_no');

        return $this->from(route('product.edit', $productId))
            ->post(route('product.update', $productId), $this->productForm($rows, $sizes ?? [$this->sizes[0]], ['article_no' => $article]));
    }

    /** "size|stage" => qty of every stored opening line of the product (any size, ticked or not). */
    private function stored(int $productId): array
    {
        return DB::table('stock_items')
            ->join('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->where('product_types.product_id', $productId)
            ->where('stock_items.stock_id', 1)->where('stock_items.material_id', 0)
            ->get(['product_types.size_id', 'stock_items.stage_id', 'stock_items.quantity'])
            ->groupBy(fn ($r) => $r->size_id.'|'.$r->stage_id)
            ->map(fn ($g) => $g->count() > 1 ? 'DUPLICATE x'.$g->count() : (float) $g->first()->quantity)
            ->sortKeys()->all();
    }

    /** "size|stage" => stock the stock figures (pStock) count for the product. */
    private function counted(int $productId): array
    {
        $types = DB::table('product_types')->where('product_id', $productId)->pluck('size_id', 'product_type_id');

        return collect(app(StockItemRepository::class)->pStock($types->keys()->all()))
            ->filter(fn ($r) => abs((float) $r->stockIn - (float) $r->stockOut) > 0.0001)
            ->mapWithKeys(fn ($r) => [$types[$r->product_type_id].'|'.$r->stage_id => (float) $r->stockIn - (float) $r->stockOut])
            ->sortKeys()->all();
    }

    /** "size|stage" => balance of the product's OPEN batches. */
    private function openBatches(int $productId): array
    {
        $types = DB::table('product_types')->where('product_id', $productId)->pluck('size_id', 'product_type_id');
        $batches = DB::table('stock_batches')->whereIn('product_type_id', $types->keys())->where('source_type', 'opening')->pluck('product_type_id', 'batch_id');
        $repo = app(StockBatchRepository::class);

        return $batches->keys()
            ->flatMap(fn ($batchId) => $repo->balanceQuery(['batch_id' => $batchId])->get())
            ->filter(fn ($r) => abs((float) $r->balance) > 0.0001)
            ->mapWithKeys(fn ($r) => [$types[$batches[$r->batch_id]].'|'.$r->stage_id => (float) $r->balance])
            ->sortKeys()->all();
    }

    /** Stored, counted and batch figures all equal $expected ("size|stage" => qty). */
    private function assertOpening(int $productId, array $expected): void
    {
        $expected = array_map('floatval', $expected);
        ksort($expected);
        $this->assertSame($expected, $this->stored($productId), 'stored opening lines');
        $this->assertSame($expected, $this->counted($productId), 'stock figures');
        $this->assertSame($expected, $this->openBatches($productId), 'OPEN batch balances');
    }

    private function k(int $size, int $stage): string
    {
        return $size.'|'.$stage;
    }

    /** A stock-out of $qty from general stock, allocated to batches like a real issuance. */
    private function useProductStock(int $productId, int $sizeId, int $stageId, float $qty): void
    {
        $productTypeId = (int) DB::table('product_types')->where('product_id', $productId)->where('size_id', $sizeId)->value('product_type_id');
        $stockId = DB::table('stocks')->insertGetId(['stock_no' => 'ZZU-'.uniqid(), 'order_id' => 0, 'table_name' => 'employee', 'employee_id' => 0,
            'stock_type' => 2, 'stock_date' => '2026-01-05', 'stock_status' => 0, 'created_by' => 1]);
        DB::table('stock_items')->insert(['stock_id' => $stockId, 'product_type_id' => $productTypeId, 'material_id' => 0, 'quantity' => $qty,
            'stage_id' => $stageId, 'work_logs' => 0, 'work_wages' => 0, 'created_by' => 1]);
        app(StockBatchRepository::class)->allocateStockOut($stockId, [], []);
    }

    // ---------------------------------------------------------------- product

    /**
     * Regression: saved opening rows on Edit Product listed every size in the database instead of
     * only the sizes ticked under Sizes (new rows added in the browser were already right).
     */
    public function test_edit_page_opening_rows_offer_only_the_ticked_sizes(): void
    {
        $productId = $this->createProduct([[$this->sizes[0], $this->stages[0], 5]]);

        $html = $this->get(route('product.edit', $productId))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="opening_stock_size_id\[\]"[^>]*>(.*?)<\/select>/s', $html, $select), 'one saved opening row');
        preg_match_all('/<option value="(\d+)"/', $select[1], $options);

        $this->assertSame([(string) $this->sizes[0]], $options[1], 'only the ticked size, not the second active size');
    }

    public function test_changing_a_rows_stage_moves_its_stock(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100], [$z, $s3, 100]]);
        $this->assertOpening($id, [$this->k($z, $s1) => 100, $this->k($z, $s3) => 100]);

        $this->updateProduct($id, [[$z, $s2, 100], [$z, $s3, 100]])->assertSessionHasNoErrors();

        $this->assertOpening($id, [$this->k($z, $s2) => 100, $this->k($z, $s3) => 100]);
    }

    public function test_changing_a_rows_stage_onto_another_rows_stage_is_refused(): void
    {
        [$s1, $s2, $s3] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100], [$z, $s2, 100], [$z, $s3, 100]]);

        // Stage 1 row changed to Stage 2 while Stage 2 has a row: was stored as 200 at Stage 2
        $this->updateProduct($id, [[$z, $s2, 100], [$z, $s2, 100], [$z, $s3, 100]])
            ->assertSessionHasErrors('opening_stock_stage_id.1');

        $this->assertOpening($id, [$this->k($z, $s1) => 100, $this->k($z, $s2) => 100, $this->k($z, $s3) => 100]);
    }

    public function test_the_same_size_and_stage_twice_is_refused_on_add_product(): void
    {
        [$s1] = $this->stages;
        $z = $this->sizes[0];
        $before = DB::table('products')->count();

        $this->post(route('product.store'), $this->productForm([[$z, $s1, 100], [$z, $s1, 100]], [$z]))
            ->assertSessionHasErrors('opening_stock_stage_id.1');

        $this->assertSame($before, DB::table('products')->count());
    }

    public function test_removing_a_row_and_adding_another_stage_keeps_only_the_new_row(): void
    {
        [$s1, $s2] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100]]);

        $this->updateProduct($id, [[$z, $s2, 100]])->assertSessionHasNoErrors();
        $this->assertOpening($id, [$this->k($z, $s2) => 100]);

        // ... and back again: re-adding Stage 1 leaves nothing of Stage 2 behind
        $this->updateProduct($id, [[$z, $s1, 100]])->assertSessionHasNoErrors();
        $this->assertOpening($id, [$this->k($z, $s1) => 100]);
    }

    public function test_removing_every_row_removes_all_opening_stock(): void
    {
        [$s1, $s2] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100], [$z, $s2, 50]]);

        $this->updateProduct($id, [])->assertSessionHasNoErrors();

        $this->assertOpening($id, []);
    }

    public function test_changing_a_quantity_updates_the_same_line(): void
    {
        [$s1] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100]]);
        $types = DB::table('product_types')->where('product_id', $id)->pluck('product_type_id');
        $lineId = DB::table('stock_items')->where('stock_id', 1)->whereIn('product_type_id', $types)->value('stock_item_id');

        $this->updateProduct($id, [[$z, $s1, 75.5]])->assertSessionHasNoErrors();

        $this->assertOpening($id, [$this->k($z, $s1) => 75.5]);
        $this->assertSame(75.5, (float) DB::table('stock_items')->where('stock_item_id', $lineId)->value('quantity'));
    }

    public function test_a_row_on_a_size_no_longer_ticked_is_refused_and_removing_it_deletes_the_stock(): void
    {
        [$s1] = $this->stages;
        [$z1, $z2] = $this->sizes;
        $id = $this->createProduct([[$z1, $s1, 100], [$z2, $s1, 40]], [$z1, $z2]);
        $this->assertOpening($id, [$this->k($z1, $s1) => 100, $this->k($z2, $s1) => 40]);

        // Size 2 unticked, its row kept: refused (the row used to vanish while its stock stayed)
        $this->updateProduct($id, [[$z1, $s1, 100], [$z2, $s1, 40]], [$z1])->assertSessionHasErrors('opening_stock_size_id.1');
        $this->assertOpening($id, [$this->k($z1, $s1) => 100, $this->k($z2, $s1) => 40]);

        $this->updateProduct($id, [[$z1, $s1, 100]], [$z1])->assertSessionHasNoErrors();
        $this->assertOpening($id, [$this->k($z1, $s1) => 100]);
    }

    public function test_a_row_on_a_stage_not_ticked_is_refused(): void
    {
        [$s1] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100]]);
        $other = (int) DB::table('heads')->where('head_type_id', 12)->whereNotIn('head_id', $this->stages)->value('head_id');

        $this->updateProduct($id, [[$z, $other, 100]])->assertSessionHasErrors('opening_stock_stage_id.0');
        $this->assertOpening($id, [$this->k($z, $s1) => 100]);
    }

    public function test_used_opening_stock_cannot_be_removed_or_lowered_below_what_was_used(): void
    {
        [$s1, $s2] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100]]);
        $this->useProductStock($id, $z, $s1, 30);

        // Moving all 100 to Stage 2 would leave Stage 1 at -30
        $this->updateProduct($id, [[$z, $s2, 100]])->assertSessionHas('fails', fn ($m) => str_contains($m, 'already used'));
        $this->assertSame([$this->k($z, $s1) => 100.0], $this->stored($id));

        $this->updateProduct($id, [[$z, $s1, 20]])->assertSessionHas('fails');
        $this->assertSame([$this->k($z, $s1) => 100.0], $this->stored($id));

        // Down to exactly what was used is fine
        $this->updateProduct($id, [[$z, $s1, 30], [$z, $s2, 70]])->assertSessionMissing('fails')->assertSessionHasNoErrors();
        $this->assertSame([$this->k($z, $s1) => 30.0, $this->k($z, $s2) => 70.0], $this->stored($id));
        $this->assertSame([$this->k($z, $s2) => 70.0], $this->counted($id));
    }

    public function test_older_duplicate_lines_are_merged_into_one(): void
    {
        [$s1] = $this->stages;
        $z = $this->sizes[0];
        $id = $this->createProduct([[$z, $s1, 100]]);
        $productTypeId = (int) DB::table('product_types')->where('product_id', $id)->value('product_type_id');
        // a second line for the same size and stage, as earlier saves could leave
        StockItem::create(['stock_id' => 1, 'product_type_id' => $productTypeId, 'material_id' => 0, 'quantity' => 100,
            'stage_id' => $s1, 'work_logs' => '0', 'work_wages' => '0', 'created_by' => 1]);

        $this->updateProduct($id, [[$z, $s1, 100]])->assertSessionHasNoErrors();

        $this->assertOpening($id, [$this->k($z, $s1) => 100]);
    }

    // ---------------------------------------------------------------- material

    private function materialForm(float|int|string $quantity, array $extra = []): array
    {
        return array_merge([
            'material_no' => 'ZZM-'.uniqid(),
            'material_type_id' => (int) DB::table('heads')->where('head_type_id', 10)->value('head_id'),
            'vendor_id' => (int) DB::table('vendors')->value('vendor_id'),
            'unit_id' => (int) DB::table('heads')->where('head_type_id', 4)->value('head_id'),
            'name' => 'Opening stock material',
            'quantity' => $quantity,
        ], $extra);
    }

    /** @return array{0:int,1:string} material id, material no */
    private function createMaterial(float $quantity): array
    {
        $this->post(route('material.store'), $this->materialForm($quantity))->assertSessionHasNoErrors();
        $id = (int) DB::table('materials')->max('material_id');

        return [$id, DB::table('materials')->where('material_id', $id)->value('material_no')];
    }

    private function materialOpening(int $materialId): array
    {
        return DB::table('stock_items')->where('stock_id', 1)->where('material_id', $materialId)
            ->pluck('quantity')->map(fn ($q) => (float) $q)->all();
    }

    public function test_material_opening_stock_is_one_line_that_follows_the_form(): void
    {
        [$id, $no] = $this->createMaterial(100);
        $this->assertSame([100.0], $this->materialOpening($id));

        $this->post(route('material.update', $id), $this->materialForm(60.25, ['material_no' => $no]))->assertSessionHasNoErrors();
        $this->assertSame([60.25], $this->materialOpening($id));
        $this->assertEqualsWithDelta(60.25, app(StockItemRepository::class)->materialStock($id), 0.0001);

        $this->post(route('material.update', $id), $this->materialForm(0, ['material_no' => $no]))->assertSessionHasNoErrors();
        $this->assertSame([0.0], $this->materialOpening($id));

        // blank / negative / 3 decimals are refused (they used to be saved unchecked)
        foreach (['', -5, 1.234] as $bad) {
            $this->post(route('material.update', $id), $this->materialForm($bad, ['material_no' => $no]))->assertSessionHasErrors('quantity');
        }
        $this->assertSame([0.0], $this->materialOpening($id));
    }

    public function test_material_opening_stock_cannot_go_below_what_was_used(): void
    {
        [$id, $no] = $this->createMaterial(100);
        $stockId = DB::table('stocks')->insertGetId(['stock_no' => 'ZZU-'.uniqid(), 'order_id' => 0, 'table_name' => 'employee', 'employee_id' => 0,
            'stock_type' => 2, 'stock_date' => '2026-01-05', 'stock_status' => 0, 'created_by' => 1]);
        DB::table('stock_items')->insert(['stock_id' => $stockId, 'product_type_id' => 0, 'material_id' => $id, 'quantity' => 40,
            'stage_id' => 0, 'work_logs' => 0, 'work_wages' => 0, 'created_by' => 1]);

        $this->post(route('material.update', $id), $this->materialForm(30, ['material_no' => $no]))
            ->assertSessionHas('fails', fn ($m) => str_contains($m, 'already used'));
        $this->assertSame([100.0], $this->materialOpening($id));

        $this->post(route('material.update', $id), $this->materialForm(40, ['material_no' => $no]))->assertSessionMissing('fails');
        $this->assertSame([40.0], $this->materialOpening($id));
    }

    public function test_material_older_duplicate_line_is_merged(): void
    {
        [$id, $no] = $this->createMaterial(100);
        DB::table('stock_items')->insert(['stock_id' => 1, 'product_type_id' => 0, 'material_id' => $id, 'quantity' => 100,
            'stage_id' => 0, 'work_logs' => 0, 'work_wages' => 0, 'created_by' => 1]);

        $this->post(route('material.update', $id), $this->materialForm(100, ['material_no' => $no]))->assertSessionHasNoErrors();
        $this->assertSame([100.0], $this->materialOpening($id));
    }
}
