<?php

namespace App\Repositories;

use App\Support\DeletionImpact;
use App\Repositories\Concerns\ChecksReferences;
use App\Repositories\ImageRepository;
use App\Models\StockItem;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;

class VendorRepository implements GlobalInterface
{
    use ChecksReferences;

    public function all()
    {
        $vendors = Vendor::select('vendors.*')
            ->orderBy('vendors.created_at', 'desc')->get();

        // Add vendor type names for each vendor
        foreach ($vendors as $vendor) {
            if ($vendor->vendor_type_id) {
                $vendor->vtname = $this->getVendorTypeNames($vendor->vendor_type_id);
            } else {
                $vendor->vtname = '';
            }
        }

        return $vendors;
    }

    public function worker() // Contractors
    {
        $vendors = Vendor::select('vendors.*')
            ->orderBy('vendors.created_at', 'desc')
            ->where('vendor_type', '1')->get();

        // Add vendor type names for each vendor
        foreach ($vendors as $vendor) {
            if ($vendor->vendor_type_id) {
                $vendor->vtname = $this->getVendorTypeNames($vendor->vendor_type_id);
            } else {
                $vendor->vtname = '';
            }
        }

        return $vendors;
    }

    public function vendor() // Without Balance
    {
        $vendors = Vendor::select('vendors.*')
            ->orderBy('vendors.created_at', 'desc')
            ->where('vendor_type', '0')->get();

        // Add vendor type names for each vendor
        foreach ($vendors as $vendor) {
            if ($vendor->vendor_type_id) {
                $vendor->vtname = $this->getVendorTypeNames($vendor->vendor_type_id);
            } else {
                $vendor->vtname = '';
            }
        }

        return $vendors;
    }

    /**
     * Vendors with the same balance as their ledger (vendor.detail, TransactionRepository::vDetail):
     * received purchases - purchase returns + transaction debit - transaction credit
     * (all vendor / contractor transactions of the vendor, JVs and wages included).
     * Positive = payable to the vendor.
     */
    public function vendorWithBalance()
    {
        return $this->withBalance($this->vendor());
    }

    /**
     * Contractors with the same balance as their ledger: as for vendors, plus the wages of the
     * work received from them. Positive = payable to the contractor.
     */
    public function contractorWithBalance()
    {
        $wages = $this->contractorWageLines()->get()->groupBy('vendor_id')
            ->map(fn ($lines) => $lines->sum(fn ($line) => $this->wageAmount($line)));

        return $this->withBalance($this->worker())
            ->each(fn ($contractor) => $contractor->balance += (float) ($wages[$contractor->vendor_id] ?? 0));
    }

    /** Received product lines a contractor earns wages on (contractor ledger and balance). */
    public function contractorWageLines($vendorId = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('stocks')
            ->join('stock_items', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->join('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->join('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->when($vendorId !== null, fn ($query) => $query->where('stocks.employee_id', $vendorId))
            ->where('stocks.table_name', 'vendor')
            ->where('stocks.stock_type', '1') // StockIN
            ->where(fn ($query) => StockItem::whereEarnsWages($query))
            ->select(
                'stocks.employee_id as vendor_id',
                'stocks.stock_id',
                'stocks.stock_no',
                'stocks.stock_date as transaction_date',
                'stocks.created_at',
                'stock_items.quantity',
                'stock_items.work_wages',
                'products.article_no',
                'shead.name as size_name',
                'sthead.name as stage_name'
            );
    }

    /** Wages a contractor earned before a date: part of the opening balance of a filtered ledger. */
    public function contractorWagesBefore($vendorId, string $date): float
    {
        return (float) $this->contractorWageLines($vendorId)->where('stocks.stock_date', '<', $date)->get()
            ->sum(fn ($line) => $this->wageAmount($line));
    }

    /** Wages of one received line: each work's rate ("10|2.5") x quantity, rounded per work. */
    public function wageAmount($line): float
    {
        return (float) array_sum(array_map(
            fn ($rate) => round((float) $rate * (float) $line->quantity, 2),
            explode('|', $line->work_wages)
        ));
    }

    private function withBalance($vendors)
    {
        $purchases = DB::table('purchases')
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.purchase_id')
            ->join('receive_materials', 'purchase_items.purchase_item_id', '=', 'receive_materials.purchase_item_id')
            ->groupBy('purchases.vendor_id')
            ->select('purchases.vendor_id', DB::raw('SUM(receive_materials.approved_qty * purchase_items.price) as amount'))
            ->pluck('amount', 'vendor_id');

        $purchaseReturns = DB::table('returns')
            ->join('return_materials', 'return_materials.return_id', '=', 'returns.return_id')
            ->join('receive_materials', 'receive_materials.receive_material_id', '=', 'return_materials.receive_material_id')
            ->join('purchase_items', 'purchase_items.purchase_item_id', '=', 'receive_materials.purchase_item_id')
            ->join('purchases', 'purchases.purchase_id', '=', 'purchase_items.purchase_id')
            ->groupBy('purchases.vendor_id')
            ->select('purchases.vendor_id', DB::raw('SUM(return_materials.quantity * purchase_items.price) as amount'))
            ->pluck('amount', 'vendor_id');

        $transactions = DB::table('transactions')
            ->whereIn('transaction_to', ['vendor', 'contractor'])
            ->groupBy('payee_id')
            ->select('payee_id', DB::raw('SUM(COALESCE(debit, 0) - COALESCE(credit, 0)) as amount'))
            ->pluck('amount', 'payee_id');

        foreach ($vendors as $vendor) {
            $id = $vendor->vendor_id;
            $vendor->balance = (float) ($purchases[$id] ?? 0)
                - (float) ($purchaseReturns[$id] ?? 0)
                + (float) ($transactions[$id] ?? 0);
        }

        return $vendors;
    }

    public function get($id)
    {
        $vendor = Vendor::where('vendor_id', $id)
            ->join('heads as chead', 'chead.head_id', '=', 'vendors.city_id')
            ->select('vendors.*', 'chead.name as cname')
            ->first();

        if ($vendor && $vendor->vendor_type_id) {
            $vendor->vtname = $this->getVendorTypeNames($vendor->vendor_type_id);
        }

        return $vendor;
    }

    private function getVendorTypeNames($vendorTypeIds)
    {
        if (empty($vendorTypeIds)) {
            return '';
        }

        $typeIds = explode('|', $vendorTypeIds);
        $types = DB::table('heads')
            ->whereIn('head_id', $typeIds)
            ->pluck('name')
            ->toArray();

        return implode(', ', $types);
    }

    /** V{NNNN} (vendors): highest + 1; locked inside a save, a preview otherwise. */
    public function refNo()
    {
        return (new \App\Support\DocumentNumbers())->nextVendorNo(DB::transactionLevel() === 0);
    }

    /** C{NNNN} (contractors): highest + 1; locked inside a save, a preview otherwise. */
    public function refNo2()
    {
        return (new \App\Support\DocumentNumbers())->nextContractorNo(DB::transactionLevel() === 0);
    }

    /** The vendor / contractor number is assigned here (under a lock), never taken from the form. */
    public function store(array $data)
    {
        return \App\Support\DocumentNumbers::saving(function () use ($data) {
            $numbers = new \App\Support\DocumentNumbers();
            $data['vendor_no'] = (string) ($data['vendor_type'] ?? '0') === '1' ? $numbers->nextContractorNo() : $numbers->nextVendorNo();
            $data['created_by'] = auth()->id();

            return Vendor::create($data)->vendor_id;
        });
    }

    public function update($id, array $data)
    {
        $update = Vendor::findOrFail($id);
        $update->update($data);

        return $update->vendor_id;
    }

    /**
     * Contractors are vendors rows with vendor_type 1.
     */
    public function isContractor($id): bool
    {
        return (string) Vendor::findOrFail($id)->vendor_type === '1';
    }

    /**
     * Vendors and contractors (vendor_type 1) can be deleted only while nothing uses them;
     * their own opening balance entry and images are deleted with them.
     */
    public function deletionImpact($id): DeletionImpact
    {
        $vendor = Vendor::findOrFail($id);
        $party = (string) $vendor->vendor_type === '1' ? 'contractor' : 'vendor';
        $impact = DeletionImpact::for(ucfirst($party).' '.$vendor->vendor_no.' ('.$vendor->name.')');
        $vendorStock = fn ($q) => $q->where('table_name', 'vendor');
        $ledger = fn ($q) => $q->whereIn('transaction_to', ['vendor', 'contractor'])->where('transaction_type', '!=', 'openingBalance');
        $opening = fn ($q) => $q->whereIn('transaction_to', ['vendor', 'contractor'])->where('transaction_type', 'openingBalance');

        $impact->blockIf($this->refCount('purchases', 'vendor_id', $id), 'purchase', null, $this->refExamples('purchases', 'vendor_id', $id, 'purchase_no'));
        $impact->blockIf($this->refCount('materials', 'vendor_id', $id), 'material (default vendor)', 'materials (default vendor)', $this->refExamples('materials', 'vendor_id', $id, 'name'));
        $impact->blockIf($this->refCount('stocks', 'employee_id', $id, $vendorStock), 'issuance / receiving / PTC record', 'issuance / receiving / PTC records', $this->refExamples('stocks', 'employee_id', $id, 'stock_no', $vendorStock));
        $impact->blockIf($this->refCount('transactions', 'payee_id', $id, $ledger), 'ledger transaction (payment / journal voucher)', 'ledger transactions (payments / journal vouchers)');
        $impact->blockIf($this->refCount('banks', 'banker_id', $id, fn ($q) => $q->whereIn('bank_holder', ['vendor', 'contractor'])), 'bank account');

        $impact->cascadeIf($this->refCount('transactions', 'payee_id', $id, $opening), 'opening balance entry', 'opening balance entries');
        $impact->cascadeIf(app(ImageRepository::class)->countFor('vendors', $id), 'image');
        $impact->cascadeIf(app(PartyPriceRepository::class)->countFor(['party', 'vendor', $id]), 'material / product price');
        $impact->cascadeIf(app(ProductCostRepository::class)->countForPerson('vendor', (int) $id), 'own product wage rate');

        return $impact;
    }

    public function delete($id)
    {
        DB::table('transactions')->whereIn('transaction_to', ['vendor', 'contractor'])->where('transaction_type', 'openingBalance')->where('payee_id', $id)->delete();
        app(ImageRepository::class)->deleteFor('vendors', $id);
        app(PartyPriceRepository::class)->deleteFor(['party', 'vendor', $id]);
        app(ProductCostRepository::class)->deleteForPerson('vendor', (int) $id);

        return Vendor::findOrFail($id)->delete();
    }
}
