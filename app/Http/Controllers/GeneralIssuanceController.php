<?php

namespace App\Http\Controllers;

use App\Exceptions\DocumentLockedException;
use App\Exceptions\StockBatchException;
use App\Http\Requests\GeneralIssuanceRequest;
use App\Http\Requests\GeneralIssuanceReturnRequest;
use App\Models\GeneralIssuance;
use App\Models\Order;
use App\Repositories\EmployeeRepository;
use App\Repositories\GeneralIssuanceRepository;
use App\Repositories\OrderRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\VendorRepository;

/**
 * Production > General Issuance: material issued for any purpose, without a PTC or product, and
 * what comes back. Permissions: General Issuance (GeneralIssuancePolicy, general_issuances_*).
 */
class GeneralIssuanceController extends Controller
{
    public function __construct(protected GeneralIssuanceRepository $repository)
    {
        $this->middleware(['auth', 'all']);
    }

    public function index()
    {
        $this->authorize('access', GeneralIssuance::class);

        return view('generalIssuance', ['issuances' => $this->repository->all()]);
    }

    public function create(EmployeeRepository $employees, VendorRepository $vendors, OrderRepository $orders, StockItemRepository $stock)
    {
        $this->authorize('create', GeneralIssuance::class);

        return view('addGeneralIssuance', $this->formData($employees, $vendors, $orders, $stock) + [
            'issuance' => null,
            'stockNo' => $this->repository->refNo(),
            'lines' => collect(),
        ]);
    }

    public function store(GeneralIssuanceRequest $request)
    {
        $this->authorize('create', GeneralIssuance::class);

        try {
            $id = $this->repository->store($request->validated());
        } catch (StockBatchException $e) {
            return back()->withInput()->with('fails', $e->getMessage());
        }

        return redirect()->route('generalIssuance.show', $id)->with('success', 'General issuance saved');
    }

    public function show($id)
    {
        $this->authorize('show', GeneralIssuance::class);

        return view('generalIssuanceInfo', [
            'issuance' => $this->repository->get($id),
            'lines' => $this->repository->lines($id),
            'returns' => $this->repository->returns($id),
        ]);
    }

    public function edit($id, EmployeeRepository $employees, VendorRepository $vendors, OrderRepository $orders, StockItemRepository $stock)
    {
        $this->authorize('edit', GeneralIssuance::class);
        $issuance = $this->repository->get($id);

        return view('addGeneralIssuance', $this->formData($employees, $vendors, $orders, $stock, (int) $issuance->order_id) + [
            'issuance' => $issuance,
            'stockNo' => $issuance->stock_no,
            'lines' => $this->repository->lines($id),
        ]);
    }

    public function update(GeneralIssuanceRequest $request, $id)
    {
        $this->authorize('edit', GeneralIssuance::class);

        try {
            $this->repository->update($id, $request->validated());
        } catch (StockBatchException|DocumentLockedException $e) {
            return back()->withInput()->with('fails', $e->getMessage());
        }

        return redirect()->route('generalIssuance.show', $id)->with('success', 'General issuance updated');
    }

    public function print($id)
    {
        $this->authorize('show', GeneralIssuance::class);

        return view('print.general-issuance', [
            'issuance' => $this->repository->get($id),
            'lines' => $this->repository->lines($id),
            'returns' => $this->repository->returns($id),
        ]);
    }

    public function deleteCheck($id)
    {
        $this->authorize('delete', GeneralIssuance::class);

        return $this->deletionCheckResponse($this->repository->deletionImpact($id));
    }

    public function destroy($id)
    {
        $this->authorize('delete', GeneralIssuance::class);

        return $this->runDeletion($this->repository->deletionImpact($id), fn () => $this->repository->delete($id), route('generalIssuance'));
    }

    public function createReturn($id)
    {
        $this->authorize('create', GeneralIssuance::class);

        return view('addGeneralIssuanceReturn', [
            'issuance' => $this->repository->get($id),
            'lines' => $this->repository->lines($id),
        ]);
    }

    public function storeReturn(GeneralIssuanceReturnRequest $request, $id)
    {
        $this->authorize('create', GeneralIssuance::class);
        $this->repository->storeReturn($id, $request->validated());

        return redirect()->route('generalIssuance.show', $id)->with('success', 'Returned material saved');
    }

    public function returnDeleteCheck($returnId)
    {
        $this->authorize('delete', GeneralIssuance::class);

        return $this->deletionCheckResponse($this->repository->returnDeletionImpact($returnId));
    }

    public function destroyReturn($returnId)
    {
        $this->authorize('delete', GeneralIssuance::class);
        $issuanceId = $this->repository->getReturn($returnId)->issue_id;

        return $this->runDeletion($this->repository->returnDeletionImpact($returnId), fn () => $this->repository->deleteReturn($returnId), route('generalIssuance.show', $issuanceId));
    }

    private function formData(EmployeeRepository $employees, VendorRepository $vendors, OrderRepository $orders, StockItemRepository $stock, int $keepOrderId = 0): array
    {
        $activeOrders = $orders->active();
        if ($keepOrderId && ! $activeOrders->contains('order_id', $keepOrderId)) {
            $activeOrders->push(Order::find($keepOrderId));
        }

        return [
            'employees' => $employees->allActive(),
            'contractors' => $vendors->worker(),
            'orders' => $activeOrders->filter()->values(),
            'materials' => $stock->stock()->map(fn ($m) => (object) [
                'material_id' => $m->material_id,
                'label' => trim($m->material_no.' - '.$m->name).($m->uname ? ' ('.$m->uname.')' : ''),
                'in_stock' => round($m->total_received + $m->stockIn - $m->stockOut - $m->total_returned, 2),
            ])->sortBy('label')->values(),
        ];
    }
}
