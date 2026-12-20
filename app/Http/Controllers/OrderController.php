<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProformaInvoiceRequest;
use App\Exports\InvoiceSpreadsheet;
use App\Support\InvoiceTotals;
use App\Models\Order;
use Illuminate\Http\Request;
use App\Http\Requests\OrderRequest;
use App\Http\Requests\OrderStatusRequest;
use App\Http\Requests\OrderUpdateRequest;
use App\Exceptions\DocumentLockedException;
use App\Support\DocumentNumbers;
use App\Repositories\BankRepository;
use App\Repositories\HeadRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\OrderItemRepository;
use App\Repositories\PartyPriceRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\PurchaseItemRepository;
use App\Repositories\CompanyRepository;
use App\Repositories\StockBatchRepository;
use App\Repositories\PtcStockRepository;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    protected $headRepository;

    protected $orderRepository;

    protected $bankRepository;

    protected $productRepository;

    protected $customerRepository;

    protected $orderItemRepository;

    protected $stockItemRepository;

    protected $purchaseItemRepository;

    protected $companyRepository;

    protected $stockBatchRepository;

    protected $ptcStockRepository;

    public function __construct(
        HeadRepository $headRepository,
        BankRepository $bankRepository,
        OrderRepository $orderRepository,
        ProductRepository $productRepository,
        CustomerRepository $customerRepository,
        OrderItemRepository $orderItemRepository,
        StockItemRepository $stockItemRepository,
        PurchaseItemRepository $purchaseItemRepository,
        CompanyRepository $companyRepository,
        StockBatchRepository $stockBatchRepository,
        PtcStockRepository $ptcStockRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->headRepository = $headRepository;
        $this->bankRepository = $bankRepository;
        $this->orderRepository = $orderRepository;
        $this->productRepository = $productRepository;
        $this->customerRepository = $customerRepository;
        $this->orderItemRepository = $orderItemRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->purchaseItemRepository = $purchaseItemRepository;
        $this->companyRepository = $companyRepository;
        $this->stockBatchRepository = $stockBatchRepository;
        $this->ptcStockRepository = $ptcStockRepository;
    }

    public function index()
    {
        $this->authorize('access', Order::class);
        $order = $this->orderRepository->all();

        return view('order', [
            'order' => $order,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Order::class);
        $product = $this->productRepository->activeTypes();
        $customer = $this->customerRepository->all();
        $head = $this->headRepository->get('16');

        return view('addOrder', [
            'head' => $head,
            'product' => $product,
            'customer' => $customer,
        ]);
    }

    public function store(OrderRequest $request, PartyPriceRepository $partyPriceRepository)
    {
        $this->authorize('create', Order::class);
        $validatedData = $request->validated();
        if (! $request->has('total')) {
            return redirect()->back()->with(['fails' => 'Fill the form properly'])->withInput();
        }


        $products = $request->input('product_type_id');
        $stages = $request->input('product_stage_id');
        $prices = $request->input('price');
        $quantities = $request->input('quantity');
        // Header and lines are saved together or not at all
        $getId = \App\Support\DocumentNumbers::saving(function () use ($validatedData, $products, $stages, $prices, $quantities) {
            // Job number (and the order number when left empty) taken under a lock in this transaction
            $validatedData['job_no'] = $this->generateJobNumber($validatedData['customer_id']);
            $getId = $this->orderRepository->store($validatedData);
            $this->storeOI($getId, $products, $stages, $prices, $quantities);

            return $getId;
        });
        $this->syncCustomerPrices($partyPriceRepository, $getId);

        return redirect()->route('order.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    private function generateJobNumber($customerId)
    {
        // Get customer number
        $customer = DB::table('customers')->where('customer_id', $customerId)->first();
        if (!$customer) {
            throw new \Exception('Customer not found');
        }

        // {customer_no}/J{YY}-{NNN}: highest of the customer's year (Asia/Karachi) + 1, locked inside a
        // save (never repeats after a delete); a preview outside a transaction (form pre-fill)
        return (new DocumentNumbers())->nextJobNo((string) $customer->customer_no, DB::transactionLevel() === 0);
    }

    public function show($id)
    {
        $this->authorize('show', Order::class);
        $order = $this->orderRepository->get($id);
        $orderItem = $this->orderItemRepository->get($id);
        $banks = $this->bankRepository->self();
        $packingList = $this->getPackingList($id);

        // Get all PTCs (Production Tracking Cards) for this order
        $ptcs = DB::table('stocks')
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->where('stocks.order_id', $id)
            ->where('stocks.is_ptc_master', 1)
            ->select('stocks.*', 'orders.order_status')
            ->orderBy('stocks.stock_no')
            ->get();

        // Get all deliveries linked to this order (single-order and multi-order)
        $relatedDeliveries = DB::table('deliveries')
            ->join('stocks', 'stocks.stock_id', '=', 'deliveries.stock_id')
            ->where('stocks.stock_status', 3)
            ->where(function ($q) use ($id) {
                $q->where('stocks.order_id', $id)
                  ->orWhere('stocks.stock_no', 'LIKE', $id . '|%')
                  ->orWhere('stocks.stock_no', 'LIKE', '%|' . $id . '|%')
                  ->orWhere('stocks.stock_no', 'LIKE', '%|' . $id);
            })
            ->select(
                'deliveries.delivery_id',
                'deliveries.delivery_no',
                'deliveries.delivery_date',
                'deliveries.delivery_status',
                'deliveries.delivery_method'
            )
            ->orderBy('deliveries.delivery_date', 'desc')
            ->get();

        return view('orderInfo', [
            'order' => $order,
            'orderItem' => $orderItem,
            'banks' => $banks,
            'packingList' => $packingList,
            'ptcs' => $ptcs,
            'relatedDeliveries' => $relatedDeliveries,
        ]);
    }

    /**
     * Print order information
     */
    public function printOrder($id)
    {
        $this->authorize('show', Order::class);
        $order = $this->orderRepository->get($id);
        $orderItem = $this->orderItemRepository->get($id);
        $banks = $this->bankRepository->self();
        $packingList = $this->getPackingList($id);

        return view('print.order', [
            'order' => $order,
            'orderItem' => $orderItem,
            'banks' => $banks,
            'packingList' => $packingList,
        ]);
    }

    /**
     * Print production order
     */
    public function printProduction($id)
    {
        $this->authorize('show', Order::class);
        $order = $this->orderRepository->get($id);
        $orderItem = $this->orderItemRepository->get($id);

        // Fetch stock for ALL product types in the order with a single pStock() call.
        $productTypeIds = $orderItem->pluck('product_type_id')->unique()->values()->toArray();
        $stockByProductType = $this->stockItemRepository->pStockForProductTypes($productTypeIds);

        // Resolve the DEFINED final stage for each product type from products.stage_ids.
        // stage_ids is a pipe-separated ordered list of head_ids (e.g. "45|67|89").
        // The last non-zero entry is the final production stage (e.g. Packing).
        // This must come from the workflow definition, NOT from which stages have stock,
        // because a product may have stock only in intermediate stages.
        $finalStageByProductType = DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->whereIn('product_types.product_type_id', $productTypeIds)
            ->select('product_types.product_type_id', 'products.stage_ids')
            ->get()
            ->mapWithKeys(function ($row) {
                $stages = array_values(array_filter(
                    array_map('intval', explode('|', $row->stage_ids ?? '')),
                    fn($s) => $s > 0
                ));
                return [$row->product_type_id => !empty($stages) ? (int) end($stages) : null];
            });

        // Cache per product_type_id so the stage calculation runs at most once per product.
        $productTypeCache = [];

        $stockData = [];
        foreach ($orderItem as $item) {
            $ptid = $item->product_type_id;
            $key  = $ptid . '_' . $item->product_stage_id;

            if (!isset($productTypeCache[$ptid])) {
                // All stages for this product type (same data as /stock Products Stock tab).
                $stages = $stockByProductType->get($ptid, collect());

                // Rejection stage (head_id = 105) is excluded from usable stock,
                // matching the exclusion in stock.blade.php line 114.
                $usableStages = $stages->filter(fn($s) => $s->stage_id != 105);

                // Final stage comes from the product's defined workflow order, not from
                // which stages happen to hold stock today.
                $finalStageId = $finalStageByProductType->get($ptid);

                // Same figures as the /stock page: balances are not clamped, so
                // finished + unfinished always equals the Total Stock shown there.
                $balance = fn ($s) => ($s->stockIn ?? 0) - ($s->stockOut ?? 0);

                // Finished Stock = stock sitting in the final production stage (e.g. Packing).
                $finishedQty = $finalStageId !== null
                    ? $usableStages->where('stage_id', $finalStageId)->sum($balance)
                    : 0;

                // Unfinished Stock = stock in every usable stage that is NOT the final stage.
                $unfinishedQty = $usableStages
                    ->filter(fn ($s) => $s->stage_id != $finalStageId)
                    ->sum($balance);

                $productTypeCache[$ptid] = [
                    'total_stock'      => $usableStages->sum($balance),
                    'finished_stock'   => $finishedQty,
                    'unfinished_stock' => $unfinishedQty,
                ];
            }

            $stockData[$key] = $productTypeCache[$ptid];
        }

        return view('print.order-production', [
            'order'     => $order,
            'orderItem' => $orderItem,
            'stockData' => $stockData,
            // Delivered (less returned) and remaining per line: the Order Status page's own figures
            'progress' => $this->stockItemRepository->orderRemainingItems($id)->keyBy('order_item_id'),
        ]);
    }

    /**
     * Print proforma invoice
     */
    public function printProforma(ProformaInvoiceRequest $request, $id)
    {
        $this->authorize('show', Order::class);

        return view('print.order-proforma', $this->proformaData($id, $request->validated()));
    }

    /**
     * The same proforma invoice as an editable Excel workbook (same options as the print).
     */
    public function exportProforma(ProformaInvoiceRequest $request, $id)
    {
        $this->authorize('show', Order::class);
        $data = $this->proformaData($id, $request->validated());
        $name = 'Proforma_Invoice_'.preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($data['order']['order_no'] ?? $id)).'.xlsx';

        return InvoiceSpreadsheet::download(InvoiceSpreadsheet::proforma($data), $name);
    }

    /**
     * Everything the proforma invoice shows (print and Excel), for one order.
     */
    private function proformaData($id, array $options): array
    {
        $order = $this->orderRepository->get($id);
        abort_if(! $order, 404);
        $orderItem = $this->orderItemRepository->get($id);
        $sellingType = $options['selling_type'] ?? null;

        return [
            'order' => $order,
            'orderItem' => $orderItem,
            // Bank account picked in the proforma modal (optional)
            'bankDetails' => $this->bankRepository->printDetails($options['bank_id'] ?? null),
            'company' => $this->companyRepository->first(),
            'hsCode' => $options['hs_code'] ?? null,
            'sellingType' => $sellingType,
            'uom' => $options['uom'] ?? null,
            'totals' => InvoiceTotals::proforma($orderItem, $sellingType),
        ];
    }

    private function getPackingList($orderId)
    {
        // Get order items with box quantity factors to calculate theoretical packing list
        $orderItems = DB::table('order_items')
            ->join('product_types', 'product_types.product_type_id', '=', 'order_items.product_type_id')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads', 'heads.head_id', '=', 'product_types.size_id')
            ->join('heads as shead', 'shead.head_id', '=', 'order_items.product_stage_id')
            ->join('product_materials', function($join) {
                $join->on('product_materials.product_type_id', '=', 'order_items.product_type_id')
                     ->whereIn('product_materials.material_id', function($query) {
                         // Get packing box material IDs (material_type_id = 61)
                         $query->select('material_id')
                               ->from('materials')
                               ->where('material_type_id', 61);
                     });
            })
            ->where('order_items.order_id', $orderId)
            ->select(
                'products.name as product_name',
                'products.article_no',
                'heads.name as size_name',
                'shead.name as stage_name',
                'order_items.quantity as order_quantity',
                'product_materials.quantity as bqty'
            )
            ->get();

        // Calculate both product quantities and box quantities
        $packingData = [];
        $totalQuantity = 0;
        $totalBoxes = 0;

        foreach ($orderItems as $item) {
            $productKey = $item->article_no . ' - ' . $item->product_name . ' (Size: ' . $item->size_name . ', Stage: ' . $item->stage_name . ')';

            $boxQuantity = $item->order_quantity * $item->bqty;
            // Use ceil to get whole boxes needed (round up for partial boxes)
            $boxQuantity = ceil($boxQuantity);

            if (!isset($packingData[$productKey])) {
                $packingData[$productKey] = [
                    'quantity' => 0,
                    'boxes' => 0
                ];
            }

            $packingData[$productKey]['quantity'] += $item->order_quantity;
            $packingData[$productKey]['boxes'] += $boxQuantity;
            $totalQuantity += $item->order_quantity;
            $totalBoxes += $boxQuantity;
        }

        return [
            'items' => $packingData,
            'totalQuantity' => $totalQuantity,
            'totalBoxes' => $totalBoxes
        ];
    }

    public function estimate($id)
    {
        $this->authorize('show', Order::class);
        $order = $this->orderRepository->get($id);
        $stock = $this->stockItemRepository->stock();
        $freeStock = $this->stockItemRepository->freeStock();
        $estimate = $this->orderItemRepository->estimate($id);
        $estimateComponentProducts = $this->orderItemRepository->estimateComponentProducts($id);
        $stockArray = $stock->keyBy('material_id')->toArray();

        // Get product stock for component products (keyed by product_type_id)
        $productStock = $this->stockItemRepository->pStock();
        $productStockArray = $productStock->keyBy('product_type_id')->toArray();

        $purchase = $this->purchaseItemRepository->estimate($id);
        $purchaseArray = $purchase->keyBy('material_id')->toArray();

        // Combine materials and component products
        $allEstimates = $estimate->concat($estimateComponentProducts);

        return view('orderEstimate', [
            'order' => $order,
            'stock' => $stockArray,
            'productStock' => $productStockArray,
            'estimate' => $allEstimates,
            'purchase' => $purchaseArray,
        ]);
    }

    public function status($id)
    {
        $this->authorize('show', Order::class);
        $order = $this->orderRepository->get($id);
        $stock = $this->stockItemRepository->orderStatus($id);
        // Remaining per line, plus what is reserved for the order, in production and still to make
        $remainingItems = $this->stockBatchRepository->orderProgress(
            $id,
            $this->stockItemRepository->orderRemainingItems($id),
            $this->ptcStockRepository->orderWorkInProgress($id)
        );

        return view('orderStatus', [
            'order' => $order,
            'stock' => $stock,
            'remainingItems' => $remainingItems,
        ]);
    }

    public function edit(Order $id)
    {
        $this->authorize('edit', Order::class);

        // Prevent editing Dispatched (3), Delivered (4), or Cancelled (5) orders
        if (! Order::isEditableStatus($id->order_status)) {
            return redirect()->route('order.show', $id->order_id)
                ->with('fails', 'Cannot edit orders with status: Dispatched, Delivered, or Cancelled');
        }

        $head = $this->headRepository->get('16');
        $customer = $this->customerRepository->all();
        $product = $this->productRepository->activeTypes();
        $orderItem = $this->orderItemRepository->get($id->order_id);

        return view('editOrder', [
            'order' => $id,
            'head' => $head,
            'customer' => $customer,
            'product' => $product,
            'orderItem' => $orderItem,
        ]);
    }

    public function update(OrderUpdateRequest $request, $id, PartyPriceRepository $partyPriceRepository)
    {
        $this->authorize('edit', Order::class);

        // Get current order to check if customer changed
        $currentOrder = Order::findOrFail($id);

        // Prevent updating Dispatched (3), Delivered (4), or Cancelled (5) orders
        if (! Order::isEditableStatus($currentOrder->order_status)) {
            return redirect()->route('order.show', $id)
                ->with('fails', 'Cannot update orders with status: Dispatched, Delivered, or Cancelled');
        }

        // Explicit field list: status, numbers, creator and totals are never taken from the form
        $validated = $request->validated();
        $requestData = $request->safe()->only(OrderUpdateRequest::HEADER_FIELDS);


        $lines = array_intersect_key($validated, array_flip(['product_type_id', 'product_stage_id', 'quantity', 'price']));
        $before = $partyPriceRepository->snapshot('order', (int) $id);
        try {
            DB::transaction(function () use ($id, $requestData, $lines) {
                // Order row locked; delivered lines keep price, customer and the delivered quantity (D4)
                $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->orderRepository->assertDeliveredLinesKept($order, (int) $requestData['customer_id'], $lines);
                // Customer changed: a new job number of the new customer (taken under a lock)
                if ((int) $order->customer_id !== (int) $requestData['customer_id']) {
                    $requestData['job_no'] = $this->generateJobNumber($requestData['customer_id']);
                }
                $this->orderRepository->update($id, $requestData);
                $this->orderItemRepository->update($id, $lines);
            });
        } catch (DocumentLockedException $e) {
            return redirect()->back()->with('fails', $e->getMessage())->withInput();
        }
        $this->syncCustomerPrices($partyPriceRepository, (int) $id, $before);

        return redirect()->route('order.show', $id)->with('success', 'Record Updated Successfully');
    }

    public function generateJobNumberAjax(Request $request)
    {
        $this->authorizeAny([['create', Order::class], ['edit', Order::class]]);
        try {
            $customerId = $request->input('customer_id');
            $jobNumber = $this->generateJobNumber($customerId);

            return response()->json(['job_no' => $jobNumber]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function updateStatus(OrderStatusRequest $request, $id)
    {
        $this->authorize('edit', Order::class);
        $currentOrder = $this->orderRepository->get($id);
        if (! $currentOrder) {
            return redirect()->route('order')->with('fails', 'Order not found');
        }

        $status = (int) $request->validated()['order_status'];
        $label = Order::STATUS_LABELS[$status];
        if ((int) $currentOrder->order_status === $status) {
            return redirect()->route('order')->with('success', "Order {$currentOrder->job_no} is already {$label}");
        }

        try {
            DB::transaction(function () use ($id, $status) {
                // Allowed transitions only (D5); re-open is admin only
                $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->orderRepository->assertStatusChange($order, $status, auth()->user());
                $this->orderRepository->update($id, ['order_status' => $status]);
            });
        } catch (DocumentLockedException $e) {
            return redirect()->route('order')->with('fails', $e->getMessage());
        } catch (\Exception $e) {
            \Log::error('Order status update failed: '.$e->getMessage(), ['order_id' => $id]);

            return redirect()->route('order')->with('fails', 'Could not update the order status. Please try again.');
        }

        // Dispatched / Delivered / Cancelled orders are locked for editing
        $message = "Order {$currentOrder->job_no} status changed to {$label}";
        $message .= Order::isEditableStatus($status) ? '' : ' (order editing is now locked)';

        return redirect()->route('order')->with('success', $message);
    }


    /**
     * The customer's price of each product follows the order (see PartyPriceRepository). A failure
     * here must not undo the saved order, so it is only logged.
     */
    private function syncCustomerPrices(PartyPriceRepository $partyPriceRepository, int $orderId, ?array $before = null): void
    {
        try {
            $partyPriceRepository->syncOrder($orderId, $before);
        } catch (\Exception $e) {
            \Log::error('Customer price update failed: '.$e->getMessage(), ['order_id' => $orderId]);
        }
    }

    private function storeOI($getId, $products, $stages, $prices, $quantities)
    {
        foreach ($prices as $key => $price) {
            $product = $products[$key] ?? null;
            $stage = $stages[$key] ?? null;
            $quantity = $quantities[$key] ?? null;
            $total = round((float) $price * (float) $quantity, 2);
            $orderItem = [
                'order_id' => $getId,
                'product_type_id' => $product,
                'product_stage_id' => $stage,
                'price' => $price,
                'quantity' => $quantity,
                'total' => $total,
            ];
            $this->orderItemRepository->store($orderItem);
        }
    }

    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Order::class);

        return $this->deletionCheckResponse($this->orderRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Order::class);

        return $this->runDeletion(
            $this->orderRepository->deletionImpact($id),
            fn () => $this->orderRepository->delete($id),
            route('order')
        );
    }
}
