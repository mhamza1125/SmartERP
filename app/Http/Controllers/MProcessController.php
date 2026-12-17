<?php

namespace App\Http\Controllers;

use App\Models\Material;
use App\Http\Requests\PurchaseRequest;
use App\Models\Purchase;
use App\Models\Stock;
use App\Repositories\MaterialRepository;
use App\Repositories\MProcessRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PurchaseItemRepository;
use App\Repositories\PurchaseRepository;
use App\Repositories\ReceiveMaterialRepository;
use App\Repositories\ReturnMaterialRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\StockRepository;
use App\Repositories\TransactionRepository;
use App\Repositories\VendorRepository;
use App\Exceptions\DocumentLockedException;
use App\Exceptions\StockBatchException;
use Illuminate\Support\Facades\DB;

class MProcessController extends Controller
{
    protected $orderRepository;

    protected $vendorRepository;

    protected $mprocessRepository;

    protected $materialRepository;

    protected $purchaseRepository;

    protected $stockRepository;

    protected $stockItemRepository;

    protected $transactionRepository;

    protected $purchaseItemRepository;

    protected $returnMaterialRepository;

    protected $receiveMaterialRepository;

    public function __construct(
        OrderRepository $orderRepository,
        VendorRepository $vendorRepository,
        MProcessRepository $mprocessRepository,
        PurchaseRepository $purchaseRepository,
        MaterialRepository $materialRepository,
        StockRepository $stockRepository,
        StockItemRepository $stockItemRepository,
        TransactionRepository $transactionRepository,
        PurchaseItemRepository $purchaseItemRepository,
        ReturnMaterialRepository $returnMaterialRepository,
        ReceiveMaterialRepository $receiveMaterialRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->orderRepository = $orderRepository;
        $this->vendorRepository = $vendorRepository;
        $this->mprocessRepository = $mprocessRepository;
        $this->purchaseRepository = $purchaseRepository;
        $this->materialRepository = $materialRepository;
        $this->stockRepository = $stockRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->transactionRepository = $transactionRepository;
        $this->purchaseItemRepository = $purchaseItemRepository;
        $this->returnMaterialRepository = $returnMaterialRepository;
        $this->receiveMaterialRepository = $receiveMaterialRepository;
    }

    public function index()
    {
        $this->authorize('access', Material::class);
        $purchase = $this->purchaseRepository->mprocess();

        return view('mprocess', [
            'purchase' => $purchase,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Material::class);
        $order = $this->orderRepository->active();
        // $vendor = $this->vendorRepository->all();
        $vendor = $this->vendorRepository->vendor();
        $material = $this->materialRepository->all();
        $stock = $this->stockItemRepository->stock();
        $count = $this->purchaseRepository->refNo();

        return view('addMProcess', [
            'count' => $count,
            'stock' => $stock,
            'order' => $order,
            'vendor' => $vendor,
            'material' => $material,
        ]);
    }

    public function store(PurchaseRequest $request)
    {
        $this->authorize('create', Material::class);
        $validatedData = $request->validated();
        if (! $request->has('total')) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }
        // One transaction; the raw material sent out may not go below 0 (row lock, then check)
        try {
            $getId = \App\Support\DocumentNumbers::saving(function () use ($validatedData) {
                $this->stockItemRepository->lockMaterials((array) ($validatedData['amaterial_id'] ?? []));
                $getId = $this->purchaseRepository->store($validatedData);
                $stockIds = $this->storeAll($getId, $validatedData);
                $this->stockItemRepository->assertMaterialsAvailable((array) ($validatedData['amaterial_id'] ?? []), $stockIds);

                return $getId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        return redirect()->route('mprocess.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    public function show($id)
    {
        $this->authorize('show', Material::class);
        $purchase = $this->purchaseRepository->get($id);
        $purchaseItem = $this->mprocessRepository->get($id);
        $receiveSum = $this->receiveMaterialRepository->rSum($id);
        $receiveAll = $this->receiveMaterialRepository->rAll($id);
        $receiveTimes = $this->receiveMaterialRepository->times($id);
        $returnAll = $this->returnMaterialRepository->rAll($id);
        $returnTimes = $this->returnMaterialRepository->times($id);
        $transaction = $this->transactionRepository->getPPayment($id);

        return view('purchaseInfo', [
            'process' => '1', // To tell MProcess Page
            'purchase' => $purchase,
            'transaction' => $transaction,
            'purchaseItem' => $purchaseItem,
            'receiveSum' => $receiveSum,
            'receiveAll' => $receiveAll,
            'receiveTimes' => $receiveTimes,
            'count' => $receiveTimes->count(),
            'returnAll' => $returnAll,
            'returnTimes' => $returnTimes,
            'count2' => $returnTimes->count(),
        ]);
    }

    /**
     * Print material process information
     */
    public function printMProcess($id)
    {
        $this->authorize('show', Material::class);
        $purchase = $this->purchaseRepository->get($id);
        $purchaseItem = $this->mprocessRepository->get($id);
        $receiveSum = $this->receiveMaterialRepository->rSum($id);
        $receiveAll = $this->receiveMaterialRepository->rAll($id);
        $receiveTimes = $this->receiveMaterialRepository->times($id);
        $returnAll = $this->returnMaterialRepository->rAll($id);
        $returnTimes = $this->returnMaterialRepository->times($id);
        $transaction = $this->transactionRepository->getPPayment($id);

        return view('print.mprocess', [
            'purchase' => $purchase,
            'transaction' => $transaction,
            'purchaseItem' => $purchaseItem,
            'receiveSum' => $receiveSum,
            'receiveAll' => $receiveAll,
            'receiveTimes' => $receiveTimes,
            'count' => $receiveTimes->count(),
            'returnAll' => $returnAll,
            'returnTimes' => $returnTimes,
            'count2' => $returnTimes->count(),
        ]);
    }

    public function edit(Purchase $id)
    {
        $this->authorize('edit', Material::class);
        $order = $this->orderRepository->active();
        $vendor = $this->vendorRepository->all();
        $material = $this->materialRepository->all();
        $stock = $this->stockItemRepository->stock();
        $purchaseItem = $this->mprocessRepository->get($id->purchase_id);

        return view('editMProcess', [
            'purchase' => $id,
            'order' => $order,
            'stock' => $stock,
            'vendor' => $vendor,
            'material' => $material,
            'purchaseItem' => $purchaseItem,
        ]);
    }

    public function update(PurchaseRequest $request, $id)
    {
        $this->authorize('edit', Material::class);
        if (! $request->has('total')) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }
        $data = $request->validated();
        $header = array_intersect_key($data, array_flip(['vendor_id', 'order_id', 'description', 'purchase_date', 'require_date']));
        try {
            DB::transaction(function () use ($data, $header, $id) {
                $this->stockItemRepository->lockMaterials((array) ($data['amaterial_id'] ?? []));
                DB::table('purchase_items')->where('purchase_id', $id)->orderBy('purchase_item_id')->lockForUpdate()->pluck('purchase_item_id');
                $this->purchaseRepository->update($id, $header);

                // Lines are rewritten as new rows; once something was received that would orphan the
                // receipt, so received processing orders keep their lines (D4)
                $unchanged = $this->mprocessRepository->linesUnchanged((int) $id, $data);
                if ($this->purchaseItemRepository->receivedByLine((int) $id)->filter(fn ($q) => $q > 0.0001)->isNotEmpty()) {
                    if (! $unchanged) {
                        throw new DocumentLockedException('Something was already received on this processing order, so its lines cannot be changed.'.DocumentLockedException::ASK_ADMIN);
                    }

                    return;
                }
                if ($unchanged) {
                    return;
                }
                $this->mprocessRepository->delete($id);
                $stockIds = $this->storeAll($id, $data);
                $this->stockItemRepository->assertMaterialsAvailable((array) ($data['amaterial_id'] ?? []), $stockIds);
            });
        } catch (StockBatchException|DocumentLockedException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }

        return redirect()->route('mprocess.show', $id)->with('success', 'Record Updated Successfully');
    }


    /** @return array<int> the stocks rows created for the material sent out */
    private function storeAll($getId, $validatedData): array
    {
        $stockIds = [];
        $amaterials = $validatedData['amaterial_id'];
        $bmaterials = $validatedData['bmaterial_id'];
        $aquantities = $validatedData['aquantity'];
        $bquantities = $validatedData['bquantity'];
        $prices = $validatedData['price'];

        foreach ($prices as $key => $price) {
            $amaterial = $amaterials[$key] ?? null;
            $bmaterial = $bmaterials[$key] ?? null;
            $aquantity = $aquantities[$key] ?? null;
            $bquantity = $bquantities[$key] ?? null;
            $total = round((float) $price * (float) $bquantity, 2);

            $purchaseItem = [
                'purchase_id' => $getId,
                'product_type_id' => 0,
                'product_stage_id' => 0,
                'material_id' => $bmaterial,
                'price' => $price,
                'quantity' => $bquantity,
                'total' => $total,
            ];

            // Create a real stock header for the raw material being sent out for
            // processing (stock_type=2 issuance, status=Material Processing). Without
            // this, the stock_item below had no matching `stocks` row to join to and
            // its quantity was silently excluded from every stock balance calculation,
            // so the raw material consumed here never actually left available stock.
            $stockNo = $this->stockRepository->refNo();
            $stockId = $this->stockRepository->store([
                'stock_no' => $stockNo,
                'order_id' => 0,
                'table_name' => 'mprocess',
                'employee_id' => 0,
                'stock_type' => 2,
                'stock_date' => now()->format('Y-m-d'),
                'stock_status' => Stock::STATUS_MATERIAL_PROCESSING,
                'description' => 'Material sent for processing (Purchase #'.$getId.')',
            ]);
            $stockIds[] = (int) $stockId;

            $stockItem = [
                'stock_id' => $stockId,
                'product_type_id' => '0',
                'material_id' => $amaterial,
                'quantity' => $aquantity,
                'stage_id' => '0',
                'work_logs' => '0',
                'work_wages' => '0',
            ];

            $pid = $this->purchaseItemRepository->store($purchaseItem);
            $sid = $this->stockItemRepository->store($stockItem);
            $this->materialRepository->update($bmaterial, ['cprice' => $price]);

            $mprocess = [
                'purchase_id' => $getId,
                'purchase_item_id' => $pid,
                'stock_item_id' => $sid,
                'before_mid' => $amaterial,
                'before_qty' => $aquantity,
            ];

            $this->mprocessRepository->store($mprocess);
            // Direct Insertion - Used on line #216
            $stock = [
                // 'stock_id' => '0', 'issue_id' => NULL, 'issue_for' => '0', 'stock_no' => 'I24000000', 'order_id' => '0', 'machine_id' => NULL, 'table_name' => 'mprocess', 'employee_id' => '0', 'stock_type' => '2', 'stock_date' => '2024-06-01', 'stock_status' => '5', 'description' => '',
            ];
        }

        return $stockIds;
    }

    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Material::class);

        return $this->deletionCheckResponse($this->purchaseRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Material::class);

        return $this->runDeletion(
            $this->purchaseRepository->deletionImpact($id),
            fn () => $this->purchaseRepository->delete($id),
            route('mprocess')
        );
    }
}
