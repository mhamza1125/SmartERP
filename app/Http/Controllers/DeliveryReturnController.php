<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Http\Requests\DeliveryReturnRequest;
use App\Repositories\DeliveryRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\StockRepository;
use App\Repositories\DeliveryReturnRepository;
use App\Repositories\DeliveryReturnItemRepository;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DeliveryReturnController extends Controller
{
    protected $deliveryRepository;
    protected $stockItemRepository;
    protected $stockRepository;
    protected $deliveryReturnRepository;
    protected $deliveryReturnItemRepository;

    public function __construct(
        DeliveryRepository $deliveryRepository,
        StockItemRepository $stockItemRepository,
        StockRepository $stockRepository,
        DeliveryReturnRepository $deliveryReturnRepository,
        DeliveryReturnItemRepository $deliveryReturnItemRepository
    ) {
        $this->middleware(['auth', 'all']);
        $this->deliveryRepository = $deliveryRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->stockRepository = $stockRepository;
        $this->deliveryReturnRepository = $deliveryReturnRepository;
        $this->deliveryReturnItemRepository = $deliveryReturnItemRepository;
    }

    public function index()
    {
        $this->authorize('access', Delivery::class);
        $returns = $this->deliveryReturnRepository->all();

        return view('deliveryReturn', [
            'returns' => $returns,
        ]);
    }

    public function create($deliveryId)
    {
        $this->authorize('create', Delivery::class);
        // Get delivery information
        $delivery = $this->deliveryRepository->get($deliveryId);
        
        if (!$delivery) {
            return redirect()->back()->with(['fails' => 'Delivery not found']);
        }

        // Get delivered items for this delivery
        $deliveredItems = $this->stockItemRepository->delivery($deliveryId);
        
        // Get already returned items for this delivery
        $returnedItems = $this->deliveryReturnItemRepository->getByDelivery($deliveryId);
        
        // Calculate remaining returnable quantities
        $returnableItems = $deliveredItems->map(function ($item) use ($returnedItems) {
            $returnedItem = $returnedItems->firstWhere('stock_item_id', $item->stock_item_id);
            $returnedQty = $returnedItem ? $returnedItem->quantity : 0;
            $item->returned_qty = $returnedQty;
            $item->returnable_qty = $item->quantity - $returnedQty;
            return $item;
        })->filter(function ($item) {
            return $item->returnable_qty > 0;
        });

        // Detect if this is a multi-order delivery and get related orders
        $isMultiOrder = $this->isMultiOrderDelivery($delivery);
        $relatedOrders = [];
        if ($isMultiOrder) {
            $relatedOrders = $this->getRelatedOrdersForDelivery($delivery);
        }

        // Generate return number
        $returnNo = $this->generateReturnNo($deliveryId);

        return view('addDeliveryReturn', [
            'delivery' => $delivery,
            'returnableItems' => $returnableItems,
            'returnNo' => $returnNo,
            'isMultiOrder' => $isMultiOrder,
            'relatedOrders' => $relatedOrders,
        ]);
    }

    public function store(DeliveryReturnRequest $request)
    {
        $this->authorize('create', Delivery::class);
        $validatedData = $request->validated();
        
        if (array_sum($request->input('return_quantity', [])) == 0) {
            return redirect()->back()->with(['fails' => 'Please specify quantities to return'])->withInput();
        }

        try {
            // One transaction; the return number is assigned here (highest + 1 under a lock), not
            // taken from the form, and the save is retried with a fresh number on a clash
            $returnId = \App\Support\DocumentNumbers::saving(function () use ($request, $validatedData) {
                $validatedData['return_no'] = $this->generateReturnNo($validatedData['delivery_id']);
                $returnId = $this->deliveryReturnRepository->store($validatedData);

                // Store return items and adjust stock
                $stockItemIds = $request->input('stock_item_id');
                $returnQuantities = $request->input('return_quantity');
                $reasons = $request->input('reason');

                $this->storeReturnItems($returnId, $stockItemIds, $returnQuantities, $reasons);

                // Create stock adjustment entries (pass returnId so the stock can be reversed on update)
                $this->adjustStock($validatedData['delivery_id'], $stockItemIds, $returnQuantities, $returnId);

                return $returnId;
            });

            return redirect()->route('delivery-return.show', $returnId)->with('success', 'Return processed successfully');
        } catch (\Exception $e) {
            return redirect()->back()->with(['fails' => 'Error processing return: ' . $e->getMessage()])->withInput();
        }
    }

    public function show($id)
    {
        $this->authorize('show', Delivery::class);
        $return = $this->deliveryReturnRepository->get($id);
        $returnItems = $this->deliveryReturnItemRepository->get($id);
        $deliveryInfo = $this->deliveryRepository->get($return->delivery_id);

        $isMultiOrder = $this->isMultiOrderDelivery($deliveryInfo);
        $relatedOrders = [];
        if ($isMultiOrder) {
            $relatedOrders = $this->getRelatedOrdersForDelivery($deliveryInfo);
        }

        return view('deliveryReturnInfo', [
            'return' => $return,
            'returnItems' => $returnItems,
            'deliveryInfo' => $deliveryInfo,
            'isMultiOrder' => $isMultiOrder,
            'relatedOrders' => $relatedOrders,
        ]);
    }

    /**
     * Print delivery return information
     */
    public function printDeliveryReturn($id)
    {
        $this->authorize('show', Delivery::class);
        $return = $this->deliveryReturnRepository->get($id);
        $returnItems = $this->deliveryReturnItemRepository->get($id);
        $deliveryInfo = $this->deliveryRepository->get($return->delivery_id);

        $isMultiOrder = $this->isMultiOrderDelivery($deliveryInfo);
        $relatedOrders = [];
        if ($isMultiOrder) {
            $relatedOrders = $this->getRelatedOrdersForDelivery($deliveryInfo);
        }

        return view('print.delivery-return', [
            'return' => $return,
            'returnItems' => $returnItems,
            'deliveryInfo' => $deliveryInfo,
            'isMultiOrder' => $isMultiOrder,
            'relatedOrders' => $relatedOrders,
        ]);
    }

    public function edit($id)
    {
        $this->authorize('edit', Delivery::class);
        $return = $this->deliveryReturnRepository->get($id);
        $returnItems = $this->deliveryReturnItemRepository->get($id);
        $delivery = $this->deliveryRepository->get($return->delivery_id);
        $deliveredItems = $this->stockItemRepository->delivery($return->delivery_id);

        return view('editDeliveryReturn', [
            'return' => $return,
            'returnItems' => $returnItems,
            'delivery' => $delivery,
            'deliveredItems' => $deliveredItems,
        ]);
    }

    public function update(DeliveryReturnRequest $request, $id)
    {
        $this->authorize('edit', Delivery::class);
        if (array_sum($request->input('return_quantity', [])) == 0) {
            return redirect()->back()->with(['fails' => 'Please specify quantities to return'])->withInput();
        }

        DB::beginTransaction();

        try {
            // The return stays with its own delivery and keeps its number, whatever the form posts
            $deliveryId = \App\Models\DeliveryReturn::findOrFail($id)->delivery_id;

            // Reverse existing stock adjustment created when this return was originally stored
            $existingReturnStock = DB::table('stocks')
                ->where('table_name', 'delivery_returns')
                ->where('source_id', $id)
                ->first();

            if ($existingReturnStock) {
                DB::table('stock_items')->where('stock_id', $existingReturnStock->stock_id)->delete();
                DB::table('stocks')->where('stock_id', $existingReturnStock->stock_id)->delete();
            }

            // Update delivery return header
            $this->deliveryReturnRepository->update($id, $request->safe()->only(['return_date', 'return_reason', 'description']));

            // Update return items
            $this->deliveryReturnItemRepository->update($id, $request->input());

            // Re-create stock adjustment with updated quantities
            $stockItemIds = $request->input('stock_item_id');
            $returnQuantities = $request->input('return_quantity');
            $this->adjustStock($deliveryId, $stockItemIds, $returnQuantities, $id);

            DB::commit();

            return redirect()->route('delivery-return.show', $id)->with('success', 'Return updated successfully');

        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->back()->with(['fails' => 'Error updating return: ' . $e->getMessage()])->withInput();
        }
    }

    private function storeReturnItems($returnId, $stockItemIds, $returnQuantities, $reasons)
    {
        foreach ($returnQuantities as $key => $quantity) {
            if ($quantity > 0) {
                $stockItemId = $stockItemIds[$key] ?? null;
                $reason = $reasons[$key] ?? null;
                
                $returnItemData = [
                    'delivery_return_id' => $returnId,
                    'stock_item_id' => $stockItemId,
                    'quantity' => $quantity,
                    'reason' => $reason,
                ];
                
                $this->deliveryReturnItemRepository->store($returnItemData);
            }
        }
    }

    private function adjustStock($deliveryId, $stockItemIds, $returnQuantities, $deliveryReturnId = null)
    {
        // Get the original delivery stock record
        $deliveryStock = DB::table('stocks')
            ->join('deliveries', 'deliveries.stock_id', '=', 'stocks.stock_id')
            ->where('deliveries.delivery_id', $deliveryId)
            ->select('stocks.*')
            ->first();

        if (!$deliveryStock) {
            throw new \Exception('Original delivery stock record not found');
        }

        // Create a new stock entry for the return (stock in)
        $returnStockData = [
            'stock_no' => 'RET-' . $deliveryStock->stock_no,
            'order_id' => $deliveryStock->order_id,
            'source_id' => $deliveryReturnId,
            'table_name' => 'delivery_returns',
            'employee_id' => $deliveryStock->employee_id,
            'stock_type' => 1, // Stock In
            'stock_date' => Carbon::now()->format('Y-m-d'),
            'stock_status' => 1, // Completely Received
            'description' => 'Return from delivery: ' . $deliveryStock->stock_no,
        ];

        $returnStockId = $this->stockRepository->store($returnStockData);

        // Create stock items for returned quantities
        foreach ($returnQuantities as $key => $quantity) {
            if ($quantity > 0) {
                $stockItemId = $stockItemIds[$key] ?? null;
                
                // Get original stock item details
                $originalStockItem = DB::table('stock_items')->where('stock_item_id', $stockItemId)->first();
                
                if ($originalStockItem) {
                    $returnStockItemData = [
                        'stock_id' => $returnStockId,
                        'product_type_id' => $originalStockItem->product_type_id,
                        'material_id' => $originalStockItem->material_id,
                        'quantity' => $quantity,
                        'stage_id' => $originalStockItem->stage_id,
                        'component_product_type_id' => $originalStockItem->component_product_type_id,
                        'work_logs' => '0',
                        'work_wages' => '0',
                    ];
                    
                    $this->stockItemRepository->store($returnStockItemData);
                }
            }
        }
    }

    /**
     * DR-{YYMM}-{NNN}: highest delivery return number of the month (Asia/Karachi) + 1 across all
     * deliveries (it was a count per delivery, so two deliveries got the same number and a deletion
     * repeated one). Locked inside a save, a preview otherwise.
     */
    private function generateReturnNo($deliveryId)
    {
        return (new \App\Support\DocumentNumbers())->nextDeliveryReturnNo(DB::transactionLevel() === 0);
    }

    private function isMultiOrderDelivery($delivery)
    {
        if (!$delivery) return false;

        // Handle both array and object access
        $stockNo = is_array($delivery) ? ($delivery['stock_no'] ?? '') : ($delivery->stock_no ?? '');
        $stockId = is_array($delivery) ? ($delivery['stock_id'] ?? null) : ($delivery->stock_id ?? null);

        if (!$stockId) return false;

        // Check if stock_no contains pipe-separated order IDs (new format: order_id1|order_id2|order_id3)
        if (strpos($stockNo, '|') !== false) {
            $orderIds = explode('|', $stockNo);
            return count($orderIds) > 1;
        }

        // Fallback: Check for old patterns (for backward compatibility)
        $hasMultiOrderPattern = strpos($stockNo, ',') !== false ||
            strpos($stockNo, 'Multi') !== false ||
            stripos($stockNo, 'combined') !== false;

        if ($hasMultiOrderPattern) return true;

        // Check if there are many distinct item types (suggesting multiple orders)
        $distinctItemTypes = DB::table('stock_items')
            ->where('stock_id', $stockId)
            ->distinct()
            ->count(DB::raw('CONCAT(product_type_id, "_", stage_id)'));

        // If there are many distinct item types, likely multi-order
        if ($distinctItemTypes > 3) return true;

        return false;
    }

    /**
     * Get related orders for a multi-order delivery by parsing pipe-separated order IDs from stock_no
     * Format: order_id1|order_id2|order_id3
     */
    private function getRelatedOrdersForDelivery($delivery)
    {
        if (!$delivery) return [];

        $stockNo = is_array($delivery) ? ($delivery['stock_no'] ?? '') : ($delivery->stock_no ?? '');

        if (empty($stockNo)) return [];

        try {
            // Check if stock_no contains pipe-separated order IDs (new format)
            if (strpos($stockNo, '|') !== false) {
                $orderIds = explode('|', $stockNo);
                $orderIds = array_map('trim', $orderIds);
                $orderIds = array_filter($orderIds); // Remove empty values

                if (!empty($orderIds)) {
                    $relatedOrders = DB::table('orders')
                        ->whereIn('order_id', $orderIds)
                        ->get();

                    return $relatedOrders->toArray();
                }
            }

            return [];

        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Delivery::class);

        return $this->deletionCheckResponse($this->deliveryReturnRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Delivery::class);

        return $this->runDeletion(
            $this->deliveryReturnRepository->deletionImpact($id),
            fn () => $this->deliveryReturnRepository->delete($id),
            route('delivery-return')
        );
    }
}
