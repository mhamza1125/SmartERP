<?php

namespace App\Http\Controllers;

use App\Exceptions\StockBatchException;
use App\Models\Product;
use App\Models\PartyPrice;
use App\Models\Purchase;
use App\Repositories\PartyPriceRepository;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Repositories\HeadRepository;
use App\Http\Requests\HeadRequest;
use App\Http\Requests\ProductRequest;
use App\Repositories\ImageRepository;
use App\Repositories\ProductRepository;
use App\Repositories\PurchaseItemRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\ProductCostRepository;
use App\Repositories\ProductTypeRepository;
use App\Repositories\ProductMaterialRepository;

class ProductController extends Controller
{
    protected $headRepository;

    protected $imageRepository;

    protected $productRepository;

    protected $categoryRepository;

    protected $materialRepository;

    protected $stockItemRepository;

    protected $productTypeRepository;

    protected $productCostRepository;

    protected $productMaterialRepository;

    public function __construct(
        HeadRepository $headRepository,
        ImageRepository $imageRepository,
        ProductRepository $productRepository,
        StockItemRepository $stockItemRepository,
        CategoryRepository $categoryRepository,
        MaterialRepository $materialRepository,
        ProductTypeRepository $productTypeRepository,
        ProductCostRepository $productCostRepository,
        ProductMaterialRepository $productMaterialRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->headRepository = $headRepository;
        $this->imageRepository = $imageRepository;
        $this->productRepository = $productRepository;
        $this->categoryRepository = $categoryRepository;
        $this->materialRepository = $materialRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->productTypeRepository = $productTypeRepository;
        $this->productCostRepository = $productCostRepository;
        $this->productMaterialRepository = $productMaterialRepository;
    }

    public function index()
    {
        $this->authorize('access', Product::class);
        $product = $this->productRepository->all();

        return view('product', [
            'product' => $product,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Product::class);
        $category = $this->categoryRepository->all();
        $size = $this->headRepository->get('1');
        $unit = $this->headRepository->get('4');
        $stage = $this->headRepository->get('12');
        $material = $this->materialRepository->all();
        $productTypes = $this->productRepository->activeTypes();

        return view('addProduct', [
            'category' => $category,
            'material' => $material,
            'stage' => $stage,
            'size' => $size,
            'unit' => $unit,
            'productTypes' => $productTypes,
        ]);
    }

    public function store(ProductRequest $request)
    {
        $this->authorize('create', Product::class);
        $validatedData = $request->validated();
        $materialIds = $request->input('material_id');
        $validatedData['material_id'] = $materialIds ? implode('|', $materialIds) : '0';
        $stageIds = $request->input('stage_ids');
        $validatedData['stage_ids'] = $stageIds ? implode('|', $stageIds) : '0';
        $getId = $this->productRepository->store($validatedData);

        // Store product types (sizes)
        $productTypeIds = [];
        foreach ($request->input('size_id') as $size_id) {
            $productType = ['product_id' => $getId, 'size_id' => $size_id];
            $productTypeId = $this->productTypeRepository->store($productType);
            $productTypeIds[] = $productTypeId;
        }

        // Opening stock: one line per size and stage (a new product has none yet)
        $this->stockItemRepository->syncProductOpeningStock($getId, $request->openingStock());

        // Store product components (other products used in manufacturing)
        $componentProductTypeIds = $request->input('component_product_type_id', []);
        $componentQuantities = $request->input('component_quantity', []);

        if (!empty($componentProductTypeIds)) {
            foreach ($productTypeIds as $productTypeId) {
                // Store product components for each size variant
                $this->productMaterialRepository->updateProductComponents(
                    $productTypeId,
                    $componentProductTypeIds,
                    $componentQuantities
                );
            }
        }

        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'product', 'products', $getId);
            }
        }
        if ($request->hasFile('file')) {
            foreach ($request->file('file') as $key => $file) {
                $title = $request->input('file_title')[$key] ?? null;
                $this->storeFile($file, 'product_file', 'products', $getId, $title);
            }
        }

        return redirect()->route('product.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    // Quick-add size from the Add/Edit Product modal. Authorized by product
    // permissions so users who can create/edit products don't also need heads_create.
    public function storeSize(HeadRequest $request)
    {
        abort_unless(
            $request->user()->can('create', Product::class) || $request->user()->can('edit', Product::class),
            403
        );
        $validatedData = $request->validated();
        $validatedData['head_type_id'] = 1; // Sizes only

        if ($this->headRepository->duplicate($validatedData)) {
            return response()->json(['success' => false, 'message' => 'Size already exists'], 422);
        }
        $headId = $this->headRepository->store($validatedData);

        return response()->json(['success' => true, 'head_id' => $headId, 'message' => 'Size created successfully']);
    }

    public function show($id, PurchaseItemRepository $purchaseItemRepository, PartyPriceRepository $partyPriceRepository)
    {
        $this->authorize('show', Product::class);
        $product = $this->productRepository->get($id);
        $size = $this->productTypeRepository->active($id);
        $image = $this->imageRepository->image('products', $id);
        $file = $this->imageRepository->file('products', $id);
        $pcost = $this->productCostRepository->get($id);
        $pWages = $pcost->where('table_name', 'general')->sum('amount');
        $totalMaterial = $this->productMaterialRepository->times($id);
        $getMaterial = $this->productMaterialRepository->getAll($id);
        $material = $this->materialRepository->getMaterial($product['material_id']);
        $stage = $this->headRepository->getStage($product['stage_ids']);
        $openingStock = $this->productRepository->getOpeningStock($id);

        // Get product components for the first product type (they're the same for all sizes)
        $productComponents = collect();
        if ($size->count() > 0) {
            $productComponents = $this->productMaterialRepository->getProductComponents($size->first()->product_type_id);
        }

        return view('productInfo', [
            'product' => $product,
            'size' => $size,
            'image' => $image,
            'file' => $file,
            'pcost' => $pcost,
            'pWages' => $pWages,
            'totalMaterial' => $totalMaterial,
            'countMaterial' => $totalMaterial->count(),
            'getMaterial' => $getMaterial,
            'material' => $material,
            'stage' => $stage,
            'openingStock' => $openingStock,
            'productComponents' => $productComponents,
            'purchasePriceHistory' => $purchaseHistory = $purchaseItemRepository->productPriceHistory($id),
            'vendorComparison' => $purchaseItemRepository->vendorComparison($purchaseHistory),
            // Buying prices (purchase module users). Selling prices are set / shown on the customer page
            'vendorPrices' => auth()->user()->can('access', Purchase::class)
                ? $partyPriceRepository->section(PartyPrice::PARTY_VENDOR, 'product', (int) $id)
                : null,
            'wageHistory' => $this->productCostRepository->wageHistory(null, null, (int) $id),
        ]);
    }

    /**
     * Print product information
     */
    public function printProduct($id)
    {
        $this->authorize('show', Product::class);
        $product = $this->productRepository->get($id);
        $size = $this->productTypeRepository->active($id);
        $pcost = $this->productCostRepository->get($id);
        $pWages = $pcost->where('table_name', 'general')->sum('amount');
        $totalMaterial = $this->productMaterialRepository->times($id);
        $getMaterial = $this->productMaterialRepository->getAll($id);
        $material = $this->materialRepository->getMaterial($product['material_id']);
        $stage = $this->headRepository->getStage($product['stage_ids']);
        $openingStock = $this->productRepository->getOpeningStock($id);

        return view('print.product', [
            'product' => $product,
            'size' => $size,
            'pcost' => $pcost,
            'pWages' => $pWages,
            'totalMaterial' => $totalMaterial,
            'countMaterial' => $totalMaterial->count(),
            'getMaterial' => $getMaterial,
            'material' => $material,
            'stage' => $stage,
            'openingStock' => $openingStock,
        ]);
    }

    /**
     * Product Purchase Ledger: product purchases, returns and stock movements (in / out), like
     * the Material Ledger; with one size selected, an opening balance and a running balance.
     */
    public function ledger(Request $request)
    {
        $this->authorizeAny([['show', Product::class], ['reports_access', User::class]]);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $productTypeId = (int) $request->input('product_type_id') ?: null;
        $ledger = $this->productRepository->purchaseLedger($dfrom, $dto, $productTypeId);

        return view('productLedger', [
            'dfrom' => $dfrom,
            'dto' => $dto,
            'productTypeId' => $productTypeId,
            'productTypes' => $this->productRepository->ledgerProductTypes(),
            'rows' => $ledger['rows'],
            'opening' => $ledger['opening'],
        ]);
    }

    /**
     * Print PTC template for product
     */
    public function printPTC($id)
    {
        $this->authorize('show', Product::class);
        $product = $this->productRepository->get($id);
        $size = $this->productTypeRepository->active($id);
        $stage = $this->headRepository->getStage($product['stage_ids']);

        return view('print.ptc-template', [
            'product' => $product,
            'size' => $size,
            'stage' => $stage,
        ]);
    }

    public function edit(Product $id)
    {
        $this->authorize('edit', Product::class);
        $category = $this->categoryRepository->all();
        $productType = $this->productTypeRepository->active($id->product_id);
        $size = $this->headRepository->get('1');
        $unit = $this->headRepository->get('4');
        $stage = $this->headRepository->get('12');
        $pstage = $this->headRepository->getStage($id['stage_ids']);
        $material = $this->materialRepository->all();
        $pmaterial = $this->materialRepository->getMaterial($id['material_id']);
        $openingStock = $this->productRepository->getOpeningStock($id->product_id);
        $productTypes = $this->productRepository->activeTypes();

        // Get existing product components for the first product type (they're the same for all sizes)
        $existingProductComponents = [];
        if ($productType->count() > 0) {
            $existingProductComponents = $this->productMaterialRepository->getProductComponents($productType->first()->product_type_id);
        }

        return view('editProduct', [
            'size' => $size,
            'unit' => $unit,
            'stage' => $stage,
            'pstage' => $pstage,
            'product' => $id,
            'category' => $category,
            'material' => $material,
            'pmaterial' => $pmaterial,
            'productType' => $productType,
            'openingStock' => $openingStock,
            'productTypes' => $productTypes,
            'existingProductComponents' => $existingProductComponents,
        ]);
    }

    public function update(ProductRequest $request, $id)
    {
        $this->authorize('edit', Product::class);

        try {
            $getId = DB::transaction(function () use ($request, $id) {
                $materialIds = $request->input('material_id');
                $this->productMaterialRepository->updateMaterial($id, $materialIds);
                $materialIds = $materialIds ? implode('|', $materialIds) : '0';
                $stageIds = $request->input('stage_ids');
                $stageIds = $stageIds ? implode('|', $stageIds) : '0';
                $request->merge(['material_id' => $materialIds, 'stage_ids' => $stageIds]);
                $getId = $this->productRepository->update($id, $request->input());
                $this->productTypeRepository->update($getId, $request->input('size_id'));

                // Opening stock = the rows on the form (changed rows updated, removed rows deleted)
                $this->stockItemRepository->syncProductOpeningStock($getId, $request->openingStock());

                // Update product components for all product types (sizes)
                $componentProductTypeIds = $request->input('component_product_type_id', []);
                $componentQuantities = $request->input('component_quantity', []);
                foreach ($this->productTypeRepository->active($getId)->pluck('product_type_id') as $productTypeId) {
                    $this->productMaterialRepository->updateProductComponents(
                        $productTypeId,
                        $componentProductTypeIds,
                        $componentQuantities
                    );
                }

                return $getId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'product', 'products', $getId);
            }
        }
        if ($request->hasFile('file')) {
            foreach ($request->file('file') as $key => $file) {
                $title = $request->input('file_title')[$key] ?? null;
                $this->storeFile($file, 'product_file', 'products', $getId, $title);
            }
        }

        return redirect()->route('product.show', $id)->with('success', 'Record Updated Successfully');
    }

    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Product::class);

        return $this->deletionCheckResponse($this->productRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Product::class);

        return $this->runDeletion(
            $this->productRepository->deletionImpact($id),
            fn () => $this->productRepository->delete($id),
            route('product')
        );
    }
}
