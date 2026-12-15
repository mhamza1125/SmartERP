<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Product;
use App\Models\Order;
use App\Models\Delivery;
use App\Models\Purchase;
use App\Models\MachineIssuance;
use App\Models\Stock;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Requests\StockRequest;
use App\Http\Requests\StockUpdateRequest;
use App\Repositories\HeadRepository;
use App\Repositories\ImageRepository;
use App\Repositories\OrderRepository;
use App\Repositories\StockRepository;
use App\Repositories\IGroupRepository;
use App\Repositories\VendorRepository;
use App\Repositories\MachineRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\OrderItemRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\IGroupItemRepository;
use App\Repositories\ProductCostRepository;
use App\Repositories\ProductMaterialRepository;
use App\Repositories\PtcStockRepository;
use App\Repositories\StockBatchRepository;
use App\Exceptions\StockBatchException;
use App\Exceptions\PtcStockException;
use App\Http\Requests\PtcIssueRequest;
use App\Http\Requests\PtcReceiveRequest;
use App\Http\Requests\PtcReleaseRequest;

class StockController extends Controller
{
    protected $ptcStockRepository;

    protected $stockBatchRepository;

    protected $headRepository;

    protected $imageRepository;

    protected $orderRepository;

    protected $stockRepository;

    protected $igroupRepository;

    protected $vendorRepository;

    protected $machineRepository;

    protected $materialRepository;

    protected $employeeRepository;

    protected $stockItemRepository;

    protected $orderItemRepository;

    protected $igroupItemRepository;

    protected $productCostRepository;

    protected $productMaterialRepository;

    public function __construct(
        HeadRepository $headRepository,
        ImageRepository $imageRepository,
        StockRepository $stockRepository,
        IGroupRepository $igroupRepository,
        OrderRepository $orderRepository,
        VendorRepository $vendorRepository,
        MachineRepository $machineRepository,
        MaterialRepository $materialRepository,
        EmployeeRepository $employeeRepository,
        OrderItemRepository $orderItemRepository,
        IGroupItemRepository $igroupItemRepository,
        StockItemRepository $stockItemRepository,
        ProductCostRepository $productCostRepository,
        ProductMaterialRepository $productMaterialRepository,
        PtcStockRepository $ptcStockRepository,
        StockBatchRepository $stockBatchRepository,
    ) {
        $this->ptcStockRepository = $ptcStockRepository;
        $this->stockBatchRepository = $stockBatchRepository;
        // All endpoints require authentication; the 'all' (role) check is lifted for
        // AJAX endpoints so they work in read-only contexts for populating forms.
        $this->middleware(['auth'])->only([
            'ajaxPM', 'ajaxPT', 'ajaxPTStock', 'ajaxPC', 'ajaxPS',
            'ajaxIG', 'ajaxMQty', 'ajaxAMQty', 'ajaxATMQty', 'getAllProducts'
        ]);
        $this->middleware(['auth', 'all'])->except([
            'ajaxPM', 'ajaxPT', 'ajaxPTStock', 'ajaxPC', 'ajaxPS',
            'ajaxIG', 'ajaxMQty', 'ajaxAMQty', 'ajaxATMQty', 'getAllProducts'
        ]);
        $this->headRepository = $headRepository;
        $this->imageRepository = $imageRepository;
        $this->orderRepository = $orderRepository;
        $this->stockRepository = $stockRepository;
        $this->igroupRepository = $igroupRepository;
        $this->vendorRepository = $vendorRepository;
        $this->machineRepository = $machineRepository;
        $this->materialRepository = $materialRepository;
        $this->employeeRepository = $employeeRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->orderItemRepository = $orderItemRepository;
        $this->igroupItemRepository = $igroupItemRepository;
        $this->productCostRepository = $productCostRepository;
        $this->productMaterialRepository = $productMaterialRepository;
    }

    /**
     * Available Stock - one page per category: 'material', 'product' or 'machine'
     * (category comes from the route defaults in routes/web.php)
     */
    public function index(string $type = 'product')
    {
        $this->authorize('stocks_access', Stock::class);

        $isProduct = $type === 'product';

        return view('stock', [
            'type' => $type,
            'stock' => $isProduct ? collect() : $this->stockItemRepository->stockByCategory($type),
            'pstock' => $isProduct ? $this->stockItemRepository->pStock() : collect(),
            // Product stock per batch (free / reserved for an order), keyed by product type
            'batches' => $isProduct ? $this->stockBatchRepository->stockByProduct() : collect(),
            // Rejection stock per product size split by the stage it was rejected at
            'rejectionByStage' => $isProduct ? app(\App\Repositories\RejectionRepository::class)->byStage() : [],
        ]);
    }

    /**
     * Print stock report
     */
    public function printStock(Request $request)
    {
        $this->authorize('stocks_access', Stock::class);

        // Available Stock
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $type = $request->query('type', 'all'); // 'all', 'product', or 'machine'

        return view('print.stock-report', [
            'stock' => $stock,
            'pstock' => $pstock,
            'type' => $type,
        ]);
    }

    public function wages()
    {
        $this->authorize('access', Transaction::class);
        
        // Employee / Vendor Wages
        $wages = $this->stockRepository->wagesAll();
        $employeeWages = $wages['employees'];
        $vendorWages = $wages['vendors'];
        foreach (['employeeWages', 'vendorWages'] as $key) {
            foreach ($$key as &$item) {
                $item = (object) $item;
            }
        }

        return view('wages', [
            'employeeWages' => $employeeWages,
            'vendorWages' => $vendorWages,
        ]);
    }

    public function wShow(Request $request, $id)
    {
        $this->authorize('show', Transaction::class);
        // Show Monthly & Filtered Wages
        $issue = $this->stockRepository->get($id);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        if (! empty($dfrom) && ! empty($dto)) {
            $wages = $this->stockRepository->wagesInfoFilter($issue, $dfrom, $dto);
        } else {
            $wages = $this->stockRepository->wagesInfo($issue);
        }
        $totalWages = $wages->sum('total_wages');

        return view('wagesInfo', [
            'issue' => $issue,
            'wages' => $wages,
            'totalWages' => $totalWages,
            'dfrom' => $dfrom,
            'dto' => $dto,
        ]);
    }

    public function ajaxPM(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        try {
            // Ajax Product Material
            $productId = $request->input('productId');

            // Validate productId
            if (empty($productId) || !is_numeric($productId)) {
                \Log::error('ajaxPM: Invalid productId provided', ['productId' => $productId]);
                return response()->json(['error' => 'Invalid product ID'], 400);
            }

            \Log::info('ajaxPM: Processing request', ['productId' => $productId]);

            $productMaterial = $this->productMaterialRepository->get($productId);
            $stockItem = $this->stockItemRepository->pStockGet($productId);

            // Get product components (other products used in manufacturing this product)
            $productComponents = $this->productMaterialRepository->getProductComponents($productId);

            // Get stock info for each product component
            $productComponentsWithStock = [];
            foreach ($productComponents as $component) {
                $componentStockItems = $this->stockItemRepository->pStockGet($component->component_pt_id);
                // Get total stock across all stages for this component
                $totalStock = 0;
                foreach ($componentStockItems as $stockItem2) {
                    $totalStock += ($stockItem2->stockIn ?? 0) - ($stockItem2->stockOut ?? 0);
                }
                $productComponentsWithStock[] = [
                    'product_material_id' => $component->product_material_id,
                    'component_product_type_id' => $component->component_pt_id,
                    'article_no' => $component->article_no,
                    'product_name' => $component->product_name,
                    'size_name' => $component->size_name,
                    'quantity' => $component->quantity,
                    'available_stock' => $totalStock,
                ];
            }

            \Log::info('ajaxPM: Data retrieved successfully', [
                'productId' => $productId,
                'materials_count' => count($productMaterial),
                'stock_items_count' => count($stockItem),
                'product_components_count' => count($productComponentsWithStock)
            ]);

            return response()->json([
                'materials' => $productMaterial,
                'stockItems' => $stockItem,
                'productComponents' => $productComponentsWithStock,
            ]);
        } catch (\Exception $e) {
            \Log::error('ajaxPM: Exception occurred', [
                'productId' => $request->input('productId'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['error' => 'Internal server error'], 500);
        }
    }

    public function ajaxPT(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Product Type
        $orderId = $request->input('orderId');
        $orderItem = $this->orderItemRepository->get($orderId);

        return response()->json(['data' => $orderItem]);
    }

    public function ajaxPTStock(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Product Type - All products with stock (for issuance forms)
        $pstock = $this->stockItemRepository->pStock();

        // Group products by product_type_id to avoid duplicates
        $groupedProducts = $pstock->groupBy('product_type_id')->map(function ($group) {
            $first = $group->first();
            return [
                'product_type_id' => $first->product_type_id,
                'article_no' => $first->article_no,
                'name' => $first->name,
                'sname' => $first->sname, // size name
                'product_id' => $first->product_id,
            ];
        })->values();

        return response()->json(['data' => $groupedProducts]);
    }

    public function getAllProducts(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax All Product Types - For Default Production
        $products = DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads as size', 'size.head_id', '=', 'product_types.size_id')
            ->where('product_types.product_type_status', '1')
            ->where('products.product_status', '1')
            ->select(
                'product_types.product_type_id',
                'products.article_no',
                'products.name',
                'size.name as hname'
            )
            ->orderBy('products.article_no')
            ->get();

        return response()->json(['data' => $products]);
    }

    public function ajaxIG(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Issuance Group
        $orderId = $request->input('orderId');
        // $orderId = '16';
        $igroup = $this->igroupRepository->igroups($orderId);

        return response()->json(['data' => $igroup]);
    }

    public function ajaxPS(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Product Stage
        $productId = $request->input('productId');
        $pstage = $this->headRepository->getStageAjax($productId);

        return response()->json(['data' => $pstage]);
    }

    public function ajaxPC(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Product Cost
        $productId = $request->input('productId');
        $productCost = $this->productCostRepository->pcost($productId);

        return response()->json(['data' => $productCost]);
    }

    public function ajaxMQty(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Material Qty Against Order
        $orderId = $request->input('orderId');
        $materialId = $request->input('materialId');
        $estimate = $this->orderItemRepository->estimateMaterial($orderId, $materialId);

        return response()->json(['data' => $estimate]);
    }

    public function ajaxAMQty(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Material Qty Against Article
        $orderId = $request->input('orderId');
        $productId = $request->input('productId');
        $materialId = $request->input('materialId');
        $estimate = $this->orderItemRepository->estimateAMaterial($orderId, $productId, $materialId);

        return response()->json(['data' => $estimate]);
    }

    public function ajaxATMQty(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        // Ajax Material Qty Against Article Type
        $orderId = $request->input('orderId');
        $productId = $request->input('productId');
        $materialId = $request->input('materialId');
        $estimate = $this->orderItemRepository->estimateATMaterial($orderId, $productId, $materialId);

        return response()->json(['data' => $estimate]);
    }

    // ==================================================
    // ==================== Issuance ====================
    // ==================================================

    public function issue()
    {
        $this->authorize('access', Stock::class);

        // All Issuance
        $issue = $this->stockRepository->issue();

        return view('issue', [
            'issue' => $issue,
        ]);
    }

    public function issue2()
    {
        $this->authorize('access', MachineIssuance::class);
        // All Issuance
        $issue = $this->stockRepository->issueMaterial();

        return view('issueMaterial', [
            'issue' => $issue,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Stock::class);
        // Add Issuance
        $employee = $this->employeeRepository->allActive();
        $vendor = $this->vendorRepository->worker();
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $order = $this->orderRepository->active();
        $count = $this->stockRepository->refNo();
        $stage = $this->headRepository->get('12');

        return view('addIssue', [
            'count' => $count,
            'order' => $order,
            'stock' => $stock,
            'pstock' => $pstock,
            'employee' => $employee,
            'vendor' => $vendor,
            'stage' => $stage,
        ]);
    }

    public function gcreate()
    {
        $this->authorize('create', Stock::class);
        // Add Group Issuance
        $employee = $this->employeeRepository->allActive();
        $vendor = $this->vendorRepository->worker();
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $order = $this->orderRepository->active();
        $count = $this->stockRepository->refNo();
        $stage = $this->headRepository->get('12');
        $gstock = $this->stockItemRepository->gstock();
        $igroup = $this->igroupRepository->active();

        return view('addGIssue', [
            'count' => $count,
            'order' => $order,
            'igroup' => $igroup,
            'stock' => $stock,
            'pstock' => $pstock,
            'gstock' => $gstock,
            'employee' => $employee,
            'vendor' => $vendor,
            'stage' => $stage,
        ]);
    }

    public function create2()
    {
        $this->authorize('create', MachineIssuance::class);
        // Add Machine Material Issuance
        $employee = $this->employeeRepository->allActive();
        // $vendor = $this->vendorRepository->worker();
        $material = $this->materialRepository->machine();
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $machine = $this->machineRepository->all();
        $count = $this->stockRepository->refNo();

        return view('addIMM', [
            'count' => $count,
            'machine' => $machine,
            'material' => $material,
            'stock' => $stock,
            'pstock' => $pstock,
            'employee' => $employee,
            // 'vendor' => $vendor,
        ]);
    }

    public function store(StockRequest $request)
    {
        // Machine material issuance has its own permissions; issuances / receipts use PTC & Issuances
        $this->authorize('create', ! empty($request->input('machine_id')) && empty($request->input('issue_id')) ? MachineIssuance::class : Stock::class);
        // Store Issuance
        $validatedData = $request->validated();
        if (array_sum($request->input('quantity', [])) == 0) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }
        $ptid = $request->input('product_type_id');
        $quantities = $request->input('quantity');
        $mid = $request->input('material_id');
        $stages = $request->input('stage_id');
        $works = $request->input('work_logs');
        $componentIds = $request->input('component_id', []);
        // stock_type / stock_status / table_name are decided by the kind of document, not the form
        [$header, $parent] = $this->stockRepository->issuanceHeader($validatedData);
        $lineData = array_merge($request->input(), ['table_name' => $header['table_name']]);
        try {
            // An issuance takes its products from the order's batches, then free stock
            // A stock-out may not take a material below 0 (checked under a row lock on the material)
            $outMaterials = (int) $header['stock_type'] === 2 ? (array) $mid : [];
            $getId = DB::transaction(function () use ($request, $header, $parent, $ptid, $mid, $quantities, $stages, $works, $componentIds, $lineData, $outMaterials) {
                $this->stockItemRepository->lockMaterials($outMaterials);
                if ($parent) { // Receive Issuance: the issuance takes the receiving status
                    $this->stockRepository->update($parent->stock_id, ['stock_status' => $header['stock_status']]);
                }
                // The number is assigned here (highest + 1 under a lock), not taken from the form
                $header['stock_no'] = $parent ? $this->stockRepository->refNo2($parent->stock_id) : $this->stockRepository->refNo();
                $getId = $this->stockRepository->store($header);
                $this->storeSI($getId, $ptid, $mid, $quantities, $stages, $works, $componentIds, $lineData);
                $this->stockBatchRepository->allocateRecord($getId, (array) $request->input('batch_qty', []));
                $this->stockItemRepository->assertMaterialsAvailable($outMaterials, [$getId]);

                return $getId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'issuance', 'stocks', $getId);
            }
        }
        if ($request->has('machine_id')) {
            return redirect()->route('mstock.show', $getId)->with('success', 'Record Inserted Successfully');
        } elseif (! $request->has('issue_id')) {
            return redirect()->route('stock.show', $getId)->with('success', 'Record Inserted Successfully');
        } else {
            return redirect()->route('rstock.show', $getId)->with('success', 'Record Inserted Successfully');
        }
    }

    public function gstore(StockRequest $request)
    {
        $this->authorize('create', Stock::class);
        // Store IGroup Issuance
        $validatedData = $request->validated();
        if (array_sum($request->input('quantity', [])) == 0) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }
        $igroups = $request->input('igroup_id');
        $quantities = $request->input('quantity');
        [$header] = $this->stockRepository->issuanceHeader(array_diff_key($validatedData, array_flip(['issue_id', 'machine_id'])));
        try {
            $outMaterials = DB::table('igroup_items')->whereIn('igroup_id', (array) $igroups)->pluck('material_id')->all();
            $getId = DB::transaction(function () use ($header, $igroups, $quantities, $outMaterials) {
                $this->stockItemRepository->lockMaterials($outMaterials);
                $header['stock_no'] = $this->stockRepository->refNo();
                $getId = $this->stockRepository->store($header);
                $this->storeIGroup($getId, $igroups, $quantities);
                $this->stockBatchRepository->allocateRecord($getId);
                $this->stockItemRepository->assertMaterialsAvailable($outMaterials, [$getId]);

                return $getId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        return redirect()->route('stock.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    public function show($id)
    {
        $this->authorize('show', Stock::class);
        // Show Issuance
        $head = $this->headRepository->get('14');
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->getAvg($id);
        $issueAll = $this->stockItemRepository->getAll($id);
        $issueSum = $this->stockItemRepository->getSum($id);
        $totalTimes = $this->stockItemRepository->times($id);

        return view('issueInfo', [
            'head' => $head,
            'issue' => $issue,
            'issueItem' => $issueItem,
            'issueAll' => $issueAll,
            'issueSum' => $issueSum,
            'totalTimes' => $totalTimes,
            'count' => $totalTimes->count(),
        ]);
    }

    public function show2($id)
    {
        $this->authorize('show', MachineIssuance::class);
        MachineIssuance::where('stock_type', 2)->findOrFail($id);
        // Show Machine Material Issuance
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->getMM($id);
        $image = $this->imageRepository->image('stocks', $id);

        return view('issueMMInfo', [
            'image' => $image,
            'issue' => $issue,
            'issueItem' => $issueItem,
        ]);
    }

    public function dailyIssue(Request $request)
    {
        $this->authorizeAny([['show', Stock::class], ['reports_access', User::class]]);
        // Daily / Filtered Issuance
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $tname = $request->input('table_name');
        $oid = $request->input('order_id');
        $tid = $request->input('employee_id');
        $order = $this->orderRepository->all();
        $employee = $this->employeeRepository->wages();
        $vendor = $this->vendorRepository->worker();
        if (! empty($dfrom) && ! empty($dto)) {
            $issueItem = $this->stockItemRepository->dailyIssueFilter($dfrom, $dto, $tname, $tid, $oid);
        } else {
            $issueItem = $this->stockItemRepository->dailyIssue();
        }
        $average = [];
        foreach ($issueItem as $item) {
            if ($item->material_id) {
                $key = $item->product_type_id.'|'.$item->ifname;
                $currentAvg = $item->pqty != 0 ? bcdiv($item->quantity, $item->pqty, 1) : '0';
                $average[$key]['min_avg'] = isset($average[$key]) ? min($average[$key]['min_avg'], $currentAvg) : $currentAvg;
            }
        }

        return view('dailyIssue', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'oid' => $oid,
            'tid' => $tid,
            'tname' => $tname,
            'order' => $order,
            'vendor' => $vendor,
            'average' => $average,
            'employee' => $employee,
            'issueItem' => $issueItem,
        ]);
    }

    /**
     * Print daily issuance report
     */
    public function printDailyIssue(Request $request)
    {
        $this->authorizeAny([['show', Stock::class], ['reports_access', User::class]]);
        // Daily / Filtered Issuance
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $tname = $request->input('table_name');
        $oid = $request->input('order_id');
        $tid = $request->input('employee_id');

        if (! empty($dfrom) && ! empty($dto)) {
            $issueItem = $this->stockItemRepository->dailyIssueFilter($dfrom, $dto, $tname, $tid, $oid);
        } else {
            $issueItem = $this->stockItemRepository->dailyIssue();
        }

        $average = [];
        foreach ($issueItem as $item) {
            if ($item->material_id) {
                $key = $item->product_type_id.'|'.$item->ifname;
                $currentAvg = $item->pqty != 0 ? bcdiv($item->quantity, $item->pqty, 1) : '0';
                $average[$key]['min_avg'] = isset($average[$key]) ? min($average[$key]['min_avg'], $currentAvg) : $currentAvg;
            }
        }

        return view('print.dailyIssue', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'oid' => $oid,
            'tid' => $tid,
            'tname' => $tname,
            'average' => $average,
            'issueItem' => $issueItem,
        ]);
    }

    public function dailyReceive(Request $request)
    {
        $this->authorizeAny([['show', Stock::class], ['reports_access', User::class]]);
        // Daily / Filtered Issuance
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $tname = $request->input('table_name');
        $oid = $request->input('order_id');
        $tid = $request->input('employee_id');
        $order = $this->orderRepository->all();
        $employee = $this->employeeRepository->allActive();
        $vendor = $this->vendorRepository->worker();
        if (! empty($dfrom) && ! empty($dto)) {
            $issueItem = $this->stockItemRepository->dailyReceiveFilter($dfrom, $dto, $tname, $tid, $oid);
        } else {
            $issueItem = $this->stockItemRepository->dailyReceive();
        }

        return view('dailyReceive', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'oid' => $oid,
            'tid' => $tid,
            'tname' => $tname,
            'order' => $order,
            'vendor' => $vendor,
            'employee' => $employee,
            'issueItem' => $issueItem,
        ]);
    }

    /**
     * Print daily receive report
     */
    public function printDailyReceive(Request $request)
    {
        $this->authorizeAny([['show', Stock::class], ['reports_access', User::class]]);
        // Daily / Filtered Receiving
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $tname = $request->input('table_name');
        $oid = $request->input('order_id');
        $tid = $request->input('employee_id');

        if (! empty($dfrom) && ! empty($dto)) {
            $issueItem = $this->stockItemRepository->dailyReceiveFilter($dfrom, $dto, $tname, $tid, $oid);
        } else {
            $issueItem = $this->stockItemRepository->dailyReceive();
        }

        return view('print.dailyReceive', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'oid' => $oid,
            'tid' => $tid,
            'tname' => $tname,
            'issueItem' => $issueItem,
        ]);
    }

    public function edit(Stock $id)
    {
        $this->authorize('edit', Stock::class);
        // Edit Issuance
        $issueItem = $this->stockItemRepository->get($id->stock_id);
        $employee = $this->employeeRepository->allActive();
        $vendor = $this->vendorRepository->worker();
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $order = $this->orderRepository->active();
        $stage = $this->headRepository->get('12');

        return view('editIssue', [
            'issue' => $id,
            'issueItem' => $issueItem,
            'order' => $order,
            'stage' => $stage,
            'stock' => $stock,
            'pstock' => $pstock,
            'employee' => $employee,
            'vendor' => $vendor,
        ]);
    }

    public function edit2(Stock $id)
    {
        $this->authorize('edit', MachineIssuance::class);
        abort_unless($this->stockRepository->issuanceKind($id) === 'machine', 404);
        // Edit Machine Material Issuance
        $issueItem = $this->stockItemRepository->getMM($id->stock_id);
        $employee = $this->employeeRepository->wages();
        // $vendor = $this->vendorRepository->worker();
        $stock = $this->stockItemRepository->stock();
        $pstock = $this->stockItemRepository->pStock();
        $material = $this->materialRepository->machine();
        $machine = $this->machineRepository->all();

        return view('editIMM', [
            'issue' => $id,
            'issueItem' => $issueItem,
            'machine' => $machine,
            'material' => $material,
            'stock' => $stock,
            'pstock' => $pstock,
            'employee' => $employee,
            // 'vendor' => $vendor,
        ]);
    }

    public function update(StockUpdateRequest $request, $id)
    {
        // Update Issuance / machine issue / issuance receipt (nothing else is edited through /issue)
        $stock = Stock::findOrFail($id);
        $kind = $this->stockRepository->issuanceKind($stock);
        $this->authorize('edit', $kind === 'machine' ? MachineIssuance::class : Stock::class);
        abort_if($kind === null, 404);
        if (array_sum($request->input('quantity', [])) == 0) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }
        // Header columns from an explicit list; control columns from the stored record
        [$header, $parent] = $this->stockRepository->issuanceHeader($request->input(), $stock);
        $lineData = array_merge($request->input(), ['table_name' => $header['table_name']]);
        try {
            $outMaterials = (int) $header['stock_type'] === 2 ? (array) $request->input('material_id', []) : [];
            DB::transaction(function () use ($request, $id, $header, $parent, $lineData, $outMaterials) {
                $this->stockItemRepository->lockMaterials($outMaterials);
                $this->stockRepository->update($id, $header);
                if ($parent) {
                    $this->stockRepository->update($parent->stock_id, ['stock_status' => $header['stock_status']]);
                }
                $this->stockItemRepository->update($id, $lineData);
                // An issuance re-takes its products from the order's batches, then free stock
                $this->stockBatchRepository->allocateRecord($id, (array) $request->input('batch_qty', []));
                $this->stockItemRepository->assertMaterialsAvailable($outMaterials, [(int) $id]);
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'issuance', 'stocks', $id);
            }
        }
        if ($request->has('machine_id')) {
            return redirect()->route('mstock.show', $id)->with('success', 'Record Updated Successfully');
        } elseif (! $request->has('issue_id')) {
            return redirect()->route('stock.show', $id)->with('success', 'Record Updated Successfully');
        } else {
            return redirect()->route('rstock.show', $id)->with('success', 'Record Updated Successfully');
        }
    }

    // ==================================================
    // ================ Receive Issuance ================
    // ==================================================

    public function rIssue()
    {
        $this->authorize('access', Stock::class);
        // All Receive Issuance
        $head = $this->headRepository->get('12');
        $receive = $this->stockRepository->receive();
        $issue = $this->stockRepository->receiveIssue();
        $jobs = $issue->pluck('job_no')->filter()->unique();

        return view('receiveIssue', [
            'jobs' => $jobs,
            'head' => $head,
            'issue' => $issue,
            'receive' => $receive,
        ]);
    }

    public function rCreate($id)
    {
        $this->authorize('create', Stock::class);
        // Receive Issuance
        $head = $this->headRepository->get('12');
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->getAvg($id);
        $count = $this->stockRepository->refNo2($id);
        $rstock = $this->stockItemRepository->rstock($id);
        $issueSum = $this->stockItemRepository->getSum($id);
        $average = [];
        foreach ($issueItem as $item) {
            if ($item->material_id) {
                // $key = $item->article_no . '|' . $item->sname;
                $key = $item->product_type_id;
                $currentAvg = $item->pqty != 0 ? bcdiv($item->quantity, $item->pqty, 1) : '0';
                $average[$key]['min_avg'] = isset($average[$key]) ? min($average[$key]['min_avg'], $currentAvg) : $currentAvg;
            }
        }

        return view('addReceiveIssue', [
            'count' => $count,
            'head' => $head,
            'issue' => $issue,
            'rstock' => $rstock,
            'average' => $average,
            'issueSum' => $issueSum,
            'issueItem' => $issueItem,
            'issueItemUnique' => $issueItem,
        ]);
    }

    public function rShow($id)
    {
        $this->authorize('show', Stock::class);
        // Show Receive Issuance
        $head = $this->headRepository->get('14');
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->get($id);

        return view('receiveIssueInfo', [
            'head' => $head,
            'issue' => $issue,
            'issueItem' => $issueItem,
        ]);
    }

    /**
     * Print issuance information
     */
    public function printIssuance($id)
    {
        $this->authorize('show', Stock::class);
        $head = $this->headRepository->get('14');
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->getAvg($id);
        $issueAll = $this->stockItemRepository->getAll($id);
        $issueSum = $this->stockItemRepository->getSum($id);
        $totalTimes = $this->stockItemRepository->times($id);

        return view('print.issuance', [
            'head' => $head,
            'issue' => $issue,
            'issueItem' => $issueItem,
            'issueAll' => $issueAll,
            'issueSum' => $issueSum,
            'totalTimes' => $totalTimes,
            'count' => $totalTimes->count(),
        ]);
    }

    /**
     * Print receive issuance information
     */
    public function printReceiveIssuance($id)
    {
        $this->authorize('show', Stock::class);
        $head = $this->headRepository->get('14');
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->get($id);

        return view('print.receive-issuance', [
            'head' => $head,
            'issue' => $issue,
            'issueItem' => $issueItem,
        ]);
    }

    /**
     * Print machine material issuance information
     */
    public function printMachineIssuance($id)
    {
        $this->authorize('show', MachineIssuance::class);
        MachineIssuance::where('stock_type', 2)->findOrFail($id);
        $issue = $this->stockRepository->get($id);
        $issueItem = $this->stockItemRepository->getMM($id);

        return view('print.machine-issuance', [
            'issue' => $issue,
            'issueItem' => $issueItem,
        ]);
    }

    public function rEdit($id)
    {
        $this->authorize('edit', Stock::class);
        // Edit Receive Issuance
        $head = $this->headRepository->get('12');
        $issue = $this->stockRepository->get($id);
        $date = $this->stockRepository->get($issue['issue_id']);
        $issueItem = $this->stockItemRepository->getAvg($issue['issue_id']);
        $rstock = $this->stockItemRepository->rstock($issue['issue_id']);
        $receiveItem = $this->stockItemRepository->get($id);
        $workLog = $this->stockItemRepository->workLog($id);
        $issueSum = $this->stockItemRepository->getSum($issue['issue_id']);
        $average = [];
        foreach ($issueItem as $item) {
            if ($item->material_id) {
                // $key = $item->article_no . '|' . $item->sname;
                $key = $item->product_type_id;
                $currentAvg = $item->pqty != 0 ? bcdiv($item->quantity, $item->pqty, 1) : '0';
                $average[$key]['min_avg'] = isset($average[$key]) ? min($average[$key]['min_avg'], $currentAvg) : $currentAvg;
            }
        }

        return view('editReceiveIssue', [
            'head' => $head,
            'date' => $date,
            'issue' => $issue,
            'rstock' => $rstock,
            'average' => $average,
            'issueSum' => $issueSum,
            'issueItem' => $issueItem,
            'receiveItem' => $receiveItem,
            'issueItemUnique' => $issueItem,
            'workLog' => $workLog,
        ]);
    }


    private function storeSI($getId, $ptids, $mids, $quantities, $stages, $works, $componentIds, $all)
    {
        // Store Issuance Items
        $tid = $all['employee_id'];
        $tname = $all['table_name'];
        foreach ($quantities as $key => $quantity) {
            $ptid = $ptids[$key] ?? 0;
            $mid = $mids[$key] ?? 0;
            $stage = $stages[$key] ?? 0;
            $work = $works[$key] ?? 0;
            $componentId = $componentIds[$key] ?? null;
            $wages = $work ? $this->productCostRepository->wages($ptid, $work, $tid, $tname) : '0';
            $stockItem = [
                'stock_id' => $getId,
                'product_type_id' => $ptid,
                'material_id' => $mid,
                'quantity' => $quantity,
                'stage_id' => $stage,
                'component_product_type_id' => $componentId ?: null,
                'work_logs' => $work,
                'work_wages' => $wages,
            ];
            $this->stockItemRepository->store($stockItem);
        }
    }

    private function storeIGroup($getId, $igroups, $quantities)
    {
        // Store Issuance Items
        foreach ($igroups as $key => $igroup) {
            $igroupItem = $this->igroupItemRepository->get($igroup);
            foreach ($igroupItem as $item) {
                $quantity = $quantities[$key] * $item->quantity ?? 0;
                $ptid = $item->product_type_id ?? 0;
                $mid = $item->material_id ?? 0;
                $stage = $item->stage_id ?? 0;
                $stockItem = [
                    'stock_id' => $getId,
                    'product_type_id' => $ptid,
                    'material_id' => $mid,
                    'quantity' => $quantity,
                    'stage_id' => $stage,
                    'work_logs' => '0',
                    'work_wages' => '0',
                ];
                $this->stockItemRepository->store($stockItem);
            }
        }
    }

    // ==================================================
    // ================ PTC (Process Travel Card) =======
    // ==================================================

    /**
     * Display list of all PTC records
     */
    public function ptcList()
    {
        $this->authorize('access', Stock::class);

        $ptcList = Stock::where('is_ptc_master', 1)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->leftJoin('stock_items', 'stock_items.stock_id', '=', 'stocks.stock_id')
            ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
            ->select(
                'stocks.*',
                'orders.job_no',
                'employees.name as employee_name',
                'vendors.fname as vendor_name',
                'stage_head.name as current_stage_name',
                'products.name as product_name',
                'products.article_no',
                'size_head.name as size_name'
            )
            ->groupBy('stocks.stock_id')
            ->orderBy('stocks.created_at', 'desc')
            ->get();

        $orders = $this->orderRepository->active();
        $employees = $this->employeeRepository->wages();
        $vendors = $this->vendorRepository->worker();

        return view('ptc', [
            'ptcList' => $ptcList,
            'orders' => $orders,
            'employees' => $employees,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Show PTC creation form with pre-selected data from modal
     */
    public function ptcCreate(Request $request)
    {
        $this->authorize('create', Stock::class);

        $orderId = $request->get('order_id');
        $productTypeId = $request->get('product_type_id');
        $startStageId = $request->get('start_stage_id');
        $endStageId = $request->get('end_stage_id');

        // Get PTC reference number in new format: YYMMNNN
        $ptcNo = $this->stockRepository->ptcRefNo();

        // Get employees and vendors
        $employees = $this->employeeRepository->allActive();
        $vendors = $this->vendorRepository->worker();

        // Get material stock for issuance
        $stock = $this->stockItemRepository->stock();

        // Get product stock (products in stages)
        // Product stock this PTC may issue: its order's batches + free stock
        $pstock = $this->stockBatchRepository->allowedStock($orderId);

        // Calculate already issued PTC quantity for this product in this order
        $alreadyIssuedQty = 0;
        if ($orderId && $productTypeId) {
            $issuedPtcs = \DB::table('stocks')
                ->join('stock_items', 'stock_items.stock_id', '=', 'stocks.stock_id')
                ->where('stocks.order_id', $orderId)
                ->where('stocks.is_ptc_master', 1)
                ->where('stock_items.product_type_id', $productTypeId)
                ->select('stocks.description')
                ->distinct('stocks.stock_id')
                ->get();

            foreach ($issuedPtcs as $ptc) {
                if (preg_match('/\[QTY:(\d+(?:\.\d+)?)\]/i', $ptc->description, $matches)) {
                    $alreadyIssuedQty += (float) $matches[1];
                }
            }
        }

        // Get selected product details
        $product = null;
        $stages = collect();
        $startStage = null;
        $endStage = null;
        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $allStages = $this->headRepository->getByIds($stageIds);

                // Filter stages based on start/end selection
                $startIndex = 0;
                $endIndex = count($stageIds) - 1;

                foreach ($stageIds as $index => $stageId) {
                    if ($stageId == $startStageId) $startIndex = $index;
                    if ($stageId == $endStageId) $endIndex = $index;
                }

                $stages = $allStages->slice($startIndex, $endIndex - $startIndex + 1)->values();
                $stagesAll = $allStages->values();
                $startStage = $stages->first();
                $endStage = $stages->last();
            }
        }

        // Get order details if order-based
        $order = null;
        $orderQuantity = null;
        if ($orderId && $orderId != '0') {
            $order = $this->orderRepository->get($orderId);
            // Get order quantity for this product type
            $orderItem = \DB::table('order_items')
                ->where('order_id', $orderId)
                ->where('product_type_id', $productTypeId)
                ->first();
            $orderQuantity = $orderItem ? $orderItem->quantity : null;
        }

        // Get materials linked to this product type (BOM only)
        $materials = collect();
        $productComponents = collect();
        if ($productTypeId && $product) {
            // Get from product_materials table (materials only)
            $productMaterialIds = \DB::table('product_materials')
                ->where('product_type_id', $productTypeId)
                ->where(function($query) {
                    $query->where('component_type', 'material')
                          ->orWhereNull('component_type');
                })
                ->pluck('material_id')
                ->toArray();

            // Also get from products.material_id (pipe-separated)
            if ($product->material_id) {
                $productMaterialIdsFromProduct = array_filter(explode('|', $product->material_id));
                $productMaterialIds = array_unique(array_merge($productMaterialIds, $productMaterialIdsFromProduct));
            }

            if (!empty($productMaterialIds)) {
                $materials = \DB::table('materials')
                    ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
                    ->whereIn('materials.material_id', $productMaterialIds)
                    ->select('materials.*', 'uhead.name as uname')
                    ->get();
            }

            // Get product components (other products used in manufacturing this product)
            $productComponents = $this->productMaterialRepository->getProductComponents($productTypeId);

            // Add stock info for each product component
            $productComponentsWithStock = [];
            foreach ($productComponents as $component) {
                // What can actually be issued: the component's stock at its own stages, from the order's
                // batches + free stock (rejected excluded) - the same figure the issue is validated against
                $totalStock = $this->stockBatchRepository->componentStock($component->component_pt_id, $orderId)->sum();
                $productComponentsWithStock[] = [
                    'product_material_id' => $component->product_material_id,
                    'component_product_type_id' => $component->component_pt_id,
                    'article_no' => $component->article_no,
                    'product_name' => $component->product_name,
                    'size_name' => $component->size_name,
                    'quantity' => $component->quantity,
                    'available_stock' => $totalStock,
                ];
            }
            $productComponents = collect($productComponentsWithStock);
        }

        return view('addPTC', [
            'ptcNo' => $ptcNo,
            'order_id' => $orderId,
            'product_type_id' => $productTypeId,
            'start_stage_id' => $startStageId,
            'end_stage_id' => $endStageId,
            'productType' => $product,
            'stages' => $stages,
            'stagesAll' => $stagesAll,
            'startStage' => $startStage,
            'endStage' => $endStage,
            'order' => $order,
            'orderQuantity' => $orderQuantity,
            'alreadyIssuedQty' => $alreadyIssuedQty,
            'employees' => $employees,
            'vendors' => $vendors,
            'materials' => $materials,
            'productComponents' => $productComponents,
            'stock' => $stock,
            'pstock' => $pstock,
            'batchChoices' => $this->stockBatchRepository->batchChoices($productTypeId, $orderId),
        ]);
    }

    /**
     * Store a new PTC record
     */
    public function ptcStore(Request $request)
    {
        $this->authorize('create', Stock::class);

        $request->validate([
            'stock_no' => 'required|string',
            'stock_date' => 'required|date',
            'ptc_product_type_id' => 'required',
            'start_stage_id' => 'required',
            'end_stage_id' => 'required',
            'start_from' => 'nullable|in:' . Stock::START_FROM_STOCK . ',' . Stock::START_FROM_MATERIALS,
            'product_quantity' => 'nullable|numeric|gt:0|decimal:0,2',
            'quantity' => 'nullable|array',
            'quantity.*' => 'nullable|numeric|min:0|decimal:0,2',
        ]);

        $productTypeId = $request->input('ptc_product_type_id');
        $startFrom = $request->input('start_from') ?: Stock::START_FROM_STOCK;
        $startStageId = $request->input('start_stage_id');
        $endStageId = $request->input('end_stage_id');

        // Get all stages for the product
        $product = \DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->where('product_type_id', $productTypeId)
            ->first();

        $stageIds = $product ? explode('|', $product->stage_ids) : [];

        // Find start and end indices
        $startIndex = array_search($startStageId, $stageIds);
        $endIndex = array_search($endStageId, $stageIds);

        // Started from stock (default): the start stage is the stock the PTC starts from, not a
        // work stage - the initial issuance is for the stage after it (Stage 1 stock -> issued
        // for Stage 2). Started from raw materials: the initial issuance is for the start stage
        // itself (materials -> Stage 1). Either way that stage becomes the current stage; a
        // single-stage PTC (start = end) works at that stage.
        $firstWorkIndex = $startIndex !== false && $endIndex !== false
            ? $this->ptcStockRepository->firstWorkIndex(new Stock(['start_from' => $startFrom]), $startIndex, $endIndex)
            : $startIndex;
        $firstWorkStageId = $firstWorkIndex !== false ? ($stageIds[$firstWorkIndex] ?? $startStageId) : $startStageId;
        $nextStageId = ($firstWorkIndex !== false && $firstWorkIndex < $endIndex) ? ($stageIds[$firstWorkIndex + 1] ?? null) : null;

        // Create PTC master record
        // Store product_quantity in description with format [QTY:X]
        // Up to 2 decimals, written without trailing zeros ("10", "10.5", "10.37")
        $productQty = rtrim(rtrim(number_format(max(0, (float) $request->input('product_quantity', 1)), 2, '.', ''), '0'), '.') ?: '1';
        $description = '[QTY:' . $productQty . ']' . ($request->input('description') ? ' ' . $request->input('description') : '');

        $ptcData = [
            'stock_no' => $request->input('stock_no'),
            'order_id' => $request->input('order_id', 0),
            'table_name' => $request->input('table_name', 'employee'),
            'employee_id' => $request->input('employee_id', 0),
            'stock_type' => 2, // Issuance
            'stock_date' => $request->input('stock_date'),
            'stock_status' => Stock::STATUS_PTC_IN_PROGRESS,
            'is_ptc_master' => 1,
            'current_stage_id' => $firstWorkStageId,
            'start_stage_id' => $startStageId,
            'start_from' => $startFrom,
            'next_stage_id' => $nextStageId,
            'end_stage_id' => $endStageId,
            'issue_for' => $firstWorkStageId,
            'description' => $description,
            'created_by' => auth()->id(),
        ];

        // Store stock items (materials/products issued)
        $quantities = $request->input('quantity', []);
        $materialIds = $request->input('material_id', []);
        $productTypeIds = $request->input('product_type_id', []);
        $stageIdsInput = $request->input('stage_id', []);
        $componentIds = $request->input('component_id', []);

        try {
            $ptcId = DB::transaction(function () use ($ptcData, $quantities, $materialIds, $productTypeIds, $stageIdsInput, $componentIds, $productTypeId, $startStageId) {
                // Material lines may not take a material below 0 (row lock first, check after the lines)
                $this->stockItemRepository->lockMaterials((array) $materialIds);
                $ptcData['stock_no'] = $this->stockRepository->ptcRefNo(); // assigned under a lock, not from the form
                $ptcId = $this->stockRepository->store($ptcData);

                foreach ($quantities as $key => $quantity) {
                    if ($quantity > 0) {
                        // Determine if this is a material or product issuance
                        $itemProductTypeId = $productTypeIds[$key] ?? 0;
                        $itemMaterialId = $materialIds[$key] ?? 0;
                        $itemStageId = $stageIdsInput[$key] ?? 0;
                        // NULL, not 0: general stock treats component_product_type_id IS NULL as a product line
                        $componentProductTypeId = ($componentIds[$key] ?? null) ?: null;

                        // A component is taken from its own stages (where its stock is), not the PTC's start stage
                        $stageQuantities = $componentProductTypeId
                            ? $this->stockBatchRepository->componentStageSplit($componentProductTypeId, (float) $quantity, $ptcData['order_id'] ?? null)
                            : [(($itemStageId > 0) ? $itemStageId : $startStageId) => $quantity];

                        // For material issuance, use the PTC's product_type_id
                        // For product issuance, use the item's product_type_id
                        foreach ($stageQuantities as $lineStageId => $lineQuantity) {
                            $this->stockItemRepository->store([
                                'stock_id' => $ptcId,
                                'product_type_id' => ($itemProductTypeId > 0) ? $itemProductTypeId : $productTypeId,
                                'material_id' => $itemMaterialId,
                                'quantity' => $lineQuantity,
                                'stage_id' => $lineStageId,
                                'work_logs' => '0',
                                'work_wages' => '0',
                                'component_product_type_id' => $componentProductTypeId,
                                'created_by' => auth()->id(),
                            ]);
                        }
                    }
                }

                // Products issued from general stock come from the order's batches, then free stock
                $this->stockBatchRepository->allocateRecord($ptcId, (array) request()->input('batch_qty', []));
                $this->stockItemRepository->assertMaterialsAvailable((array) $materialIds, [$ptcId]);

                return $ptcId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        return redirect()->route('ptc.show', $ptcId)->with('success', 'PTC Created Successfully');
    }

    /**
     * Display PTC details
     */
    public function ptcShow($id)
    {
        $this->authorize('show', Stock::class);

        $ptc = Stock::where('stock_id', $id)
            ->where('is_ptc_master', 1)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'orders.job_no', 'orders.order_id as order_id_ref', 'employees.name as employee_name',
                'vendors.fname as vendor_name', 'stage_head.name as current_stage_name')
            ->first();

        if (!$ptc) {
            return redirect()->route('ptc')->with('fails', 'PTC record not found');
        }

        // Get PTC items
        $ptcItems = $this->stockItemRepository->get($id);

        // Get product details
        $productTypeId = $ptcItems->first()->product_type_id ?? null;
        $product = null;
        $stages = collect();
        $orderQuantity = null;

        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $stages = $this->headRepository->getByIds($stageIds);
            }

            // Get order quantity if PTC is linked to an order
            if ($ptc->order_id) {
                $orderItem = \DB::table('order_items')
                    ->where('order_id', $ptc->order_id)
                    ->where('product_type_id', $productTypeId)
                    ->first();
                $orderQuantity = $orderItem ? $orderItem->quantity : null;
            }
        }

        // Get all issuance records for this PTC (including initial PTC record)
        // First get subsequent issuances (where ptc_id = $id and stock_type = 2)
        $subsequentIssuances = Stock::where('ptc_id', $id)
            ->where('stock_type', 2)
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.issue_for')
            ->select('stocks.*', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'stage_head.name as stage_name')
            ->get();

        // Get the initial PTC record (is_ptc_master = 1)
        $initialIssuance = Stock::where('stocks.stock_id', $id)
            ->where('is_ptc_master', 1)
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'stage_head.name as stage_name')
            ->get();

        // Latest issuance first, by issuance sequence (I001 = master; sequence follows stock_id,
        // see PtcStockRepository::issuances). Dates are not used: issuances often share a date.
        $issuances = $initialIssuance->merge($subsequentIssuances)->sortByDesc('stock_id')->values();

        // Get all receiving records for this PTC (separate list)
        $receivings = Stock::where('ptc_id', $id)
            ->where('stock_type', 1)
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'stage_head.name as stage_name')
            ->orderBy('stocks.stock_date', 'desc')
            ->orderBy('stocks.stock_id', 'desc')
            ->get();

        // Group receivings by issue_id for quick lookup (to show which issuances have been received)
        $receivingsByIssueId = $receivings->groupBy('issue_id');

        // Get initial PTC record (the master record) for movement history
        $initialPtc = Stock::where('stocks.stock_id', $id)
            ->where('stocks.is_ptc_master', 1)
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->leftJoin('heads as issue_stage', 'issue_stage.head_id', '=', 'stocks.issue_for')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'stage_head.name as stage_name', 'issue_stage.name as issue_stage_name',
                'employees.name as employee_name', 'vendors.fname as vendor_name')
            ->get();

        // Get stage movement history (all records linked to this PTC)
        $subsequentMovements = Stock::where('ptc_id', $id)
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->leftJoin('heads as issue_stage', 'issue_stage.head_id', '=', 'stocks.issue_for')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'stage_head.name as stage_name', 'issue_stage.name as issue_stage_name',
                'employees.name as employee_name', 'vendors.fname as vendor_name')
            ->orderBy('stocks.stock_date', 'asc')
            ->orderBy('stocks.stock_id', 'asc')
            ->get();

        // Merge initial PTC record with subsequent movements
        $movements = $initialPtc->merge($subsequentMovements);

        // Get items for each movement
        $movementItems = [];
        foreach ($movements as $movement) {
            $movementItems[$movement->stock_id] = \DB::table('stock_items')
                ->where('stock_items.stock_id', $movement->stock_id)
                ->leftJoin('materials', 'materials.material_id', '=', 'stock_items.material_id')
                ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
                ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
                ->leftJoin('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
                ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
                ->leftJoin('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
                ->leftJoin('products as cp', 'cp.product_id', '=', 'cpt.product_id')
                ->leftJoin('heads as cshead', 'cshead.head_id', '=', 'cpt.size_id')
                ->select('stock_items.*', 'materials.name as material_name', 'products.name as product_name',
                    'shead.name as size_name', 'sthead.name as stage_name',
                    'cp.article_no as component_article_no', 'cp.name as component_name', 'cshead.name as component_size')
                ->get();
        }

        // Also get items for the initial PTC record (for View modal)
        $movementItems[$id] = \DB::table('stock_items')
            ->where('stock_items.stock_id', $id)
            ->leftJoin('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->leftJoin('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
            ->leftJoin('products as cp', 'cp.product_id', '=', 'cpt.product_id')
            ->leftJoin('heads as cshead', 'cshead.head_id', '=', 'cpt.size_id')
            ->select('stock_items.*', 'materials.name as material_name', 'products.name as product_name',
                'shead.name as size_name', 'sthead.name as stage_name',
                'cp.article_no as component_article_no', 'cp.name as component_name', 'cshead.name as component_size')
            ->get();

        // Get last received items (most recent receive record)
        $lastReceive = $movements->where('stock_type', 1)->last();
        $lastReceivedItems = $lastReceive ? ($movementItems[$lastReceive->stock_id] ?? collect()) : collect();

        // Find current stage index
        $currentStageIndex = 0;
        foreach ($stages as $index => $stage) {
            if ($stage->head_id == $ptc->current_stage_id) {
                $currentStageIndex = $index;
                break;
            }
        }

        // Check if PTC can be edited (only if at first stage and no movements)
        $canEdit = $movements->where('stock_type', 1)->isEmpty();

        // Check if at final stage
        $isFinalStage = $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS ||
            $ptc->current_stage_id == $this->ptcStockRepository->endStageId($ptc, $stages);

        // PTC virtual stock, issuance balances and actual stage status
        $issuanceSeq = $this->ptcStockRepository->issuances($id)->pluck('seq_no', 'stock_id');
        $balances = $this->ptcStockRepository->issuanceBalances($id);
        $stageSummary = $this->ptcStockRepository->stageSummary($ptc, $stages, $balances);
        $virtualStock = $this->ptcStockRepository->virtualStock($id);
        $consumption = $this->ptcStockRepository->consumption($id);

        return view('ptcInfo', [
            'finishBlockers' => $this->ptcStockRepository->closeBlockers($id),
            'issuanceSeq' => $issuanceSeq,
            'ptcRefs' => $this->ptcStockRepository->references($id),
            'stageMoves' => $this->ptcStockRepository->movementStages($id),
            'balances' => $balances,
            'stageSummary' => $stageSummary,
            'releaseOrder' => $this->stockBatchRepository->ptcReleaseOrder($id),
            'reworkByIssuance' => $this->ptcStockRepository->pieceFlow($id, $stages)->reworkByIssuance(),
            'virtualStock' => $virtualStock,
            'consumption' => $consumption,
            'ptc' => $ptc,
            'ptcItems' => $ptcItems,
            'product' => $product,
            'stages' => $stages,
            'movements' => $movements,
            'movementItems' => $movementItems,
            'lastReceive' => $lastReceive,
            'lastReceivedItems' => $lastReceivedItems,
            'currentStageIndex' => $currentStageIndex,
            'canEdit' => $canEdit,
            'isFinalStage' => $isFinalStage,
            'orderQuantity' => $orderQuantity,
            'issuances' => $issuances,
            'receivings' => $receivings,
            'receivingsByIssueId' => $receivingsByIssueId,
        ]);
    }

    /**
     * Print PTC
     */
    public function printPTC($id)
    {
        $this->authorize('show', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as current_stage', 'current_stage.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'orders.job_no', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'current_stage.name as current_stage_name')
            ->first();

        if (!$ptc) {
            return redirect()->route('ptc')->with('fails', 'PTC record not found');
        }

        // Get product information
        $ptcItems = $this->stockItemRepository->get($id);
        $product = null;
        if ($ptcItems->isNotEmpty()) {
            $firstItem = $ptcItems->first();
            $product = \DB::table('product_types as pt')
                ->join('products as p', 'pt.product_id', '=', 'p.product_id')
                ->leftJoin('heads as size', 'pt.size_id', '=', 'size.head_id')
                ->select('p.name', 'size.name as size_name')
                ->where('pt.product_type_id', $firstItem->product_type_id)
                ->first();
        }

        // Get all movements (issuances and receivings) for this PTC
        $movements = Stock::where('ptc_id', $id)
            ->orWhere(function($q) use ($id) {
                $q->where('stock_id', $id)->where('is_ptc_master', 1);
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->leftJoin('heads as issue_stage', 'issue_stage.head_id', '=', 'stocks.issue_for')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'stage_head.name as stage_name', 'issue_stage.name as issue_stage_name',
                'employees.name as employee_name', 'vendors.fname as vendor_name')
            ->orderBy('stocks.stock_date', 'asc')
            ->get();

        // Get issuances for sequence mapping
        $issuances = Stock::where('ptc_id', $id)
            ->where('stock_type', 2)
            ->orderBy('stock_date', 'asc')
            ->get();

        // Get stock items for each movement to calculate average quantities
        $movementItems = [];
        foreach ($movements as $movement) {
            $items = $this->stockItemRepository->get($movement->stock_id);
            $movementItems[$movement->stock_id] = $items;
        }

        // Get product material requirements for the product
        $productMaterials = [];
        if ($ptcItems->isNotEmpty()) {
            $firstItem = $ptcItems->first();
            $productMaterials = \DB::table('product_materials')
                ->where('product_type_id', $firstItem->product_type_id)
                ->select('material_id', 'quantity')
                ->get()
                ->keyBy('material_id');
        }

        return view('print.ptc', [
            'issuanceSeq' => $this->ptcStockRepository->issuances($id)->pluck('seq_no', 'stock_id'),
            'ptcRefs' => $this->ptcStockRepository->references($id),
            'stageMoves' => $this->ptcStockRepository->movementStages($id),
            // Traveller card: every product stage, filled where work was done
            'stageCard' => $this->ptcStockRepository->stageCard($ptc),
            'ptc' => $ptc,
            'product' => $product,
            'movements' => $movements,
            'issuances' => $issuances,
            'movementItems' => $movementItems,
            'productMaterials' => $productMaterials,
        ]);
    }

    /**
     * Gate pass: print one PTC issuance, receipt or release (what its View modal shows)
     * with signature lines, for stock taken out by or brought back from a worker/contractor.
     */
    public function printPtcMovement($id, $movementId)
    {
        $this->authorize('show', Stock::class);

        $ptc = Stock::where('stocks.stock_id', $id)->where('stocks.is_ptc_master', 1)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->select('stocks.*', 'orders.job_no')
            ->first();
        $movement = $ptc ? $this->ptcStockRepository->movementRecord($id, $movementId) : null;

        if (!$movement) {
            return redirect()->route('ptc')->with('fails', 'PTC record not found');
        }

        $refs = $this->ptcStockRepository->references($id);
        $productTypeId = \DB::table('stock_items')->where('stock_id', $id)->value('product_type_id');
        $product = $productTypeId ? \DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
            ->where('product_types.product_type_id', $productTypeId)
            ->select('products.article_no', 'products.name', 'size_head.name as size_name')
            ->first() : null;

        return view('print.ptc-movement', [
            'ptc' => $ptc,
            'movement' => $movement,
            'product' => $product,
            'reference' => $refs[$movement->stock_id] ?? Stock::ptcDisplayNo($movement->stock_no, $ptc->stock_no),
            'issuanceRef' => $movement->issue_id ? ($refs[$movement->issue_id] ?? null) : null,
            'stageMove' => $this->ptcStockRepository->movementStages($id)[$movement->stock_id] ?? null,
            'items' => $this->ptcStockRepository->movementItems([$movement->stock_id])->get($movement->stock_id, collect()),
        ]);
    }

    /**
     * Show PTC edit form
     */
    public function ptcEdit($id)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc) {
            return redirect()->route('ptc')->with('fails', 'PTC record not found');
        }

        // Check if PTC can be edited
        $movements = Stock::where('ptc_id', $id)->where('stock_type', 1)->count();
        if ($movements > 0) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot edit PTC after stage movement has occurred');
        }

        // Get PTC items
        $ptcItems = $this->stockItemRepository->get($id);

        // Get employees and vendors
        $employees = $this->employeeRepository->wages();
        $vendors = $this->vendorRepository->worker();

        // Get material stock
        $stock = $this->stockItemRepository->stock();
        // Product stock this PTC may issue: its order's batches + free stock. Its own saved lines are left
        // out, so they count as available; the form subtracts the rows still on it (remove a row -> it comes back)
        $pstock = $this->stockBatchRepository->allowedStock($ptc->order_id, $id);

        // Get product details
        $productTypeId = $ptcItems->first()->product_type_id ?? null;
        $product = null;
        $stages = collect();
        $startStage = null;
        $endStage = null;

        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $stages = $this->headRepository->getByIds($stageIds);
                $startStage = $stages->first();
                $endStage = $stages->last();
            }
        }

        // Get materials
        $materials = $this->materialRepository->all();

        // Get PTC with joined data
        $ptcWithData = Stock::where('stocks.stock_id', $id)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'orders.job_no', 'employees.name as employee_name', 'vendors.fname as vendor_name')
            ->first();

        return view('editPTC', [
            'ptc' => $ptcWithData,
            'stockItems' => $ptcItems,
            'product' => $product,
            'stages' => $stages,
            'startStage' => $startStage,
            'endStage' => $endStage,
            'employees' => $employees,
            'vendors' => $vendors,
            'materials' => $materials,
            'stock' => $stock,
            'pstock' => $pstock,
            // Batch quantities per stage (own lines left out) pre-filled with what the PTC takes now
            'batchChoices' => $this->stockBatchRepository->batchChoices($productTypeId, $ptc->order_id, $id),
            'picks' => $this->stockBatchRepository->recordPicks($id),
        ]);
    }

    /**
     * Update PTC record
     */
    public function ptcUpdate(Request $request, $id)
    {
        $this->authorize('edit', Stock::class);
        $request->validate([
            'quantity' => 'nullable|array',
            'quantity.*' => 'nullable|numeric|min:0|decimal:0,2',
        ]);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc) {
            return redirect()->route('ptc')->with('fails', 'PTC record not found');
        }

        // Check if PTC can be edited
        $movements = Stock::where('ptc_id', $id)->where('stock_type', 1)->count();
        if ($movements > 0) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot edit PTC after stage movement');
        }

        // Normalize item rows the same way ptcStore() stored them (material rows post
        // product_type_id/stage_id = 0, "no component" must be NULL), otherwise
        // unchanged items fail to match and are deleted and re-created with wrong keys.
        $ptcProductTypeId = DB::table('stock_items')->where('stock_id', $id)->where('product_type_id', '>', 0)->value('product_type_id');
        $items = $request->input();
        $items['quantity'] = $items['quantity'] ?? [];
        foreach ($items['quantity'] as $key => $quantity) {
            $items['product_type_id'][$key] = ($items['product_type_id'][$key] ?? 0) ?: $ptcProductTypeId;
            // Lines without a stage were stored at the start stage (see ptcStore)
            $items['stage_id'][$key] = ($items['stage_id'][$key] ?? 0) ?: ($ptc->start_stage_id ?: $ptc->issue_for);
            $items['material_id'][$key] = $items['material_id'][$key] ?? 0;
            $items['component_id'][$key] = ($items['component_id'][$key] ?? null) ?: null;
        }

        try {
            // Components are taken from their own stages (where their stock is), not the PTC's start
            // stage: one row per component stage. The PTC's own lines count as available again.
            $componentQty = [];
            foreach ($items['quantity'] as $key => $quantity) {
                if ($items['component_id'][$key] && $quantity > 0) {
                    $componentQty[$items['component_id'][$key]] = ($componentQty[$items['component_id'][$key]] ?? 0) + (float) $quantity;
                    unset($items['quantity'][$key]);
                }
            }
            foreach ($componentQty as $componentId => $quantity) {
                foreach ($this->stockBatchRepository->componentStageSplit($componentId, $quantity, $ptc->order_id, $id) as $stageId => $stageQty) {
                    $items['quantity'][] = $stageQty;
                    $key = array_key_last($items['quantity']);
                    $items['product_type_id'][$key] = $ptcProductTypeId;
                    $items['stage_id'][$key] = $stageId;
                    $items['material_id'][$key] = 0;
                    $items['component_id'][$key] = $componentId;
                }
            }

            DB::transaction(function () use ($ptc, $request, $id, $items) {
                $this->stockItemRepository->lockMaterials((array) ($items['material_id'] ?? []));
                // Update PTC record
                $ptc->update([
                    'stock_date' => $request->input('stock_date', $ptc->stock_date),
                    'table_name' => $request->input('table_name', $ptc->table_name),
                    'employee_id' => $request->input('employee_id', $ptc->employee_id),
                    'description' => $request->input('description'),
                ]);

                // Update stock items
                $this->stockItemRepository->update($id, $items);
                $this->stockBatchRepository->allocateRecord($id, (array) $request->input('batch_qty', []));
                $this->stockItemRepository->assertMaterialsAvailable((array) ($items['material_id'] ?? []), [(int) $id]);
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        return redirect()->route('ptc.show', $id)->with('success', 'PTC Updated Successfully');
    }

    /**
     * Show PTC Issuance Form (separate page for issuing materials/products)
     */
    public function ptcIssueForm($id)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc || $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot issue - PTC not found or already completed');
        }

        // Get PTC items
        $ptcItems = $this->stockItemRepository->get($id);

        // Get employees and vendors
        $employees = $this->employeeRepository->allActive();
        $vendors = $this->vendorRepository->worker();

        // Get material stock for issuance
        $stock = $this->stockItemRepository->stock();
        // Product stock this PTC may issue: its order's batches + free stock
        $pstock = $this->stockBatchRepository->allowedStock($ptc->order_id);

        // Get product details
        $productTypeId = $ptcItems->first()->product_type_id ?? null;
        $product = null;
        $stages = collect();

        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $stages = $this->headRepository->getByIds($stageIds);
            }
        }

        // Get materials linked to this product type (BOM only)
        $materials = collect();
        $productComponents = collect();
        if ($productTypeId) {
            // Get from product_materials table
            $productMaterialIds = \DB::table('product_materials')
                ->where('product_type_id', $productTypeId)
                ->where(function($query) {
                    $query->where('component_type', 'material')
                          ->orWhereNull('component_type');
                })
                ->pluck('material_id')
                ->toArray();

            // Also get from products.material_id (pipe-separated)
            if ($product && $product->material_id) {
                $productMaterialIdsFromProduct = array_filter(explode('|', $product->material_id));
                $productMaterialIds = array_unique(array_merge($productMaterialIds, $productMaterialIdsFromProduct));
            }

            if (!empty($productMaterialIds)) {
                $materials = \DB::table('materials')
                    ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
                    ->whereIn('materials.material_id', $productMaterialIds)
                    ->select('materials.*', 'uhead.name as unit')
                    ->get();
            }

            // Get product components (other products used in manufacturing this product)
            $productComponents = $this->productMaterialRepository->getProductComponents($productTypeId);

            // Add stock info for each product component
            $productComponentsWithStock = [];
            foreach ($productComponents as $component) {
                // What can actually be issued: the component's stock at its own stages, from the PTC order's
                // batches + free stock (rejected excluded) - the same figure the issue is validated against
                $totalStock = $this->stockBatchRepository->componentStock($component->component_pt_id, $ptc->order_id)->sum();
                $productComponentsWithStock[] = [
                    'product_material_id' => $component->product_material_id,
                    'component_product_type_id' => $component->component_pt_id,
                    'article_no' => $component->article_no,
                    'product_name' => $component->product_name,
                    'size_name' => $component->size_name,
                    'quantity' => $component->quantity,
                    'available_stock' => $totalStock,
                ];
            }
            $productComponents = collect($productComponentsWithStock);
        }

        // Get PTC with joined data
        $ptcWithData = Stock::where('stocks.stock_id', $id)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('heads as current_stage', 'current_stage.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'orders.job_no', 'current_stage.name as current_stage_name')
            ->first();

        // Get all issuance records for this PTC
        $issuances = Stock::where('ptc_id', $id)
            ->where('stock_type', 2)
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.issue_for')
            ->select('stocks.*', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'stage_head.name as stage_name')
            ->orderBy('stocks.stock_date', 'desc')
            ->get();

        // Issuing from a stage of this PTC's stock ("Transfer to Stage") or from the current
        // stage; Issue For defaults to the next stage in the product's sequence
        $fromStageId = request('source') === 'ptc' && (int) request('stage') ? (int) request('stage') : $ptc->current_stage_id;

        return view('ptcIssuance', [
            'fromStageId' => $fromStageId,
            'defaultIssueFor' => $this->ptcStockRepository->nextStageId($ptc, $stages, $fromStageId),
            'endStageId' => $this->ptcStockRepository->endStageId($ptc, $stages),
            'issueStages' => $this->ptcStockRepository->issueStages($ptc, $stages),
            'issuanceSeq' => $this->ptcStockRepository->issuances($id)->pluck('seq_no', 'stock_id'),
            'stageMoves' => $this->ptcStockRepository->movementStages($id),
            'virtualStock' => $this->ptcStockRepository->virtualStock($id)->filter(fn ($row) => $row->available > 0)->values(),
            'ptc' => $ptcWithData,
            'ptcItems' => $ptcItems,
            'product' => $product,
            'stages' => $stages,
            'employees' => $employees,
            'vendors' => $vendors,
            'materials' => $materials,
            'productComponents' => $productComponents,
            'stock' => $stock,
            'pstock' => $pstock,
            'issuances' => $issuances,
            'batchChoices' => $this->stockBatchRepository->batchChoices($product->product_type_id ?? null, $ptc->order_id),
        ]);
    }

    /**
     * Store PTC Issuance
     */
    public function ptcIssueStore(PtcIssueRequest $request, $id)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc || $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot issue - PTC completed');
        }

        // Product lines with source 'ptc' are transferred out of this PTC's own stock;
        // everything else is issued from general stock (validated + stored under a lock)
        $header = [
            'table_name' => $request->input('table_name', 'employee'),
            'employee_id' => $request->input('employee_id', 0),
            'stock_date' => $request->input('stock_date', now()->toDateString()),
            'issue_for' => $request->input('issue_for', $ptc->current_stage_id),
            'description' => $request->input('description'),
        ];

        try {
            $this->ptcStockRepository->issue($id, $header, $this->ptcItemLines($request, ''), (array) $request->input('batch_qty', []));
        } catch (PtcStockException $e) {
            return redirect()->back()->withInput()->with('fails', $e->getMessage());
        }

        return redirect()->route('ptc.show', $id)->with('success', 'Issuance created successfully');
    }

    /**
     * Show PTC Issuance Edit Form
     */
    public function ptcIssueEdit($id, $issuanceId)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();
        $issuance = Stock::where('stock_id', $issuanceId)->where('ptc_id', $id)->first();

        if (!$ptc || !$issuance) {
            return redirect()->route('ptc.show', $id)->with('fails', 'PTC or Issuance not found');
        }

        // Check if issuance has any receivings (cannot edit if received)
        $hasReceivings = Stock::where('issue_id', $issuanceId)->where('stock_type', 1)->exists();
        if ($hasReceivings) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot edit issuance after receiving has occurred');
        }

        // Get issuance items
        $issuanceItems = $this->stockItemRepository->get($issuanceId);

        // Get employees and vendors
        $employees = $this->employeeRepository->wages();
        $vendors = $this->vendorRepository->worker();

        // Get product details
        $ptcItems = $this->stockItemRepository->get($id);
        $productTypeId = $ptcItems->first()->product_type_id ?? null;
        $product = null;
        $stages = collect();

        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $stages = $this->headRepository->getByIds($stageIds);
            }
        }

        // Get PTC with joined data
        $ptcWithData = Stock::where('stocks.stock_id', $id)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('heads as current_stage', 'current_stage.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'orders.job_no', 'current_stage.name as current_stage_name')
            ->first();

        return view('editPtcIssuance', [
            'ptc' => $ptcWithData,
            'issuance' => $issuance,
            'issuanceRef' => $this->ptcStockRepository->references($id)[$issuanceId] ?? null,
            'issuanceItems' => $issuanceItems,
            'product' => $product,
            // Only this PTC's own stages (start..end) can be issued for
            'stages' => $this->ptcStockRepository->issueStages($ptc, $stages),
            'employees' => $employees,
            'vendors' => $vendors,
        ]);
    }

    /**
     * Update PTC Issuance
     */
    public function ptcIssueUpdate(PtcIssueRequest $request, $id, $issuanceId)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();
        $issuance = Stock::where('stock_id', $issuanceId)->where('ptc_id', $id)->first();

        if (!$ptc || !$issuance) {
            return redirect()->route('ptc.show', $id)->with('fails', 'PTC or Issuance not found');
        }

        $header = [
            'stock_date' => $request->input('stock_date', $issuance->stock_date),
            'table_name' => $request->input('table_name', $issuance->table_name),
            'employee_id' => $request->input('employee_id', $issuance->employee_id),
            'issue_for' => $request->input('issue_for', $issuance->issue_for),
            'description' => $request->input('description', $issuance->description),
        ];

        // stock_item_id => quantity (items of other records are ignored by the repository)
        $quantities = $request->input('quantity', []);
        $itemQuantities = [];
        foreach ($request->input('stock_item_id', []) as $key => $stockItemId) {
            $itemQuantities[$stockItemId] = (float) ($quantities[$key] ?? 0);
        }

        try {
            $this->ptcStockRepository->updateIssuance($id, $issuanceId, $header, $itemQuantities);
        } catch (PtcStockException $e) {
            return redirect()->route('ptc.show', $id)->with('fails', $e->getMessage());
        }

        return redirect()->route('ptc.show', $id)->with('success', 'Issuance updated successfully');
    }

    /**
     * Receiving is always recorded against a specific issuance (so it can be matched
     * to what is outstanding). Open the only receivable issuance directly, otherwise
     * send the user to the issuance list to pick one.
     */
    public function ptcReceiveForm($id)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc || $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot receive - PTC not found or already completed');
        }

        $receivable = $this->ptcStockRepository->issuanceBalances($id)->filter(fn ($balance) => $balance['can_receive']);

        if ($receivable->count() === 1) {
            return redirect()->route('ptc.receive.issuance', [$id, $receivable->keys()->first()]);
        }

        return redirect()->route('ptc.show', $id)->with('fails', $receivable->isEmpty()
            ? 'Nothing is waiting to be received on this PTC.'
            : 'Select the issuance to receive against (Issuance Records > Add Receiving).');
    }

    /**
     * Show PTC Receiving Form for a specific issuance
     */
    public function ptcReceiveFromIssuance($id, $issuanceId)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc || $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot receive - PTC not found or already completed');
        }

        // Get the specific issuance record
        // For initial PTC issuance (is_ptc_master=1), the stock_id equals issuanceId
        // For subsequent issuances, ptc_id equals the PTC's stock_id
        $issuance = Stock::where('stock_id', $issuanceId)
            ->where(function($q) use ($id) {
                $q->where('ptc_id', $id)
                  ->orWhere(function($q2) use ($id) {
                      // Initial PTC record: stock_id = id AND is_ptc_master = 1
                      $q2->where('stock_id', $id)->where('is_ptc_master', 1);
                  });
            })
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'employees.name as employee_name', 'employees.employee_no',
                'vendors.fname as vendor_name', 'vendors.vendor_no')
            ->first();

        if (!$issuance) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Issuance record not found');
        }

        // Issued / received / outstanding for this issuance
        $balance = $this->ptcStockRepository->issuanceBalances($id)->get($issuanceId);
        if (!$balance['can_receive']) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Everything issued on this issuance has already been received.');
        }

        // Get items from this specific issuance
        $issueItem = \DB::table('stock_items')
            ->where('stock_items.stock_id', $issuanceId)
            ->join('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('product_materials', function ($join) {
                $join->on('product_materials.product_type_id', '=', 'stock_items.product_type_id')
                    ->on('product_materials.material_id', '=', 'stock_items.material_id');
            })
            ->leftJoin('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->join('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->leftJoin('heads as puhead', 'puhead.head_id', '=', 'products.unit_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->leftJoin('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
            ->leftJoin('products as cp', 'cp.product_id', '=', 'cpt.product_id')
            ->leftJoin('heads as cshead', 'cshead.head_id', '=', 'cpt.size_id')
            ->select('stock_items.*', 'products.product_id', 'products.name as pname', 'products.article_no',
                'materials.material_id', 'materials.name', 'uhead.name as uname', 'shead.name as sname',
                'sthead.name as stage', 'puhead.name as puname', 'product_materials.quantity as pqty',
                'cp.article_no as component_article_no', 'cp.name as component_name', 'cshead.name as component_size')
            ->orderBy('products.product_id')
            ->get();

        // Get PTC items
        $ptcItems = $this->stockItemRepository->get($id);
        $productTypeId = $ptcItems->first()->product_type_id ?? null;

        // Get product details
        $product = null;
        $stages = collect();

        if ($productTypeId) {
            $product = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_type_id', $productTypeId)
                ->select('product_types.*', 'products.*', 'size_head.name as size_name')
                ->first();

            if ($product && $product->stage_ids) {
                $stageIds = explode('|', $product->stage_ids);
                $stages = $this->headRepository->getByIds($stageIds);
            }
        }

        // Get employees and vendors
        $employees = $this->employeeRepository->wages();
        $vendors = $this->vendorRepository->worker();

        // Get PTC with joined data (including current stage name)
        $ptcWithData = Stock::where('stocks.stock_id', $id)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('heads as current_stage', 'current_stage.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'orders.job_no', 'current_stage.name as current_stage_name')
            ->first();

        // Get already received items for this issuance
        $rstock = \DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->where('stocks.issue_id', $issuanceId)
            ->where('stocks.stock_type', 1)
            ->select(
                'stock_items.product_type_id',
                'stock_items.material_id',
                \DB::raw('SUM(stock_items.quantity) AS rqty')
            )
            ->groupBy('stock_items.product_type_id', 'stock_items.material_id')
            ->get();

        // Get receive totals summary
        $issueSum = \DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->where('stocks.issue_id', $issuanceId)
            ->where('stocks.stock_type', 1)
            ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->leftJoin('heads as puhead', 'puhead.head_id', '=', 'products.unit_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->leftJoin('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
            ->leftJoin('products as cp', 'cp.product_id', '=', 'cpt.product_id')
            ->leftJoin('heads as cshead', 'cshead.head_id', '=', 'cpt.size_id')
            ->groupBy('stock_items.product_type_id', 'stock_items.material_id', 'stock_items.stage_id', 'stock_items.component_product_type_id')
            ->selectRaw('stock_items.product_type_id, stock_items.material_id, stock_items.stage_id, stock_items.component_product_type_id,
                SUM(stock_items.quantity) as total_quantity, products.article_no, products.name as pname,
                materials.name, shead.name as sname, sthead.name as stage, uhead.name as uname, puhead.name as puname,
                cp.article_no as component_article_no, cp.name as component_name, cshead.name as component_size')
            ->get();

        // Calculate average for materials
        $average = [];
        foreach ($issueItem as $item) {
            if ($item->material_id) {
                $key = $item->product_type_id;
                $currentAvg = $item->pqty != 0 ? bcdiv($item->quantity, $item->pqty, 1) : '0';
                $average[$key]['min_avg'] = isset($average[$key]) ? min($average[$key]['min_avg'], $currentAvg) : $currentAvg;
            }
        }

        // Get all receiving records for this issuance
        $receivings = Stock::where('issue_id', $issuanceId)
            ->where('stock_type', 1)
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->leftJoin('heads as stage_head', 'stage_head.head_id', '=', 'stocks.current_stage_id')
            ->select('stocks.*', 'employees.name as employee_name', 'vendors.fname as vendor_name', 'stage_head.name as stage_name')
            ->orderBy('stocks.stock_date', 'desc')
            ->get();

        // Get product components that were issued (for receiving back unused components)
        $issuedComponents = collect();
        if ($productTypeId) {
            // Get all issued component items for this specific issuance
            $issuedComponents = \DB::table('stock_items')
                ->where('stock_items.stock_id', $issuanceId)
                ->where('stock_items.component_product_type_id', '>', 0)
                ->join('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
                ->join('products as cp', 'cp.product_id', '=', 'cpt.product_id')
                ->join('heads as csize', 'csize.head_id', '=', 'cpt.size_id')
                ->leftJoin('heads as puhead', 'puhead.head_id', '=', 'cp.unit_id')
                ->select(
                    'stock_items.component_product_type_id',
                    'cp.article_no as component_article_no',
                    'cp.name as component_name',
                    'csize.name as component_size',
                    'puhead.name as component_unit',
                    \DB::raw('SUM(stock_items.quantity) as issued_quantity')
                )
                ->groupBy('stock_items.component_product_type_id', 'cp.article_no', 'cp.name', 'csize.name', 'puhead.name')
                ->get();

            // Returned so far (unused / damaged) and still returnable: the same figures the
            // repository validates against
            foreach ($issuedComponents as $component) {
                $line = $balance['components'][$component->component_product_type_id] ?? [];
                $component->unused_quantity = $line['unused'] ?? 0;
                $component->damaged_quantity = $line['damaged'] ?? 0;
                $component->receivable_quantity = $line['returnable'] ?? 0;
            }
        }

        return view('ptcReceiving', [
            'ptc' => $ptcWithData,
            'ptcItems' => $ptcItems,
            'product' => $product,
            'stages' => $stages,
            'employees' => $employees,
            'vendors' => $vendors,
            'issueItem' => $issueItem,
            'rstock' => $rstock,
            'issueSum' => $issueSum,
            'average' => $average,
            'receivings' => $receivings,
            'issuedComponents' => $issuedComponents,
            'issuance' => $issuance,
            'issuanceSeqNo' => $balance['seq_no'],
            'ptcRefs' => $this->ptcStockRepository->references($id),
            'stageMoves' => $this->ptcStockRepository->movementStages($id),
            'balance' => $balance,
            // Product issued for Stage N is received into Stage N
            'receiveStageId' => $issuance->issue_for ?: $ptc->current_stage_id,
        ]);
    }

    /**
     * Store PTC Receiving against one issuance. Product received goes into this PTC's
     * virtual stock (not general stock) and is capped at what is still outstanding.
     */
    public function ptcReceiveStore(PtcReceiveRequest $request, $id)
    {
        $this->authorize('edit', Stock::class);

        $issuanceId = $request->input('issue_id');
        if (!$issuanceId) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Select the issuance to receive against.');
        }

        $header = [
            'table_name' => $request->input('table_name', 'employee'),
            'employee_id' => $request->input('employee_id', 0),
            'stock_date' => $request->input('stock_date', now()->toDateString()),
            'description' => $request->input('description'),
        ];

        try {
            $this->ptcStockRepository->receive($id, $issuanceId, $header, $this->ptcItemLines($request, 'r_'));
        } catch (PtcStockException $e) {
            return redirect()->back()->withInput()->with('fails', $e->getMessage());
        }

        return redirect()->route('ptc.show', $id)->with('success', 'Receiving recorded successfully');
    }

    /**
     * Release part of this PTC's virtual stock to general stock.
     */
    public function ptcRelease(PtcReleaseRequest $request, $id)
    {
        $this->authorize('edit', Stock::class);

        $data = $request->validated();

        try {
            $this->ptcStockRepository->release($id, [[
                'product_type_id' => $data['product_type_id'],
                'stage_id' => $data['stage_id'],
                'quantity' => $data['quantity'],
            ]], $data['stock_date'], $data['description'] ?? null);
        } catch (PtcStockException $e) {
            return redirect()->route('ptc.show', $id)->with('fails', $e->getMessage());
        }

        return redirect()->route('ptc.show', $id)->with('success', 'Released ' . $data['quantity'] . ' to general stock');
    }

    /**
     * Zip the parallel item arrays posted by the PTC issue/receive forms into lines.
     * Issue form: quantity[], product_type_id[], material_id[], stage_id[], component_id[], source[]
     * Receive form: r_quantity[], ..., r_work_logs[], r_component_product_type_id[]
     */
    private function ptcItemLines(Request $request, string $prefix): array
    {
        $componentField = $prefix === 'r_' ? 'r_component_product_type_id' : 'component_id';
        $fields = [
            'product_type_id' => $prefix . 'product_type_id',
            'material_id' => $prefix . 'material_id',
            'stage_id' => $prefix . 'stage_id',
            'work_logs' => $prefix . 'work_logs',
            'component_id' => $componentField,
            'source' => $prefix . 'source',
        ];
        $values = array_map(fn ($field) => (array) $request->input($field, []), $fields);

        $lines = [];
        foreach ((array) $request->input($prefix . 'quantity', []) as $key => $quantity) {
            $line = ['quantity' => $quantity];
            foreach ($values as $name => $column) {
                $line[$name] = $column[$key] ?? null;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Move PTC to next stage (manual stage advancement)
     */
    public function ptcNextStage(Request $request, $id)
    {
        $this->authorize('edit', Stock::class);

        $ptc = Stock::where('stock_id', $id)->where('is_ptc_master', 1)->first();

        if (!$ptc || $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot advance - PTC not found or already completed');
        }

        // Get product stages
        $ptcItems = $this->stockItemRepository->get($id);
        $productTypeId = $ptcItems->first()->product_type_id ?? null;

        if (!$productTypeId) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot find product for PTC');
        }

        $product = \DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->where('product_type_id', $productTypeId)
            ->first();

        if (!$product || !$product->stage_ids) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Cannot find stages for product');
        }

        $stageIds = explode('|', $product->stage_ids);
        $currentStageIndex = array_search($ptc->current_stage_id, $stageIds);
        $endStageIndex = array_search($ptc->end_stage_id, $stageIds);
        $endStageIndex = $endStageIndex === false ? count($stageIds) - 1 : $endStageIndex;

        if ($currentStageIndex === false || $currentStageIndex >= $endStageIndex) {
            return redirect()->route('ptc.show', $id)->with('fails', 'Already at the final stage of this PTC - use Complete PTC instead');
        }

        // Guard: this action advances current_stage_id directly with no receive/issue
        // records of its own, so it must not be used while product quantity issued for
        // the current stage is still outstanding (unreceived) - otherwise the PTC's
        // stage pointer would race ahead of the actual physical stock movement history.
        $outstanding = $this->ptcStockRepository->outstandingForStage($id, $ptc->current_stage_id);
        if ($outstanding > 0) {
            return redirect()->route('ptc.show', $id)->with('fails', "Cannot advance - {$outstanding} pieces issued for the current stage have not been received back yet. Please receive the outstanding items first.");
        }

        // Move to next stage
        $nextStageId = $stageIds[$currentStageIndex + 1];
        $nextNextStageId = isset($stageIds[$currentStageIndex + 2]) ? $stageIds[$currentStageIndex + 2] : null;

        $ptc->update([
            'current_stage_id' => $nextStageId,
            'next_stage_id' => $nextNextStageId,
        ]);

        // Get stage names for success message
        $nextStageName = \DB::table('heads')->where('head_id', $nextStageId)->value('name');

        return redirect()->route('ptc.show', $id)->with('success', "PTC moved to stage: {$nextStageName}");
    }

    /**
     * Finish PTC: Completed at its end stage (see PtcStockRepository::finish), otherwise, or
     * when the user chose it (early), Closed early. Only the PTC status changes: the current stage is kept, stages keep
     * their actual status and no stock movement is created. Blocked while product
     * is still outstanding with workers or PTC stock has not been transferred/released.
     */
    public function ptcClose(Request $request, $id)
    {
        $this->authorize('edit', Stock::class);

        try {
            $status = $this->ptcStockRepository->finish($id, $request->boolean('early'));
        } catch (PtcStockException $e) {
            return redirect()->route('ptc.show', $id)->with('fails', $e->getMessage());
        }

        return redirect()->route('ptc.show', $id)->with('success', $status == Stock::STATUS_PTC_COMPLETED
            ? 'PTC completed'
            : 'PTC closed early - production stopped before its end stage');
    }

    /**
     * The combined "Move Stage" page recorded receipts without linking them to the
     * issuance they belong to and issued the next stage from general stock, which
     * breaks issuance balances and PTC stock. Its link was already disabled in the
     * PTC list; stage work is done from the PTC page (Issue / Add Receiving /
     * Transfer / Release / Move to Next Stage).
     */
    public function ptcMoveStageForm($id)
    {
        $this->authorize('edit', Stock::class);

        return redirect()->route('ptc.show', $id)->with('fails', 'Use the Issue, Add Receiving and Move to Next Stage actions on this page to move production between stages.');
    }

    public function ptcMoveStage(Request $request, $id)
    {
        $this->authorize('edit', Stock::class);
        return $this->ptcMoveStageForm($id);
    }

    /**
     * AJAX: Get products for PTC (with size)
     */
    public function ajaxPtcProducts(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        $orderId = $request->get('order_id');

        if ($orderId && $orderId != '0') {
            // Get products from order
            $products = \DB::table('order_items')
                ->join('product_types', 'product_types.product_type_id', '=', 'order_items.product_type_id')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('order_items.order_id', $orderId)
                ->select(
                    'product_types.product_type_id',
                    'products.name as product_name',
                    'products.article_no',
                    'size_head.name as size_name',
                    'products.stage_ids'
                )
                ->distinct()
                ->get();
        } else {
            // Get all active products
            $products = \DB::table('product_types')
                ->join('products', 'products.product_id', '=', 'product_types.product_id')
                ->join('heads as size_head', 'size_head.head_id', '=', 'product_types.size_id')
                ->where('product_types.product_type_status', 1)
                ->select(
                    'product_types.product_type_id',
                    'products.name as product_name',
                    'products.article_no',
                    'size_head.name as size_name',
                    'products.stage_ids'
                )
                ->get();
        }

        return response()->json(['data' => $products]);
    }

    /**
     * AJAX: Get stages for a product
     */
    public function ajaxPtcStages(Request $request)
    {
        $this->authorizeAny([['access', Stock::class], ['stocks_access', Stock::class], ['access', Purchase::class], ['access', Delivery::class], ['access', Order::class], ['access', Product::class]]);
        $productTypeId = $request->get('product_type_id');

        if (!$productTypeId) {
            return response()->json(['data' => []]);
        }

        $stages = $this->headRepository->getStageAjax($productTypeId);

        return response()->json(['data' => $stages]);
    }

    /**
     * What deleting an issuance, receiving, machine issuance or PTC would affect (JSON).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', $this->deletePolicyTarget(Stock::findOrFail($id)));

        return $this->deletionCheckResponse($this->stockRepository->deletionImpact($id));
    }

    /**
     * Deletes an issuance, receiving, machine material issuance or a whole PTC (no receivings yet).
     */
    public function destroy($id)
    {
        $stock = Stock::findOrFail($id);
        $this->authorize('delete', $this->deletePolicyTarget($stock));
        $listing = match ($this->stockRepository->documentKind($stock)) {
            'ptc' => route('ptc'),
            'machine' => route('missue'),
            'receiving' => route('receiveIssue'),
            default => route('issue'),
        };

        return $this->runDeletion(
            $this->stockRepository->deletionImpact($id),
            fn () => $this->stockRepository->deleteDocument($id),
            $listing
        );
    }

    /** Machine material issuances are deleted with their own permission, everything else with PTC & Issuances. */
    private function deletePolicyTarget(Stock $stock): string
    {
        return $this->stockRepository->documentKind($stock) === 'machine' ? MachineIssuance::class : Stock::class;
    }
}
