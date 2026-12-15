<?php

namespace App\Repositories;

use App\Exceptions\DeletionBlockedException;
use App\Exceptions\DocumentLockedException;
use App\Models\Stock;
use App\Models\StockItem;
use App\Support\DeletionImpact;
use App\Support\DocumentNumbers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * General Issuance: material handed out for any purpose, without a PTC, product or stage (machine
 * parts, consumables, samples...). Kept apart from PTC.
 *
 *   issuance  stocks row stock_type 2, stock_status Stock::STATUS_GENERAL_ISSUANCE, GI-{YYMM}{NNN}
 *   return    stocks row stock_type 1, same status, issue_id = the issuance, GR-{YYMM}{NNN}
 *
 * Lines are material lines only (product_type_id 0), so the shared material stock formula, the material
 * ledger and the negative-stock check (D3) count them like every other stock movement. The worker
 * (employee / contractor) and the order are optional; table_name is '' when nobody is named.
 * What is not returned counts as used. No wages are earned on these documents.
 */
class GeneralIssuanceRepository implements GlobalInterface
{
    public const WORKERS = ['employee', 'vendor'];

    public function __construct(protected StockItemRepository $stockItems)
    {
    }

    public function all()
    {
        $issued = fn ($type) => DB::table('stock_items')->join('stocks as doc', 'doc.stock_id', '=', 'stock_items.stock_id')
            ->where('doc.stock_type', $type)->where('doc.stock_status', Stock::STATUS_GENERAL_ISSUANCE)
            ->selectRaw('COALESCE(SUM(stock_items.quantity), 0)');

        return $this->documents()
            ->where('stocks.stock_type', 2)
            ->selectSub(DB::table('stock_items')->whereColumn('stock_items.stock_id', 'stocks.stock_id')->selectRaw('COUNT(*)'), 'line_count')
            ->selectSub($issued(2)->whereColumn('doc.stock_id', 'stocks.stock_id'), 'issued')
            ->selectSub($issued(1)->whereColumn('doc.issue_id', 'stocks.stock_id'), 'returned')
            ->orderBy('stocks.stock_date', 'desc')
            ->orderBy('stocks.stock_id', 'desc')
            ->get();
    }

    /** One issuance (404 for anything else). */
    public function get($id)
    {
        return $this->documents()->where('stocks.stock_type', 2)->where('stocks.stock_id', $id)->firstOrFail();
    }

    /** One return of an issuance (404 for anything else). */
    public function getReturn($returnId)
    {
        return $this->documents()->where('stocks.stock_type', 1)->where('stocks.stock_id', $returnId)->firstOrFail();
    }

    /**
     * The issuance's materials: issued, returned (all its returns) and used, with names and the
     * stock left now. @return Collection of (material_id, material_no, name, unit, issued, returned, used, in_stock)
     */
    public function lines($id): Collection
    {
        $returned = $this->returnedByMaterial((int) $id);
        $stock = $this->stockItems->stock()->keyBy('material_id');

        return DB::table('stock_items')
            ->join('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('heads as unit', 'unit.head_id', '=', 'materials.unit_id')
            ->where('stock_items.stock_id', $id)
            ->orderBy('stock_items.stock_item_id')
            ->get(['stock_items.stock_item_id', 'stock_items.material_id', 'stock_items.quantity', 'materials.material_no', 'materials.name', 'unit.name as unit'])
            ->map(function ($line) use ($returned, $stock) {
                $row = $stock->get($line->material_id);
                $line->issued = round((float) $line->quantity, 2);
                $line->returned = round($returned[$line->material_id] ?? 0, 2);
                $line->used = round($line->issued - $line->returned, 2);
                $line->in_stock = $row ? round($row->total_received + $row->stockIn - $row->stockOut - $row->total_returned, 2) : 0.0;

                return $line;
            });
    }

    /** Returns of an issuance, each with its lines (material_no, name, unit, quantity). */
    public function returns($id): Collection
    {
        $returns = $this->documents()->where('stocks.stock_type', 1)->where('stocks.issue_id', $id)->orderBy('stocks.stock_id')->get();
        $lines = DB::table('stock_items')
            ->join('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('heads as unit', 'unit.head_id', '=', 'materials.unit_id')
            ->whereIn('stock_items.stock_id', $returns->pluck('stock_id'))
            ->orderBy('stock_items.stock_item_id')
            ->get(['stock_items.stock_id', 'stock_items.material_id', 'stock_items.quantity', 'materials.material_no', 'materials.name', 'unit.name as unit'])
            ->groupBy('stock_id');

        return $returns->each(fn ($return) => $return->lines = $lines->get($return->stock_id, collect()));
    }

    public function refNo(): string
    {
        return (new DocumentNumbers)->nextGeneralIssuanceNo(DB::transactionLevel() === 0);
    }

    /**
     * $data: stock_date, issued_to ("employee:ID" | "vendor:ID" | ''), order_id (0 = none), description,
     * lines: [[material_id, quantity], ...]. Refused when a material would go below zero (D3).
     */
    public function store(array $data)
    {
        return DB::transaction(function () use ($data) {
            $lines = $this->normalise($data['lines'] ?? []);
            $this->stockItems->lockMaterials(array_keys($lines));

            $stockId = app(StockRepository::class)->store($this->header($data) + [
                'stock_no' => (new DocumentNumbers)->nextGeneralIssuanceNo(),
                'stock_type' => 2,
                'stock_status' => Stock::STATUS_GENERAL_ISSUANCE,
            ]);
            foreach ($lines as $materialId => $quantity) {
                $this->storeLine($stockId, $materialId, $quantity);
            }
            $this->stockItems->assertMaterialsAvailable(array_keys($lines), [$stockId]);

            return $stockId;
        });
    }

    /**
     * Header and lines can be changed; a material already returned cannot be removed or lowered
     * below what came back (D4). Returns keep the worker / order they were saved with.
     */
    public function update($id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $issuance = Stock::where('stock_id', $id)->where('stock_type', 2)->where('stock_status', Stock::STATUS_GENERAL_ISSUANCE)->lockForUpdate()->firstOrFail();
            $lines = $this->normalise($data['lines'] ?? []);
            $current = StockItem::where('stock_id', $id)->lockForUpdate()->get()->groupBy('material_id');
            $this->stockItems->lockMaterials(array_merge(array_keys($lines), $current->keys()->all()));

            foreach ($this->returnedByMaterial((int) $id) as $materialId => $returned) {
                if (($lines[$materialId] ?? 0) + 0.0001 < $returned) {
                    $name = DB::table('materials')->where('material_id', $materialId)->value(DB::raw("CONCAT(material_no, ' - ', name)"));
                    throw new DocumentLockedException("{$name}: ".$this->trim($returned).' already came back, so the issued quantity cannot be lower.'.DocumentLockedException::ASK_ADMIN);
                }
            }

            $issuance->update($this->header($data));
            foreach ($current as $materialId => $items) {
                $keep = $items->shift();
                $items->each->delete();
                isset($lines[$materialId]) ? $keep->update(['quantity' => $lines[$materialId]]) : $keep->delete();
            }
            foreach (array_diff_key($lines, $current->all()) as $materialId => $quantity) {
                $this->storeLine((int) $id, $materialId, $quantity);
            }
            $this->stockItems->assertMaterialsAvailable(array_merge(array_keys($lines), $current->keys()->all()), [(int) $id]);

            return (int) $id;
        });
    }

    /**
     * Material coming back from an issuance: at most what is still out per material.
     * $data: stock_date, description, quantities: [material_id => quantity].
     */
    public function storeReturn($id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $issuance = Stock::where('stock_id', $id)->where('stock_type', 2)->where('stock_status', Stock::STATUS_GENERAL_ISSUANCE)->lockForUpdate()->firstOrFail();
            $issued = StockItem::where('stock_id', $id)->get()->groupBy('material_id')->map(fn ($items) => (float) $items->sum('quantity'));
            $returned = $this->returnedByMaterial((int) $id);

            $lines = [];
            foreach ($data['quantities'] ?? [] as $materialId => $quantity) {
                $quantity = round((float) $quantity, 2);
                if ($quantity <= 0) {
                    continue;
                }
                $open = round(($issued[$materialId] ?? 0) - ($returned[$materialId] ?? 0), 2);
                if ($quantity > $open + 0.0001) {
                    $name = DB::table('materials')->where('material_id', $materialId)->value(DB::raw("CONCAT(material_no, ' - ', name)")) ?? 'This material';
                    throw ValidationException::withMessages(['quantities' => "{$name}: only ".$this->trim(max(0, $open)).' still out on this issuance.']);
                }
                $lines[(int) $materialId] = $quantity;
            }
            if (! $lines) {
                throw ValidationException::withMessages(['quantities' => 'Enter the quantity that came back for at least one material.']);
            }

            $returnId = app(StockRepository::class)->store([
                'stock_no' => (new DocumentNumbers)->nextGeneralReturnNo(),
                'issue_id' => $issuance->stock_id,
                'order_id' => $issuance->order_id,
                'table_name' => $issuance->table_name,
                'employee_id' => $issuance->employee_id,
                'stock_type' => 1,
                'stock_status' => Stock::STATUS_GENERAL_ISSUANCE,
                'stock_date' => $data['stock_date'],
                'description' => $data['description'] ?? null,
            ]);
            foreach ($lines as $materialId => $quantity) {
                $this->storeLine($returnId, $materialId, $quantity);
            }

            return $returnId;
        });
    }

    /** An issuance with returns is kept (delete the returns first). */
    public function deletionImpact($id): DeletionImpact
    {
        $issuance = $this->get($id);
        $impact = DeletionImpact::for('General issuance '.$issuance->stock_no);
        $returns = $this->returns($id);
        $impact->blockIf($returns->count(), 'return', null, $returns->pluck('stock_no')->all());
        $impact->cascadeIf(DB::table('stock_items')->where('stock_id', $id)->count(), 'material line');
        $impact->note('The issued material comes back into stock.');

        return $impact;
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $this->get($id);
            Stock::where('stock_id', $id)->lockForUpdate()->first();
            if (Stock::where('issue_id', $id)->where('stock_status', Stock::STATUS_GENERAL_ISSUANCE)->exists()) {
                throw new DeletionBlockedException('This issuance has returns: delete them first.');
            }

            return app(StockRepository::class)->purge([(int) $id]);
        });
    }

    /** A return cannot be deleted once the material that came back was used again. */
    public function returnDeletionImpact($returnId): DeletionImpact
    {
        $return = $this->getReturn($returnId);
        $impact = DeletionImpact::for('Return '.$return->stock_no);
        foreach ($this->stockItems->stockInRemovalShortfalls([(int) $returnId]) as $shortfall) {
            $impact->block('returned material already used: '.$shortfall);
        }
        $impact->cascadeIf(DB::table('stock_items')->where('stock_id', $returnId)->count(), 'material line');
        $impact->note('The returned quantity counts as used again.');

        return $impact;
    }

    public function deleteReturn($returnId)
    {
        return DB::transaction(function () use ($returnId) {
            $return = $this->getReturn($returnId);
            Stock::where('stock_id', $returnId)->lockForUpdate()->first();
            if ($shortfalls = $this->stockItems->stockInRemovalShortfalls([(int) $returnId])) {
                throw new DeletionBlockedException('Return '.$return->stock_no.' cannot be deleted: '.implode('; ', $shortfalls));
            }
            app(StockRepository::class)->purge([(int) $returnId]);

            return (int) $return->issue_id;
        });
    }

    /** Issuances and returns with worker, order and the user who entered them. */
    private function documents()
    {
        return Stock::query()
            ->where('stocks.stock_status', Stock::STATUS_GENERAL_ISSUANCE)
            ->leftJoin('orders', 'orders.order_id', '=', 'stocks.order_id')
            ->leftJoin('employees', fn ($join) => $join->on('employees.employee_id', '=', 'stocks.employee_id')->where('stocks.table_name', 'employee'))
            ->leftJoin('vendors', fn ($join) => $join->on('vendors.vendor_id', '=', 'stocks.employee_id')->where('stocks.table_name', 'vendor'))
            ->leftJoin('users', 'users.id', '=', 'stocks.created_by')
            ->select('stocks.*', 'orders.job_no', 'users.name as user_name')
            ->selectRaw("CASE WHEN stocks.table_name = 'employee' THEN CONCAT(employees.employee_no, ' - ', employees.name)
                WHEN stocks.table_name = 'vendor' THEN CONCAT(vendors.vendor_no, ' - ', vendors.fname) END as issued_to");
    }

    /** material_id => quantity returned on all returns of the issuance. */
    private function returnedByMaterial(int $issuanceId): array
    {
        return DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->where('stocks.issue_id', $issuanceId)
            ->where('stocks.stock_type', 1)
            ->where('stocks.stock_status', Stock::STATUS_GENERAL_ISSUANCE)
            ->groupBy('stock_items.material_id')
            ->selectRaw('stock_items.material_id, SUM(stock_items.quantity) as qty')
            ->pluck('qty', 'material_id')
            ->map(fn ($qty) => (float) $qty)
            ->all();
    }

    /** Header columns from the form; the worker is optional. */
    private function header(array $data): array
    {
        [$table, $workerId] = array_pad(explode(':', (string) ($data['issued_to'] ?? ''), 2), 2, 0);
        if (! in_array($table, self::WORKERS, true) || (int) $workerId <= 0) {
            [$table, $workerId] = ['', 0];
        }

        return [
            'stock_date' => $data['stock_date'],
            'order_id' => (int) ($data['order_id'] ?? 0),
            'table_name' => $table,
            'employee_id' => (int) $workerId,
            'description' => $data['description'] ?? null,
        ];
    }

    /** Form lines -> [material_id => quantity]; the same material twice is added up. */
    private function normalise(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $materialId = (int) ($line['material_id'] ?? 0);
            $quantity = round((float) ($line['quantity'] ?? 0), 2);
            if ($materialId > 0 && $quantity > 0) {
                $out[$materialId] = round(($out[$materialId] ?? 0) + $quantity, 2);
            }
        }
        if (! $out) {
            throw ValidationException::withMessages(['lines' => 'Add at least one material with a quantity.']);
        }

        return $out;
    }

    private function storeLine(int $stockId, int $materialId, float $quantity): void
    {
        $this->stockItems->store([
            'stock_id' => $stockId,
            'product_type_id' => 0,
            'material_id' => $materialId,
            'component_product_type_id' => null,
            'quantity' => $quantity,
            'stage_id' => 0,
            'ptc_virtual' => 0,
            'work_logs' => '0',
            'work_wages' => '0',
        ]);
    }

    private function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
