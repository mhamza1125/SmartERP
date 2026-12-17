<?php

namespace App\Http\Controllers;

use App\Exceptions\StockBatchException;
use App\Models\User;
use App\Http\Requests\MaterialRequest;
use App\Models\Material;
use App\Models\PartyPrice;
use App\Models\Purchase;
use App\Repositories\PartyPriceRepository;
use App\Repositories\HeadRepository;
use App\Repositories\ImageRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\PurchaseItemRepository;
use App\Repositories\StockItemRepository;
use App\Repositories\VendorRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MaterialController extends Controller
{
    protected $materialRepository;

    protected $headRepository;

    protected $vendorRepository;

    protected $imageRepository;

    protected $stockItemRepository;

    public function __construct(
        MaterialRepository $materialRepository,
        HeadRepository $headRepository,
        VendorRepository $vendorRepository,
        ImageRepository $imageRepository,
        StockItemRepository $stockItemRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->materialRepository = $materialRepository;
        $this->headRepository = $headRepository;
        $this->vendorRepository = $vendorRepository;
        $this->imageRepository = $imageRepository;
        $this->stockItemRepository = $stockItemRepository;
    }

    public function index()
    {
        $this->authorize('access', Material::class);
        $material = $this->materialRepository->all();

        return view('material', [
            'material' => $material,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Material::class);
        $material = $this->headRepository->get('10');
        $unit = $this->headRepository->get('4');
        $vendor = $this->vendorRepository->all();
        $refNo = $this->materialRepository->refNo();

        return view('addMaterial', [
            'material' => $material,
            'vendor' => $vendor,
            'refNo' => $refNo,
            'unit' => $unit,
        ]);
    }

    public function store(MaterialRequest $request)
    {
        $this->authorize('create', Material::class);
        $validatedData = $request->validated();
        $getId = \App\Support\DocumentNumbers::saving(function () use ($validatedData) {
            $getId = $this->materialRepository->store($validatedData);
            $this->stockItemRepository->setMaterialOpeningStock($getId, (float) $validatedData['quantity']);

            return $getId;
        });
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'material', 'materials', $getId);
            }
        }

        return redirect()->route('material.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    public function show($id, PurchaseItemRepository $purchaseItemRepository, PartyPriceRepository $partyPriceRepository)
    {
        $this->authorize('show', Material::class);
        $material = $this->materialRepository->get($id);
        $image = $this->imageRepository->image('materials', $id);

        return view('materialInfo', [
            'material' => $material,
            'image' => $image,
            // Same figure as the material print and the /stock/material page
            'currentStock' => $this->stockItemRepository->materialStock((int) $id),
            'priceHistory' => $this->materialRepository->priceHistory($id),
            // Per-vendor prices from the material's purchases (Purchase History report has the same)
            'vendorComparison' => $purchaseItemRepository->vendorComparison($purchaseItemRepository->materialPriceHistory($id)),
            // Vendor prices (buying): purchase module users only
            'vendorPrices' => auth()->user()->can('access', Purchase::class)
                ? $partyPriceRepository->section(PartyPrice::PARTY_VENDOR, 'material', (int) $id)
                : null,
        ]);
    }

    /**
     * Print material information
     */
    public function printMaterial($id)
    {
        $this->authorize('show', Material::class);
        $material = $this->materialRepository->get($id);
        $image = $this->imageRepository->image('materials', $id);

        return view('print.material', [
            'material' => $material,
            'image' => $image,
            // Same figure as the /stock/material page
            'currentStock' => $this->stockItemRepository->materialStock((int) $id),
        ]);
    }

    // public function edit(Material $id){
    public function edit($id)
    {
        $this->authorize('edit', Material::class);
        $id = $this->materialRepository->get($id);
        $material = $this->headRepository->get('10');
        $unit = $this->headRepository->get('4');
        $vendor = $this->vendorRepository->all();

        return view('editMaterial', [
            'material' => $id,
            'materialType' => $material,
            'unit' => $unit,
            'vendor' => $vendor,
        ]);
    }

    public function detail(Request $request)
    {
        $this->authorizeAny([['show', Material::class], ['reports_access', User::class]]);
        // Materail Ledger
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $mid = $request->input('material_id');
        $material = $this->materialRepository->all();
        if (! empty($dfrom) && ! empty($dto)) {
            $materialItem = $this->materialRepository->ledgerFilter($dfrom, $dto, $mid);
        } else {
            $materialItem = $this->materialRepository->ledger();
        }

        return view('materialDetail', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'mid' => $mid,
            'material' => $material,
            'materialItem' => $materialItem,
        ]);
    }

    /**
     * Print material detail report
     */
    public function printMaterialDetail(Request $request)
    {
        $this->authorizeAny([['show', Material::class], ['reports_access', User::class]]);
        // Material Ledger
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $mid = $request->input('material_id');
        $material = $this->materialRepository->all();
        if (! empty($dfrom) && ! empty($dto)) {
            $materialItem = $this->materialRepository->ledgerFilter($dfrom, $dto, $mid);
        } else {
            $materialItem = $this->materialRepository->ledger();
        }

        return view('print.materialDetail', [
            'dto' => $dto,
            'dfrom' => $dfrom,
            'mid' => $mid,
            'material' => $material,
            'materialItem' => $materialItem,
        ]);
    }

    public function update(MaterialRequest $request, $id)
    {
        $this->authorize('edit', Material::class);

        try {
            $getId = DB::transaction(function () use ($request, $id) {
                $getId = $this->materialRepository->updateFromForm($id, $request->input());
                // Opening Stock: lowering it is refused once that stock was used (D3)
                $this->stockItemRepository->setMaterialOpeningStock((int) $id, (float) $request->validated('quantity'));

                return $getId;
            });
        } catch (StockBatchException $e) {
            return redirect()->back()->with(['fails' => $e->getMessage()])->withInput();
        }
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'material', 'materials', $getId);
            }
        }

        return redirect()->route('material.show', $id)->with('success', 'Record Updated Successfully');
    }


    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Material::class);

        return $this->deletionCheckResponse($this->materialRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Material::class);

        return $this->runDeletion(
            $this->materialRepository->deletionImpact($id),
            fn () => $this->materialRepository->delete($id),
            route('material')
        );
    }
}
