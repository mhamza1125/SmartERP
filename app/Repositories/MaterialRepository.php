<?php

namespace App\Repositories;

use App\Support\DeletionImpact;
use App\Repositories\Concerns\ChecksReferences;
use App\Repositories\ImageRepository;
use App\Models\Material;
use App\Models\MaterialPriceLog;
use Illuminate\Support\Facades\DB;

class MaterialRepository implements GlobalInterface
{
    use ChecksReferences;

    public function all()
    {
        return Material::join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->select('materials.*', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->orderBy('materials.created_at', 'desc')
            ->get();
    }

    public function machine()
    {
        // Machine Material
        return Material::join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->select('materials.*', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->where('materials.material_type_id', '=', '101')
            ->orderBy('materials.created_at', 'desc')
            ->get();
    }

    public function get($id)
    {
        return Material::where('materials.material_id', $id)
            ->join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->leftJoin('stock_items', function ($join) {
                $join->on('stock_items.material_id', '=', 'materials.material_id')
                    ->where('stock_items.stock_id', '=', '1');
            })
            ->select('materials.*', 'stock_items.quantity', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->first();

        // Without Opening Stock
        return Material::where('materials.material_id', $id)
            ->join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->select('materials.*', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->first();
    }

    public function refNo()
    {
        // M{NNNN} (materials): highest + 1; locked inside a save, a preview otherwise
        return (new \App\Support\DocumentNumbers())->nextMaterialNo(\Illuminate\Support\Facades\DB::transactionLevel() === 0);
    }

    public function getMaterial($id)
    {
        // Vendor Selling  & Product Raw Materials
        $materialIds = explode('|', $id);

        return Material::whereIn('materials.material_id', $materialIds)
            ->join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->select('materials.*', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->get();
    }

    public function getBox()
    {
        // Product Boxes
        return Material::where('mthead.head_id', '61')
            ->join('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->join('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->join('vendors', 'vendors.vendor_id', '=', 'materials.vendor_id')
            ->select('materials.*', 'mthead.name as mtname', 'uhead.name as uname', 'vendors.fname', 'vendor_no')
            ->orderBy('materials.created_at', 'desc')
            ->get();
    }

    public function ledger()
    {
        // Material Ledger
        $stockIn = DB::table('purchase_items')
            ->join('materials', 'materials.material_id', '=', 'purchase_items.material_id')
            ->join('receive_materials', 'receive_materials.purchase_item_id', '=', 'purchase_items.purchase_item_id')
            // ->leftJoin('return_materials', 'return_materials.receive_material_id', '=', 'receive_materials.receive_material_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'receive_materials.created_at as timestamp', 'materials.name')
            ->selectRaw('SUM(receive_materials.quantity) as total_received')
            // ->selectRaw('SUM(return_materials.quantity) as total_returned')
            // ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id', 'return_materials.receive_material_id')
            ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id')
            ->get();

        $stockReturn = DB::table('purchase_items')
            ->join('materials', 'materials.material_id', '=', 'purchase_items.material_id')
            ->join('receive_materials', 'receive_materials.purchase_item_id', '=', 'purchase_items.purchase_item_id')
            ->join('return_materials', 'return_materials.receive_material_id', '=', 'receive_materials.receive_material_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->where('return_materials.quantity', '!=', '0')
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'receive_materials.created_at as timestamp', 'materials.name')
            // ->selectRaw('SUM(receive_materials.quantity) as total_received')
            ->selectRaw('SUM(return_materials.quantity) as total_returned')
            ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id', 'return_materials.receive_material_id')
            ->get();

        $stockOut = DB::table('stock_items')
            ->join('materials', 'materials.material_id', 'stock_items.material_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->leftJoin('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'stock_items.created_at as timestamp', 'materials.name')
            ->get();

        $return = $stockIn->concat($stockOut)->concat($stockReturn);
        $sorted = $return->sortBy('timestamp');

        return $sorted;
    }

    public function ledgerFilter($dfrom, $dto, $mid)
    {
        // Material Ledger
        $stockIn = DB::table('purchase_items')
            ->join('materials', 'materials.material_id', '=', 'purchase_items.material_id')
            ->join('purchases', 'purchases.purchase_id', '=', 'purchase_items.purchase_id')
            ->join('receive_materials', 'receive_materials.purchase_item_id', '=', 'purchase_items.purchase_item_id')
            // ->leftJoin('return_materials', 'return_materials.receive_material_id', '=', 'receive_materials.receive_material_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->whereBetween('purchases.purchase_date', [$dfrom, $dto])
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'receive_materials.created_at as timestamp', 'materials.name')
            ->selectRaw('SUM(receive_materials.quantity) as total_received')
            // ->selectRaw('SUM(return_materials.quantity) as total_returned')
            // ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id', 'return_materials.receive_material_id')
            ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id');
        // ->get();

        $stockReturn = DB::table('purchase_items')
            ->join('materials', 'materials.material_id', '=', 'purchase_items.material_id')
            ->join('receive_materials', 'receive_materials.purchase_item_id', '=', 'purchase_items.purchase_item_id')
            ->join('return_materials', 'return_materials.receive_material_id', '=', 'receive_materials.receive_material_id')
            ->join('returns', 'returns.return_id', '=', 'return_materials.return_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->whereBetween('returns.return_date', [$dfrom, $dto])
            ->where('return_materials.quantity', '!=', '0')
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'receive_materials.created_at as timestamp', 'materials.name')
            // ->selectRaw('SUM(receive_materials.quantity) as total_received')
            ->selectRaw('SUM(return_materials.quantity) as total_returned')
            ->groupBy('purchase_items.purchase_item_id', 'receive_materials.purchase_item_id', 'return_materials.receive_material_id');
        // ->get();

        $stockOut = DB::table('stock_items')
            ->join('materials', 'materials.material_id', 'stock_items.material_id')
            ->leftJoin('heads as mthead', 'mthead.head_id', '=', 'materials.material_type_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->leftJoin('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->whereBetween('stocks.stock_date', [$dfrom, $dto])
            ->select('*', 'mthead.name as mtname', 'uhead.name as uname',
                'stock_items.created_at as timestamp', 'materials.name');
        // ->get();

        if ($mid > 0) {
            $stockIn->where('materials.material_id', $mid);
            $stockOut->where('materials.material_id', $mid);
            $stockReturn->where('materials.material_id', $mid);
        }

        $stockInResults = $stockIn->get();
        $stockOutResults = $stockOut->get();
        $returnResults = $stockReturn->get();

        $return = $stockInResults->merge($stockOutResults)->merge($returnResults);
        $sorted = $return->sortBy('timestamp');

        return $sorted;
    }

    public function store(array $data)
    {
        // The material forms no longer take a price (2026-11-22): prices are set per vendor
        // (Vendor Prices). cprice = last purchase price, 0 until the first purchase.
        // The material number is assigned here (under a lock), never taken from the form.
        return \App\Support\DocumentNumbers::saving(function () use ($data) {
            $data['material_no'] = (new \App\Support\DocumentNumbers())->nextMaterialNo();
            $data['cprice'] = $data['cprice'] ?? 0;
            $data['created_by'] = auth()->id();
            $store = Material::create($data);
            if ((float) $store->cprice > 0) {
                $this->logPrice($store->material_id, $store->cprice, $store->vendor_id, MaterialPriceLog::SOURCE_OPENING);
            }

            return $store->material_id;
        });
    }

    /**
     * Edit Material form: saves the material. The form has no price field any more, so the
     * price (last purchase price, set by purchases / processing) is left as it is; older
     * price edits stay in material_price_logs.
     */
    public function updateFromForm($id, array $data)
    {
        unset($data['cprice']);
        $material = Material::findOrFail($id);
        $material->update($data);

        return $material->material_id;
    }

    /**
     * Full price timeline of a material, newest first: opening price and Edit Material
     * changes (material_price_logs) merged with purchase / processing lines.
     * Each row has: date, source (opening|edit|purchase|process), price, vendor_no, fname,
     * and for purchase rows purchase_id, purchase_no, job_no, quantity, total.
     */
    public function priceHistory($id)
    {
        $logs = MaterialPriceLog::where('material_price_logs.material_id', $id)
            ->leftJoin('vendors', 'vendors.vendor_id', '=', 'material_price_logs.vendor_id')
            ->select('material_price_logs.*', 'vendors.vendor_no', 'vendors.fname')
            ->get()
            ->map(fn ($row) => (object) [
                'date' => $row->created_at,
                'stamp' => (string) $row->created_at,
                'source' => $row->source,
                'price' => $row->price,
                'vendor_no' => $row->vendor_no,
                'fname' => $row->fname,
                'purchase_id' => null,
                'purchase_no' => null,
                'job_no' => null,
                'quantity' => null,
                'total' => null,
            ]);

        $purchases = app(PurchaseItemRepository::class)->materialPriceHistory($id)
            ->map(fn ($row) => (object) [
                'date' => $row->purchase_date,
                'stamp' => (string) $row->created_at,
                'source' => $row->is_process ? 'process' : 'purchase',
                'price' => $row->price,
                'vendor_no' => $row->vendor_no,
                'fname' => $row->fname,
                'purchase_id' => $row->purchase_id,
                'purchase_no' => $row->purchase_no,
                'job_no' => $row->job_no,
                'quantity' => $row->quantity,
                'total' => $row->total,
            ]);

        // Newest first: by document date, then by when the row was saved
        return $logs->concat($purchases)
            ->sortByDesc(fn ($row) => \Carbon\Carbon::parse($row->date)->format('Y-m-d').' '.$row->stamp)
            ->values();
    }

    public function logPrice($materialId, $price, $vendorId, string $source)
    {
        MaterialPriceLog::create([
            'material_id' => $materialId,
            'vendor_id' => $vendorId,
            'price' => $price ?? 0,
            'source' => $source,
            'created_by' => auth()->id(),
        ]);
    }

    public function update($id, array $data)
    {
        $update = Material::findOrFail($id);
        $update->update($data);

        return $update->material_id;
    }

    /**
     * A material can be deleted only while no purchase, stock movement, product BOM, vendor or
     * material processing uses it. Its opening stock line (if any) and images go with it.
     */
    public function deletionImpact($id): DeletionImpact
    {
        $material = Material::findOrFail($id);
        $impact = DeletionImpact::for('Material '.$material->material_no.' ('.$material->name.')');
        $movements = fn ($q) => $q->where('stock_id', '!=', 1);

        $impact->blockIf($this->refCount('purchase_items', 'material_id', $id), 'purchase line', null, DB::table('purchase_items')->join('purchases', 'purchases.purchase_id', '=', 'purchase_items.purchase_id')->where('purchase_items.material_id', $id)->limit(6)->pluck('purchases.purchase_no'));
        $impact->blockIf($this->refCount('stock_items', 'material_id', $id, $movements), 'stock movement (issuance / receiving / PTC)', 'stock movements (issuances / receivings / PTCs)');
        $impact->blockIf($this->refCount('product_materials', 'material_id', $id), 'product bill of materials line', 'product bill of materials lines');
        $impact->blockIf($this->refCount('products', 'material_id', $id), 'product', null, $this->refExamples('products', 'material_id', $id, 'article_no'));
        $impact->blockIf($this->refCount('vendors', 'material_id', $id), 'vendor', null, $this->refExamples('vendors', 'material_id', $id, 'name'));
        $impact->blockIf($this->refCount('igroup_items', 'material_id', $id), 'issuance group line');
        $impact->blockIf($this->refCount('mprocess', 'before_mid', $id), 'material processing record');

        $impact->cascadeIf($this->refCount('stock_items', 'material_id', $id, fn ($q) => $q->where('stock_id', 1)), 'opening stock line');
        $impact->cascadeIf(app(ImageRepository::class)->countFor('materials', $id), 'image');
        $impact->cascadeIf(app(PartyPriceRepository::class)->countFor(['material', $id]), 'vendor price');

        return $impact;
    }

    public function delete($id)
    {
        DB::table('stock_items')->where('stock_id', 1)->where('material_id', $id)->delete();
        MaterialPriceLog::where('material_id', $id)->delete();
        app(PartyPriceRepository::class)->deleteFor(['material', $id]);
        app(ImageRepository::class)->deleteFor('materials', $id);

        return Material::findOrFail($id)->delete();
    }
}
