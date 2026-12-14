<?php

namespace App\Repositories;

use App\Exceptions\PtcStockException;
use App\Exceptions\StockBatchException;
use App\Models\Stock;
use App\Models\StockItem;
use App\Support\PtcPieceFlow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PTC virtual stock and issuance/receiving balances.
 *
 * Products received back against a PTC issuance stay inside that PTC
 * (stock_items.ptc_virtual = 1) and never enter general stock on their own.
 * From there a quantity is either:
 *   - transferred to another stage: a PTC issuance line with ptc_virtual = 1, or
 *   - released to general stock: a stock_type = 1 record with
 *     stock_status = Stock::STATUS_PTC_RELEASED whose items are ordinary
 *     (ptc_virtual = 0) stock-in lines, counted once by the general stock queries.
 *
 * available(product, stage) = received - transferred - released
 *
 * Materials and components returned on a receiving go back to general stock
 * (ptc_virtual = 0), as before; whatever is not returned is consumed.
 */
class PtcStockRepository implements GlobalInterface
{
    private const EPSILON = 0.0001;

    protected $stockRepository;

    protected $stockItemRepository;

    protected $productCostRepository;

    protected $headRepository;

    protected $stockBatchRepository;

    public function __construct(
        StockRepository $stockRepository,
        StockItemRepository $stockItemRepository,
        ProductCostRepository $productCostRepository,
        HeadRepository $headRepository,
        StockBatchRepository $stockBatchRepository
    ) {
        $this->stockRepository = $stockRepository;
        $this->stockItemRepository = $stockItemRepository;
        $this->productCostRepository = $productCostRepository;
        $this->headRepository = $headRepository;
        $this->stockBatchRepository = $stockBatchRepository;
    }

    public function all()
    {
        return Stock::where('is_ptc_master', 1)->get();
    }

    public function get($id)
    {
        return $this->virtualStock($id);
    }

    public function store(array $data)
    {
        return $this->release($data['ptc_id'], $data['lines'], $data['stock_date'], $data['description'] ?? null);
    }

    public function update($id, array $data) {}

    public function delete($id) {}

    // ==================================================
    // ================ Balances ========================
    // ==================================================

    /**
     * Issuance records of a PTC (the master is the initial issuance), oldest first.
     * Keyed by stock_id; each row carries its display sequence (I001, I002, ...).
     */
    public function issuances($ptcId): Collection
    {
        $issuances = Stock::where(function ($query) use ($ptcId) {
            $query->where(function ($q) use ($ptcId) {
                $q->where('stock_id', $ptcId)->where('is_ptc_master', 1);
            })->orWhere(function ($q) use ($ptcId) {
                $q->where('ptc_id', $ptcId)->where('stock_type', 2);
            });
        })
            ->orderBy('stock_id')
            ->get(['stock_id', 'stock_no', 'is_ptc_master', 'issue_for', 'current_stage_id', 'stock_date']);

        return $issuances->values()->each(function ($issuance, $index) {
            $issuance->seq_no = str_pad($index + 1, 3, '0', STR_PAD_LEFT);
        })->keyBy('stock_id');
    }

    /**
     * Display reference of every record of a PTC (without the "PTC-{no} / " prefix),
     * keyed by stock_id: issuances I001, I002, ... (the master is I001), receipts
     * R{n}-I{issuance seq}, releases REL{n}.
     *
     * Stored stock_no values number issuances without the master (2609005-001 is I002)
     * and receipts after that stored number, so they are not used for display.
     */
    public function references($ptcId): Collection
    {
        $seq = $this->issuances($ptcId)->pluck('seq_no', 'stock_id');
        $ptcNo = Stock::where('stock_id', $ptcId)->value('stock_no');
        $refs = $seq->map(fn ($no) => 'I'.$no);

        $receiptCount = [];
        $records = Stock::where('ptc_id', $ptcId)->where('stock_type', 1)->orderBy('stock_id')
            ->get(['stock_id', 'stock_no', 'stock_status', 'issue_id']);
        foreach ($records as $record) {
            if ($record->stock_status != Stock::STATUS_PTC_RELEASED && isset($seq[$record->issue_id])) {
                $receiptCount[$record->issue_id] = ($receiptCount[$record->issue_id] ?? 0) + 1;
                $refs[$record->stock_id] = 'R'.$receiptCount[$record->issue_id].'-I'.$seq[$record->issue_id];
            } else {
                $refs[$record->stock_id] = Stock::ptcDisplayNo($record->stock_no, $ptcNo);
            }
        }

        return $refs;
    }

    /**
     * Issued vs received quantities for every issuance of a PTC.
     *
     * Product lines (finished/semi-finished goods) must be received back in full
     * (any stage, including Rejected) - the difference is "outstanding".
     * Materials and components are inputs: what is not returned is consumed.
     * Components come back Unused (to the stage they were issued from) or Damaged
     * (to the Rejected stage): received = unused + damaged, returnable = issued - received.
     */
    public function issuanceBalances($ptcId): Collection
    {
        $issuances = $this->issuances($ptcId);
        if ($issuances->isEmpty()) {
            return collect();
        }
        $issuanceIds = $issuances->keys()->all();

        $issued = DB::table('stock_items')
            ->whereIn('stock_id', $issuanceIds)
            ->select(
                'stock_id as issuance_id',
                'product_type_id',
                'material_id',
                DB::raw('COALESCE(component_product_type_id, 0) as component_id'),
                DB::raw('SUM(quantity) as qty')
            )
            ->groupBy('stock_id', 'product_type_id', 'material_id', DB::raw('COALESCE(component_product_type_id, 0)'))
            ->get();

        $received = DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->whereIn('stocks.issue_id', $issuanceIds)
            ->where('stocks.ptc_id', $ptcId)
            ->where('stocks.stock_type', 1)
            ->where('stocks.stock_status', '!=', Stock::STATUS_PTC_RELEASED)
            ->select(
                'stocks.issue_id as issuance_id',
                'stock_items.product_type_id',
                'stock_items.material_id',
                DB::raw('COALESCE(stock_items.component_product_type_id, 0) as component_id'),
                DB::raw('SUM(stock_items.quantity) as qty'),
                DB::raw('SUM(CASE WHEN stock_items.stage_id = '.Stock::STAGE_REJECTED.' THEN stock_items.quantity ELSE 0 END) as damaged')
            )
            ->groupBy('stocks.issue_id', 'stock_items.product_type_id', 'stock_items.material_id', DB::raw('COALESCE(stock_items.component_product_type_id, 0)'))
            ->get();

        $balances = [];
        foreach ($issuances as $id => $issuance) {
            $balances[$id] = [
                'issuance_id' => $id,
                'seq_no' => $issuance->seq_no,
                'issue_for' => $issuance->issue_for,
                'products' => [],
                'materials' => [],
                'components' => [],
            ];
        }

        foreach (['issued' => $issued, 'received' => $received] as $column => $rows) {
            foreach ($rows as $row) {
                if ($row->component_id > 0) {
                    $group = 'components';
                    $key = $row->component_id;
                } elseif ($row->material_id > 0) {
                    $group = 'materials';
                    $key = $row->material_id;
                } else {
                    $group = 'products';
                    $key = $row->product_type_id;
                }
                $line = $balances[$row->issuance_id][$group][$key] ?? ['issued' => 0, 'received' => 0, 'damaged' => 0];
                $line[$column] += (float) $row->qty;
                if ($column === 'received') {
                    $line['damaged'] += (float) ($row->damaged ?? 0);
                }
                $balances[$row->issuance_id][$group][$key] = $line;
            }
        }

        foreach ($balances as &$balance) {
            $outstanding = 0;
            $produced = 0;
            foreach ($balance['products'] as &$line) {
                $line['outstanding'] = max(0, $this->round($line['issued'] - $line['received']));
                $outstanding += $line['outstanding'];
                $produced += $line['received'];
            }
            unset($line);
            foreach (['materials', 'components'] as $group) {
                foreach ($balance[$group] as &$line) {
                    $line['returnable'] = max(0, $this->round($line['issued'] - $line['received']));
                    $line['damaged'] = $this->round($line['damaged']);
                    $line['unused'] = $this->round($line['received'] - $line['damaged']);
                }
                unset($line);
            }

            $hasProducts = collect($balance['products'])->contains(fn ($line) => $line['issued'] > 0);
            $receivedAny = collect(['products', 'materials', 'components'])
                ->contains(fn ($group) => collect($balance[$group])->contains(fn ($line) => $line['received'] > 0));

            $balance['has_products'] = $hasProducts;
            $balance['outstanding'] = $this->round($outstanding);
            $balance['produced'] = $this->round($produced);
            $balance['received_any'] = $receivedAny;
            $balance['status'] = ! $receivedAny ? 'pending' : ($outstanding > 0 ? 'partial' : 'received');
            // Product lines are closed once fully received; material-only issuances
            // (e.g. cloth to be cut) can keep producing output, and unused
            // materials/components can still be returned.
            $balance['can_receive'] = $outstanding > 0
                || ! $hasProducts
                || collect($balance['materials'])->contains(fn ($line) => $line['returnable'] > 0)
                || collect($balance['components'])->contains(fn ($line) => $line['returnable'] > 0);
        }
        unset($balance);

        return collect($balances);
    }

    /**
     * PTC virtual stock per product and stage.
     */
    public function virtualStock($ptcId): Collection
    {
        $released = Stock::STATUS_PTC_RELEASED;

        $rows = DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->where('stocks.ptc_id', $ptcId)
            ->where('stock_items.material_id', 0)
            ->whereRaw('COALESCE(stock_items.component_product_type_id, 0) = 0')
            ->where(function ($query) use ($released) {
                $query->where('stock_items.ptc_virtual', 1)
                    ->orWhere('stocks.stock_status', $released);
            })
            ->select(
                'stock_items.product_type_id',
                'stock_items.stage_id',
                'products.article_no',
                'products.name as product_name',
                'shead.name as size_name',
                'sthead.name as stage_name',
                DB::raw('SUM(CASE WHEN stocks.stock_type = 1 AND stock_items.ptc_virtual = 1 THEN stock_items.quantity ELSE 0 END) as received'),
                DB::raw('SUM(CASE WHEN stocks.stock_type = 2 AND stock_items.ptc_virtual = 1 THEN stock_items.quantity ELSE 0 END) as transferred'),
                DB::raw("SUM(CASE WHEN stocks.stock_status = {$released} AND stock_items.ptc_virtual = 0 THEN stock_items.quantity ELSE 0 END) as released")
            )
            ->groupBy('stock_items.product_type_id', 'stock_items.stage_id', 'products.article_no', 'products.name', 'shead.name', 'sthead.name')
            ->orderBy('stock_items.product_type_id')
            ->orderBy('stock_items.stage_id')
            ->get();

        return $rows->map(function ($row) {
            $row->received = $this->round($row->received);
            $row->transferred = $this->round($row->transferred);
            $row->released = $this->round($row->released);
            $row->available = $this->round($row->received - $row->transferred - $row->released);

            return $row;
        });
    }

    /**
     * Product still in production for an order, per product type: across the order's open PTCs,
     * pieces issued and not yet received back plus pieces in PTC stock (rejected excluded).
     *
     * @return array<int, float> product_type_id => quantity
     */
    public function orderWorkInProgress($orderId): array
    {
        $workInProgress = [];
        $ptcIds = Stock::where('is_ptc_master', 1)
            ->where('order_id', $orderId)
            ->where('stock_status', Stock::STATUS_PTC_IN_PROGRESS)
            ->pluck('stock_id');

        foreach ($ptcIds as $ptcId) {
            foreach ($this->workInProgress($ptcId) as $productTypeId => $quantity) {
                $workInProgress[$productTypeId] = ($workInProgress[$productTypeId] ?? 0) + $quantity;
            }
        }

        return array_map(fn ($quantity) => $this->round($quantity), $workInProgress);
    }

    /**
     * Product still in production in one PTC, per product type: issued and not yet received back,
     * plus received and not yet released (PTC stock, rejected excluded).
     *
     * @return array<int, float> product_type_id => quantity
     */
    public function workInProgress($ptcId): array
    {
        $workInProgress = [];
        foreach ($this->virtualStock($ptcId) as $row) {
            if ((int) $row->stage_id !== Stock::STAGE_REJECTED && $row->available > 0) {
                $workInProgress[$row->product_type_id] = ($workInProgress[$row->product_type_id] ?? 0) + $row->available;
            }
        }
        foreach ($this->issuanceBalances($ptcId) as $balance) {
            foreach ($balance['products'] as $productTypeId => $line) {
                $workInProgress[$productTypeId] = ($workInProgress[$productTypeId] ?? 0) + $line['outstanding'];
            }
        }

        return array_map(fn ($quantity) => $this->round($quantity), $workInProgress);
    }

    /**
     * Available PTC stock keyed by "{product_type_id}_{stage_id}".
     */
    public function virtualAvailableMap($ptcId): array
    {
        return $this->virtualStock($ptcId)
            ->mapWithKeys(fn ($row) => [$row->product_type_id.'_'.$row->stage_id => $row->available])
            ->all();
    }

    /**
     * Materials and components issued into the PTC vs returned, with the consumed difference.
     * Component returns are split into unused (back to usable stock) and damaged (Rejected stage).
     */
    public function consumption($ptcId): array
    {
        $issuanceIds = $this->issuances($ptcId)->keys()->all();
        if (empty($issuanceIds)) {
            return ['materials' => collect(), 'components' => collect()];
        }

        $materials = DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->join('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->where('stock_items.material_id', '>', 0)
            ->where(function ($query) use ($issuanceIds) {
                $query->whereIn('stocks.stock_id', $issuanceIds)
                    ->orWhere(function ($q) use ($issuanceIds) {
                        $q->whereIn('stocks.issue_id', $issuanceIds)
                            ->where('stocks.stock_type', 1)
                            ->where('stocks.stock_status', '!=', Stock::STATUS_PTC_RELEASED);
                    });
            })
            ->select(
                'materials.material_id',
                'materials.name',
                'uhead.name as unit',
                DB::raw('SUM(CASE WHEN stocks.stock_type = 2 OR stocks.is_ptc_master = 1 THEN stock_items.quantity ELSE 0 END) as issued'),
                DB::raw('SUM(CASE WHEN stocks.stock_type = 1 THEN stock_items.quantity ELSE 0 END) as returned')
            )
            ->groupBy('materials.material_id', 'materials.name', 'uhead.name')
            ->get();

        $components = DB::table('stock_items')
            ->join('stocks', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->join('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
            ->join('products as cp', 'cp.product_id', '=', 'cpt.product_id')
            ->leftJoin('heads as csize', 'csize.head_id', '=', 'cpt.size_id')
            ->where('stock_items.component_product_type_id', '>', 0)
            ->where(function ($query) use ($issuanceIds) {
                $query->whereIn('stocks.stock_id', $issuanceIds)
                    ->orWhere(function ($q) use ($issuanceIds) {
                        $q->whereIn('stocks.issue_id', $issuanceIds)
                            ->where('stocks.stock_type', 1)
                            ->where('stocks.stock_status', '!=', Stock::STATUS_PTC_RELEASED);
                    });
            })
            ->select(
                'stock_items.component_product_type_id',
                'cp.article_no',
                'cp.name',
                'csize.name as size_name',
                DB::raw('SUM(CASE WHEN stocks.stock_type = 2 OR stocks.is_ptc_master = 1 THEN stock_items.quantity ELSE 0 END) as issued'),
                DB::raw('SUM(CASE WHEN stocks.stock_type = 1 THEN stock_items.quantity ELSE 0 END) as returned'),
                DB::raw('SUM(CASE WHEN stocks.stock_type = 1 AND stock_items.stage_id = '.Stock::STAGE_REJECTED.' THEN stock_items.quantity ELSE 0 END) as damaged')
            )
            ->groupBy('stock_items.component_product_type_id', 'cp.article_no', 'cp.name', 'csize.name')
            ->get();

        $withConsumed = function ($row) {
            $row->issued = $this->round($row->issued);
            $row->returned = $this->round($row->returned);
            $row->consumed = $this->round($row->issued - $row->returned);
            $row->damaged = $this->round($row->damaged ?? 0);
            $row->unused = $this->round($row->returned - $row->damaged);

            return $row;
        };

        return [
            'materials' => $materials->map($withConsumed),
            'components' => $components->map($withConsumed),
        ];
    }

    /**
     * The product's stages in order (heads with head_id, name).
     */
    public function productStages($ptcId): Collection
    {
        $stageIds = DB::table('product_types')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->where('product_types.product_type_id', $this->ptcProductTypeId($ptcId))
            ->value('products.stage_ids');

        return $stageIds ? $this->headRepository->getByIds(explode('|', $stageIds))->values() : collect();
    }

    /**
     * Last stage the PTC is planned to reach. PTCs created before end_stage_id
     * was stored run to the product's last stage.
     */
    public function endStageId(Stock $ptc, Collection $stages)
    {
        return $ptc->end_stage_id ?: optional($stages->last())->head_id;
    }

    /**
     * The PTC's start stage. Started from stock (default): the stage of the stock it starts
     * from (e.g. Stage 1 = the unfinished product brought in), not a work stage - the first
     * issuance is for the stage after it. Started from raw materials: the first work stage
     * itself. PTCs created before start_stage_id was stored issued their master for the
     * start stage itself, so their master issue_for is the start.
     */
    public function startStageId(Stock $ptc)
    {
        return $ptc->start_stage_id ?: $ptc->issue_for;
    }

    /**
     * Index of the first work stage, given the start / end stage indexes: the start stage
     * itself for a raw-material PTC or a single-stage PTC, otherwise the stage after it.
     */
    public function firstWorkIndex(Stock $ptc, int $startIndex, int $endIndex): int
    {
        return ! $ptc->startsFromMaterials() && $startIndex < $endIndex ? $startIndex + 1 : $startIndex;
    }

    /**
     * Stages an issuance of this PTC can be made for: its work stages (see firstWorkIndex)
     * through its end stage, in product order.
     */
    public function issueStages(Stock $ptc, Collection $stages): Collection
    {
        $stages = $stages->values();
        $startIndex = $stages->search(fn ($stage) => $stage->head_id == $this->startStageId($ptc));
        $endIndex = $stages->search(fn ($stage) => $stage->head_id == $this->endStageId($ptc, $stages));
        $startIndex = $startIndex === false ? 0 : $startIndex;
        $endIndex = $endIndex === false ? $stages->count() - 1 : $endIndex;
        $firstWorkIndex = $this->firstWorkIndex($ptc, $startIndex, $endIndex);

        return $stages->slice($firstWorkIndex, $endIndex - $firstWorkIndex + 1)->values();
    }

    /**
     * The PTC traveller card: one row for every stage of the product (first to last,
     * whether or not work was done there), for the printed PTC. Stages without
     * activity come back with empty values so the row prints blank.
     *
     * Each row: name, status (see stageSummary), started (first issuance date for the
     * stage), issued (product issued for the first time), rework (product issued again for a
     * stage it was already at, see pieceFlow), received, rejected (received into Rejection, every
     * time), passed (pieces that passed the stage, each counted once), completed (last receipt date once the stage is fully
     * received), workers (who the stage was issued to), refs (its issuance and receipt
     * references, e.g. "I002, R1-I002", numbered as on the PTC page).
     */
    public function stageCard(Stock $ptc, ?Collection $stages = null): Collection
    {
        $stages = ($stages ?? $this->productStages($ptc->stock_id))->values();
        $summary = collect($this->stageSummary($ptc, $stages)['stages'])->keyBy('head_id');

        $worker = fn ($query) => $query
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')->where('stocks.table_name', 'vendor');
            });

        $issuances = $worker(Stock::where(function ($query) use ($ptc) {
            $query->where(function ($q) use ($ptc) {
                $q->where('stocks.stock_id', $ptc->stock_id)->where('stocks.is_ptc_master', 1);
            })->orWhere(function ($q) use ($ptc) {
                $q->where('stocks.ptc_id', $ptc->stock_id)->where('stocks.stock_type', 2);
            });
        }))->get(['stocks.stock_id', 'stocks.issue_for', 'stocks.stock_date', DB::raw('COALESCE(employees.name, vendors.fname) as worker')]);

        $receipts = Stock::where('ptc_id', $ptc->stock_id)
            ->where('stock_type', 1)
            ->where('stock_status', '!=', Stock::STATUS_PTC_RELEASED)
            ->whereIn('issue_id', $issuances->pluck('stock_id'))
            ->get(['stock_id', 'issue_id', 'stock_date']);

        $rejected = $receipts->isEmpty() ? collect() : DB::table('stock_items')
            ->whereIn('stock_id', $receipts->pluck('stock_id'))
            ->where('stage_id', Stock::STAGE_REJECTED)
            ->where('material_id', 0)
            ->whereNull('component_product_type_id')
            ->groupBy('stock_id')
            ->select('stock_id', DB::raw('SUM(quantity) as qty'))
            ->pluck('qty', 'stock_id');

        $issueFor = $issuances->pluck('issue_for', 'stock_id');
        $refs = $this->references($ptc->stock_id);
        $flow = $this->pieceFlow($ptc->stock_id, $stages);

        return $stages->map(function ($stage, $index) use ($summary, $issuances, $receipts, $rejected, $issueFor, $refs, $flow) {
            $row = $summary->get($stage->head_id);
            $stageIssuances = $issuances->where('issue_for', $stage->head_id);
            $stageReceipts = $receipts->filter(fn ($receipt) => ($issueFor[$receipt->issue_id] ?? null) == $stage->head_id);
            $rejectedQty = $stageReceipts->sum(fn ($receipt) => (float) ($rejected[$receipt->stock_id] ?? 0));
            $received = (float) ($row->received ?? 0);
            $hasActivity = $stageIssuances->isNotEmpty();
            $rework = $flow->reworkAt($index);
            $firstTime = $this->round(($row->issued ?? 0) - $rework);

            return (object) [
                'head_id' => $stage->head_id,
                'name' => $stage->name,
                'status' => $row->status ?? 'outside',
                'started' => $hasActivity ? $stageIssuances->min('stock_date') : null,
                'issued' => $hasActivity && $firstTime > 0 ? $firstTime : null,
                'rework' => $rework > 0 ? $rework : null,
                'received' => $stageReceipts->isNotEmpty() ? $this->round($received) : null,
                'rejected' => $rejectedQty > 0 ? $this->round($rejectedQty) : null,
                'passed' => $stageReceipts->isNotEmpty() ? $flow->passedAt($index) : null,
                'completed' => ($row->status ?? null) === 'completed' ? $stageReceipts->max('stock_date') : null,
                'workers' => $stageIssuances->pluck('worker')->filter()->unique()->implode(', ') ?: null,
                'refs' => $stageIssuances->pluck('stock_id')->merge($stageReceipts->pluck('stock_id'))
                    ->sort()->map(fn ($stockId) => $refs[$stockId] ?? null)->filter()->implode(', ') ?: null,
            ];
        });
    }

    /**
     * The PTC's product pieces followed through its issuances, receipts and releases: which work
     * was re-work and how many pieces passed each stage (positions in $stages).
     */
    public function pieceFlow($ptcId, Collection $stages): PtcPieceFlow
    {
        $position = $stages->values()->pluck('head_id')->map(fn ($id) => (int) $id)->flip();
        $lines = DB::table('stocks')
            ->leftJoin('stock_items', function ($join) {
                $join->on('stock_items.stock_id', '=', 'stocks.stock_id')
                    ->where('stock_items.material_id', 0)
                    ->whereRaw('COALESCE(stock_items.component_product_type_id, 0) = 0');
            })
            ->where(fn ($q) => $q->where('stocks.ptc_id', $ptcId)
                ->orWhere(fn ($q) => $q->where('stocks.stock_id', $ptcId)->where('stocks.is_ptc_master', 1)))
            ->orderBy('stocks.stock_id')
            ->orderBy('stock_items.stock_item_id')
            ->get(['stocks.stock_id', 'stocks.stock_type', 'stocks.stock_status', 'stocks.is_ptc_master', 'stocks.issue_id', 'stocks.issue_for',
                'stock_items.product_type_id', 'stock_items.stage_id', 'stock_items.rejected_stage_id', 'stock_items.ptc_virtual', 'stock_items.quantity']);

        $flow = new PtcPieceFlow;
        foreach ($lines as $line) {
            $place = $line->product_type_id.'_'.$line->stage_id;
            $isRejected = (int) $line->stage_id === Stock::STAGE_REJECTED;
            $quantity = (float) $line->quantity;

            if ($line->is_ptc_master || (int) $line->stock_type === 2) {
                $target = $position[(int) $line->issue_for] ?? null;
                if ($target === null) {
                    continue;
                }
                // The initial issuance starts the work: good stock on it is never re-work
                $stage = $line->is_ptc_master ? null : ($position[(int) $line->stage_id] ?? null);
                $quantity > 0
                    ? $flow->issue((int) $line->stock_id, $target, $place, (bool) $line->ptc_virtual, $quantity,
                        $stage, $isRejected, $position[(int) $line->rejected_stage_id] ?? null)
                    : $flow->issueMaterials((int) $line->stock_id, $target);
            } elseif ($quantity > 0) {
                $line->stock_status == Stock::STATUS_PTC_RELEASED
                    ? $flow->release($place, $quantity)
                    : $flow->receive((int) $line->issue_id, $place, $quantity, $isRejected);
            }
        }

        return $flow;
    }

    /**
     * Actual production status of each product stage, derived from the
     * issuances made for that stage and what was received back against them.
     * Closing a PTC does not change any of this.
     *
     * Status: outside (before the PTC's start stage or after its end stage), start
     * (the starting stock of a PTC started from stock, no work issued for it - a
     * raw-material PTC works at its start stage, so it has no such stage), not_started, in_progress (issued,
     * nothing received), partial (some product still outstanding), completed
     * (everything issued for the stage received back).
     */
    public function stageSummary(Stock $ptc, Collection $stages, ?Collection $balances = null): array
    {
        $balances = $balances ?? $this->issuanceBalances($ptc->stock_id);
        $stages = $stages->values();

        $startIndex = $stages->search(fn ($stage) => $stage->head_id == $this->startStageId($ptc));
        $startIndex = $startIndex === false ? 0 : $startIndex;
        $endStageId = $this->endStageId($ptc, $stages);
        $endIndex = $stages->search(fn ($stage) => $stage->head_id == $endStageId);
        $endIndex = $endIndex === false ? $stages->count() - 1 : $endIndex;
        $isClosed = $ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS;

        $summary = [];
        $endedAt = null;
        foreach ($stages as $index => $stage) {
            $stageBalances = $balances->filter(fn ($balance) => $balance['issue_for'] == $stage->head_id);
            $issued = $stageBalances->sum(fn ($balance) => collect($balance['products'])->sum('issued'));
            $received = $stageBalances->sum('produced');
            $outstanding = $stageBalances->sum('outstanding');
            $receivedAny = $stageBalances->contains(fn ($balance) => $balance['received_any']);

            if ($stageBalances->isEmpty()) {
                $status = ($index < $startIndex || $index > $endIndex) ? 'outside'
                    : ($index == $startIndex && $this->firstWorkIndex($ptc, $startIndex, $endIndex) > $startIndex ? 'start' : 'not_started');
            } elseif (! $receivedAny) {
                $status = 'in_progress';
            } elseif ($outstanding > 0) {
                $status = 'partial';
            } else {
                $status = 'completed';
            }

            if ($received > 0) {
                $endedAt = $stage;
            }

            $summary[] = (object) [
                'head_id' => $stage->head_id,
                'name' => $stage->name,
                'status' => $status,
                'issuance_count' => $stageBalances->count(),
                'issued' => $this->round($issued),
                'received' => $this->round($received),
                'outstanding' => $this->round($outstanding),
                'is_current' => ! $isClosed && $ptc->current_stage_id == $stage->head_id,
                'is_end' => $stage->head_id == $endStageId,
            ];
        }

        $endStage = collect($summary)->firstWhere('is_end', true);
        // Moved to the end stage with "Move to Next Stage": finished there without recorded work
        $movedToEnd = $endStage && $endedAt && $endStage->status === 'not_started' && $ptc->current_stage_id == $endStageId;

        return [
            'stages' => $summary,
            'ended_at' => $endedAt,
            'end_stage' => $endStage,
            // The PTC is complete once everything issued for its end stage is received back, or
            // once it was moved to its end stage by hand after some output was received
            'can_complete' => $endStage && ($endStage->status === 'completed' || $movedToEnd),
            // Stages of this PTC without any recorded work
            'unworked' => collect($summary)->where('status', 'not_started')->pluck('name')->values()->all(),
        ];
    }

    /**
     * Product quantity still outstanding on the issuances made for a stage.
     */
    public function outstandingForStage($ptcId, $stageId): float
    {
        return $this->round($this->issuanceBalances($ptcId)
            ->filter(fn ($balance) => $balance['issue_for'] == $stageId)
            ->sum('outstanding'));
    }

    /**
     * Reasons a PTC cannot be closed yet: product still with workers, or PTC stock
     * that has not been transferred or released.
     */
    public function closeBlockers($ptcId): array
    {
        return [
            'outstanding' => $this->issuanceBalances($ptcId)->filter(fn ($balance) => $balance['outstanding'] > 0)->values(),
            'virtual' => $this->virtualStock($ptcId)->filter(fn ($row) => $row->available > self::EPSILON)->values(),
        ];
    }

    /**
     * The stage after the given one (the PTC's current stage when none is given),
     * never beyond the PTC's end stage - at the end stage it stays there.
     *
     * Used for the default "Issue For" of a new issuance, and for the default stage
     * product is received into: work issued for Stage N comes back as Stage N+1.
     * Rejected pieces go back to the stage they were rejected at (re-work).
     */
    public function nextStageId(Stock $ptc, Collection $stages, $fromStageId = null)
    {
        $stages = $stages->values();
        $fromStageId = $fromStageId ?: $ptc->current_stage_id;

        if ((int) $fromStageId === Stock::STAGE_REJECTED) {
            $rejectedAt = collect(app(RejectionRepository::class)->ptcBuckets((int) $ptc->stock_id)[$this->ptcProductTypeId($ptc->stock_id)] ?? [])
                ->filter(fn ($quantity) => $quantity > self::EPSILON)->keys();

            return optional($this->issueStages($ptc, $stages)->last(fn ($stage) => $rejectedAt->contains((int) $stage->head_id)))->head_id
                ?? $ptc->current_stage_id;
        }

        $fromIndex = $stages->search(fn ($stage) => $stage->head_id == $fromStageId);
        if ($fromIndex === false) {
            return $ptc->current_stage_id;
        }
        $endIndex = $stages->search(fn ($stage) => $stage->head_id == $this->endStageId($ptc, $stages));
        $endIndex = $endIndex === false ? $stages->count() - 1 : $endIndex;

        return $fromIndex < $endIndex ? $stages[$fromIndex + 1]->head_id : $stages[$fromIndex]->head_id;
    }

    /**
     * Where the product moved from and to on every record of a PTC (display only),
     * keyed by stock_id: ['from' => [...], 'to' => [...]], each endpoint being
     * ['label', 'kind' (stage|rejected|general|none), 'note'].
     *
     *   Issuance: product stage(s) issued (PTC or general stock) -> stage issued for
     *   Receiving: where its issuance took the product from -> stage(s) received into
     *              PTC stock (materials/components returned -> general stock)
     *   Release:   PTC stock stage -> general stock
     */
    public function movementStages($ptcId): Collection
    {
        $records = Stock::where(function ($query) use ($ptcId) {
            $query->where(function ($q) use ($ptcId) {
                $q->where('stocks.stock_id', $ptcId)->where('stocks.is_ptc_master', 1);
            })->orWhere('stocks.ptc_id', $ptcId);
        })
            ->leftJoin('heads as for_stage', 'for_stage.head_id', '=', 'stocks.issue_for')
            ->leftJoin('heads as cur_stage', 'cur_stage.head_id', '=', 'stocks.current_stage_id')
            ->orderBy('stocks.stock_id')
            ->get(['stocks.stock_id', 'stocks.stock_type', 'stocks.stock_status', 'stocks.is_ptc_master', 'stocks.issue_id',
                'stocks.issue_for', 'stocks.start_from', 'for_stage.name as issue_for_name', 'cur_stage.name as current_stage_name']);

        $items = DB::table('stock_items')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->whereIn('stock_items.stock_id', $records->pluck('stock_id'))
            ->orderBy('stock_items.stock_item_id')
            ->get(['stock_items.stock_id', 'stock_items.stage_id', 'stock_items.material_id',
                'stock_items.component_product_type_id', 'stock_items.ptc_virtual', 'sthead.name as stage_name'])
            ->groupBy('stock_id');

        $endpoint = fn ($label, $kind, $note = null) => ['label' => $label ?? 'N/A', 'kind' => $kind, 'note' => $note];
        $stageEndpoint = fn ($line, $note) => $line->stage_id == Stock::STAGE_REJECTED
            ? $endpoint($line->stage_name ?? 'Rejected', 'rejected', $note)
            : $endpoint($line->stage_name, 'stage', $note);

        $moves = [];
        // Issuances first: receipts show where their issuance took the product from
        foreach ($records->sortBy(fn ($record) => $record->stock_type == 2 || $record->is_ptc_master ? 0 : 1) as $record) {
            $lines = $items->get($record->stock_id, collect());
            $productLines = $lines->filter(fn ($line) => $line->material_id == 0 && ! $line->component_product_type_id);
            $otherLines = $lines->count() > $productLines->count();

            if ($record->stock_status == Stock::STATUS_PTC_RELEASED) {
                $from = $productLines->unique('stage_id')->map(fn ($line) => $stageEndpoint($line, 'PTC stock'))->values()->all();
                $to = [$endpoint('General Stock', 'general', 'Released')];
            } elseif ($record->stock_type == 2 || $record->is_ptc_master) {
                $from = $productLines->unique(fn ($line) => $line->stage_id.'_'.$line->ptc_virtual)
                    ->map(fn ($line) => $stageEndpoint($line, $line->ptc_virtual ? 'PTC stock' : 'General stock'))
                    ->values()->all() ?: ($record->is_ptc_master && $record->start_from === Stock::START_FROM_MATERIALS
                        ? [$endpoint('Raw Materials', 'none', 'Started from raw materials')]
                        : [$endpoint('Materials only', 'none', 'No product issued')]);
                $to = [$endpoint($record->issue_for_name ?? $record->current_stage_name, 'stage', 'Issued for')];
            } else {
                $issuedFrom = $moves[$record->issue_id]['from'] ?? [$endpoint($record->current_stage_name, 'stage')];
                $from = array_map(fn ($point) => array_merge($point, ['note' => 'Issued from']), $issuedFrom);
                $to = $productLines->unique('stage_id')
                    ->map(fn ($line) => $stageEndpoint($line, $line->stage_id == Stock::STAGE_REJECTED ? 'Rejected' : 'Received into PTC stock'))
                    ->values()->all();
                if ($otherLines) {
                    $to[] = $endpoint('General Stock', 'general', 'Materials / components returned');
                }
            }

            $moves[$record->stock_id] = ['from' => $from, 'to' => $to ?: [$endpoint('N/A', 'none')]];
        }

        return collect($moves);
    }

    /**
     * One record of a PTC (the master/initial issuance, an issuance, a receipt or a release)
     * with the worker/contractor it was issued to or received from. Null when the record
     * does not belong to the PTC.
     */
    public function movementRecord($ptcId, $movementId): ?Stock
    {
        return Stock::where('stocks.stock_id', $movementId)
            ->where(function ($query) use ($ptcId) {
                $query->where(function ($q) use ($ptcId) {
                    $q->where('stocks.stock_id', $ptcId)->where('stocks.is_ptc_master', 1);
                })->orWhere('stocks.ptc_id', $ptcId);
            })
            ->leftJoin('employees', function ($join) {
                $join->on('employees.employee_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'employee');
            })
            ->leftJoin('vendors', function ($join) {
                $join->on('vendors.vendor_id', '=', 'stocks.employee_id')
                    ->where('stocks.table_name', 'vendor');
            })
            ->select('stocks.*', 'employees.name as employee_name', 'employees.employee_no', 'employees.phone1 as employee_phone',
                'vendors.fname as vendor_name', 'vendors.vendor_no', 'vendors.phone1 as vendor_phone')
            ->first();
    }

    /**
     * Lines of the given PTC records, grouped by stock_id: product (with its stage),
     * material (with its unit) or component, plus the work done names of receipt lines.
     */
    public function movementItems(array $stockIds): Collection
    {
        $items = DB::table('stock_items')
            ->whereIn('stock_items.stock_id', $stockIds)
            ->leftJoin('materials', 'materials.material_id', '=', 'stock_items.material_id')
            ->leftJoin('heads as uhead', 'uhead.head_id', '=', 'materials.unit_id')
            ->leftJoin('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
            ->leftJoin('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->leftJoin('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->leftJoin('product_types as cpt', 'cpt.product_type_id', '=', 'stock_items.component_product_type_id')
            ->leftJoin('products as cp', 'cp.product_id', '=', 'cpt.product_id')
            ->leftJoin('heads as cshead', 'cshead.head_id', '=', 'cpt.size_id')
            ->orderBy('stock_items.stock_item_id')
            ->select('stock_items.*', 'materials.name as material_name', 'uhead.name as unit_name',
                'products.article_no', 'products.name as product_name', 'shead.name as size_name', 'sthead.name as stage_name',
                'cp.article_no as component_article_no', 'cp.name as component_name', 'cshead.name as component_size')
            ->get();

        // work_logs holds pipe-separated head ids ("0" = none)
        $workIds = $items->flatMap(fn ($item) => explode('|', (string) $item->work_logs))
            ->filter(fn ($workId) => (int) $workId > 0)->unique()->values()->all();
        $workNames = $this->headRepository->getByIds($workIds)->pluck('name', 'head_id');
        foreach ($items as $item) {
            $item->work_names = collect(explode('|', (string) $item->work_logs))
                ->map(fn ($workId) => $workNames[(int) $workId] ?? null)->filter()->implode(', ');
        }

        return $items->groupBy('stock_id');
    }

    // ==================================================
    // ================ Movements =======================
    // ==================================================

    /**
     * Record a PTC issuance. Product lines with source 'ptc' are transferred out of
     * this PTC's virtual stock; every other line is issued from general stock.
     *
     * @param  array  $lines  [product_type_id, material_id, component_id, stage_id, quantity, source]
     */
    public function issue($ptcId, array $header, array $lines, array $pins = [])
    {
        return DB::transaction(function () use ($ptcId, $header, $lines, $pins) {
            $ptc = $this->lockOpenPtc($ptcId);
            // Material lines may not take a material below 0: lock before the first plain read
            $materialIds = array_column($lines, 'material_id');
            $this->stockItemRepository->lockMaterials($materialIds);
            $ptcProductTypeId = $this->ptcProductTypeId($ptcId);
            $lines = $this->normalizeLines($lines, $ptcProductTypeId, $ptc->current_stage_id);
            $lines = $this->componentStageLines($lines, $ptc->order_id);

            if (empty($lines)) {
                throw new PtcStockException('No items to issue.');
            }

            $this->assertVirtualAvailable($ptcId, collect($lines)->where('ptc_virtual', 1));
            $issueFor = $header['issue_for'] ?? $ptc->current_stage_id;
            $this->assertIssueStage($ptc, $issueFor);

            $issueId = $this->stockRepository->storePtcIssuance(array_merge($header, [
                'ptc_id' => $ptcId,
                'order_id' => $ptc->order_id,
                'stock_type' => 2,
                'stock_status' => Stock::STATUS_PTC_IN_PROGRESS,
                'current_stage_id' => $ptc->current_stage_id,
                'issue_for' => $issueFor,
            ]));

            foreach ($lines as $line) {
                $this->stockItemRepository->store([
                    'stock_id' => $issueId,
                    'product_type_id' => $line['product_type_id'],
                    'material_id' => $line['material_id'],
                    'component_product_type_id' => $line['component_id'],
                    'quantity' => $line['quantity'],
                    'stage_id' => $line['stage_id'],
                    'ptc_virtual' => $line['ptc_virtual'],
                    'work_logs' => '0',
                    'work_wages' => '0',
                ]);
            }

            $this->allocateGeneralStock($issueId, $pins);
            $this->assertMaterials($materialIds, $issueId);

            $this->advanceCurrentStage($ptc, $issueFor);

            return $issueId;
        });
    }

    /**
     * Update an issuance that has not been received yet. Lines transferred from
     * PTC stock are re-checked against what is available.
     *
     * @param  array  $quantities  stock_item_id => new quantity
     */
    public function updateIssuance($ptcId, $issuanceId, array $header, array $quantities)
    {
        DB::transaction(function () use ($ptcId, $issuanceId, $header, $quantities) {
            $ptc = $this->lockOpenPtc($ptcId);
            // Material lines may not go below 0: their materials are locked before the first plain read
            $materialIds = StockItem::where('stock_id', $issuanceId)->where('material_id', '>', 0)->lockForUpdate()->pluck('material_id')->all();
            $this->stockItemRepository->lockMaterials($materialIds);

            $issuance = Stock::where('stock_id', $issuanceId)->where('ptc_id', $ptcId)->where('stock_type', 2)->first();
            if (! $issuance) {
                throw new PtcStockException('Issuance record not found for this PTC.');
            }
            if (Stock::where('issue_id', $issuanceId)->where('stock_type', 1)->exists()) {
                throw new PtcStockException('Cannot edit issuance after receiving has occurred.');
            }

            $items = StockItem::where('stock_id', $issuanceId)->get()->keyBy('stock_item_id');
            $available = $this->virtualAvailableMap($ptcId);
            $requested = [];
            foreach ($quantities as $stockItemId => $quantity) {
                $item = $items->get($stockItemId);
                if (! $item || $quantity <= 0 || ! $item->ptc_virtual) {
                    continue;
                }
                $key = $item->product_type_id.'_'.$item->stage_id;
                // The current quantity of this line is already counted as transferred out.
                $available[$key] = ($available[$key] ?? 0) + $item->quantity;
                $requested[$key] = ($requested[$key] ?? 0) + $quantity;
            }
            foreach ($requested as $key => $quantity) {
                if ($quantity > $available[$key] + self::EPSILON) {
                    throw new PtcStockException("Only {$this->round($available[$key])} available in this PTC's stock for that stage.");
                }
            }

            if (isset($header['issue_for'])) {
                $this->assertIssueStage($ptc, $header['issue_for']);
            }

            $issuance->update($header);
            foreach ($quantities as $stockItemId => $quantity) {
                if ($quantity > 0 && $items->has($stockItemId)) {
                    $items->get($stockItemId)->update(['quantity' => $quantity]);
                }
            }
            $this->allocateGeneralStock($issuanceId);
            $this->assertMaterials($materialIds, (int) $issuanceId);

            $this->advanceCurrentStage($ptc, $issuance->issue_for);
        });
    }

    /**
     * Record a receiving against one issuance of a PTC.
     *
     * Finished/semi-finished product received is capped at what is outstanding on the
     * issuance (when the issuance included that product) and enters PTC virtual stock,
     * not general stock. Components returned are capped at what was issued (unused and
     * damaged together); materials are not capped (cut quantities vary). Both go back to
     * general stock: an unused component to the stage it was issued from, a damaged one
     * (line stage = Rejected) to the component's Rejected stage, outside usable stock.
     *
     * @param  array  $lines  [product_type_id, material_id, component_id, stage_id, quantity, work_logs]
     */
    public function receive($ptcId, $issuanceId, array $header, array $lines)
    {
        return DB::transaction(function () use ($ptcId, $issuanceId, $header, $lines) {
            $ptc = $this->lockOpenPtc($ptcId);

            $balance = $this->issuanceBalances($ptcId)->get($issuanceId);
            if (! $balance) {
                throw new PtcStockException('Issuance record not found for this PTC.');
            }

            $ptcProductTypeId = $this->ptcProductTypeId($ptcId);
            $receiveStageId = $balance['issue_for'] ?: $ptc->current_stage_id;
            $lines = $this->normalizeLines($lines, $ptcProductTypeId, $receiveStageId);
            if (empty($lines)) {
                throw new PtcStockException('No items to receive.');
            }

            $this->assertReceivable($balance, $lines);
            $this->assertReceiveStage($ptcId, $lines);

            // Components go back to the stage they were issued at, so general
            // component stock nets out on the same row.
            $componentStages = StockItem::where('stock_id', $issuanceId)
                ->where('component_product_type_id', '>', 0)
                ->pluck('stage_id', 'component_product_type_id');

            $receiveId = $this->stockRepository->storePtcReceiving(array_merge($header, [
                'issue_id' => $issuanceId,
                'ptc_id' => $ptcId,
                'order_id' => $ptc->order_id,
                'stock_type' => 1,
                'stock_status' => Stock::STATUS_COMPLETELY_RECEIVED,
                'current_stage_id' => $receiveStageId,
            ]));

            foreach ($lines as $line) {
                $isProduct = $line['material_id'] == 0 && ! $line['component_id'];
                $workLog = $line['work_logs'] ?: '0';
                $wages = '0';
                if ($workLog !== '0') {
                    $wages = $this->productCostRepository->wages($line['product_type_id'], $workLog, $header['employee_id'], $header['table_name']) ?: '0';
                }

                $stageId = $line['component_id'] ? $this->componentReturnStage($line, $componentStages) : $line['stage_id'];
                $this->stockItemRepository->store([
                    'stock_id' => $receiveId,
                    'product_type_id' => $line['product_type_id'],
                    'material_id' => $line['material_id'],
                    'component_product_type_id' => $line['component_id'],
                    'quantity' => $line['quantity'],
                    'stage_id' => $stageId,
                    // Rejected / damaged pieces: rejected at the stage this issuance was worked for
                    'rejected_stage_id' => (int) $stageId === Stock::STAGE_REJECTED ? $receiveStageId : null,
                    'ptc_virtual' => $isProduct ? 1 : 0,
                    'work_logs' => $workLog,
                    'work_wages' => $wages,
                ]);
            }

            return $receiveId;
        });
    }

    /**
     * Release PTC virtual stock to general stock. Creates one stock-in record whose
     * items are counted by the general stock queries exactly once. Allowed on a
     * closed PTC as well, so remaining stock is never stranded.
     *
     * @param  array  $lines  [product_type_id, stage_id, quantity]
     */
    public function release($ptcId, array $lines, $stockDate, $description = null)
    {
        return DB::transaction(function () use ($ptcId, $lines, $stockDate, $description) {
            $ptc = Stock::where('stock_id', $ptcId)->where('is_ptc_master', 1)->lockForUpdate()->first();
            if (! $ptc) {
                throw new PtcStockException('PTC not found.');
            }

            $lines = collect($lines)
                ->filter(fn ($line) => (float) ($line['quantity'] ?? 0) > 0)
                ->map(fn ($line) => [
                    'product_type_id' => (int) $line['product_type_id'],
                    'stage_id' => (int) $line['stage_id'],
                    'quantity' => (float) $line['quantity'],
                ])
                ->values();
            if ($lines->isEmpty()) {
                throw new PtcStockException('Enter a quantity to release.');
            }

            $this->assertVirtualAvailable($ptcId, $lines);

            $releaseId = $this->stockRepository->store([
                'stock_no' => $this->releaseRefNo($ptc),
                'ptc_id' => $ptcId,
                'order_id' => $ptc->order_id,
                'table_name' => Stock::TABLE_PTC_RELEASE,
                'employee_id' => 0,
                'stock_type' => 1,
                'stock_date' => $stockDate,
                'stock_status' => Stock::STATUS_PTC_RELEASED,
                'current_stage_id' => $ptc->current_stage_id,
                'description' => $description,
            ]);

            // Rejection stock keeps the stage it was rejected at: one line per rejected-at stage
            $rejectionRepository = app(RejectionRepository::class);
            $ptcRejection = $rejectionRepository->ptcBuckets((int) $ptcId);
            foreach ($lines as $line) {
                $parts = (int) $line['stage_id'] === Stock::STAGE_REJECTED
                    ? $rejectionRepository->split($ptcRejection[$line['product_type_id']] ?? [], $line['quantity'])
                    : [null => $line['quantity']];
                foreach ($parts as $origin => $quantity) {
                    $this->stockItemRepository->store([
                        'stock_id' => $releaseId,
                        'product_type_id' => $line['product_type_id'],
                        'material_id' => 0,
                        'component_product_type_id' => null,
                        'quantity' => $quantity,
                        'stage_id' => $line['stage_id'],
                        'rejected_stage_id' => $origin ?: null,
                        'ptc_virtual' => 0,
                        'work_logs' => '0',
                        'work_wages' => '0',
                    ]);
                }
            }

            return $releaseId;
        });
    }

    /**
     * Finish a PTC. The outcome follows the facts: Completed when its end stage has
     * been fully received or the PTC was moved there by hand (stageSummary can_complete),
     * otherwise Closed early (production stopped before the end stage). Only the PTC status changes - stages keep their actual status and no
     * stock movement is created. Blocked while product is still with workers or PTC
     * stock has not been transferred/released.
     *
     * @param  bool  $early  the user chose Close Early although the PTC is at its end stage
     *                       (only while some of its stages have no recorded work)
     * @return int the resulting status (STATUS_PTC_COMPLETED or STATUS_PTC_CLOSED)
     */
    public function finish($ptcId, bool $early = false): int
    {
        return DB::transaction(function () use ($ptcId, $early) {
            $ptc = $this->lockOpenPtc($ptcId);

            $blockers = $this->closeBlockers($ptcId);
            if ($blockers['outstanding']->isNotEmpty()) {
                $refs = $blockers['outstanding']->map(fn ($b) => 'I'.$b['seq_no'].' ('.$b['outstanding'].')')->implode(', ');
                throw new PtcStockException("Cannot finish - product is still outstanding on issuance {$refs}. Receive it back first (use the Rejected stage for damaged or lost pieces).");
            }
            if ($blockers['virtual']->isNotEmpty()) {
                $rows = $blockers['virtual']->map(fn ($row) => $row->available.' at '.($row->stage_name ?? 'N/A'))->implode(', ');
                throw new PtcStockException("Cannot finish - PTC stock remains ({$rows}). Transfer it to a stage or release it to general stock first.");
            }

            $summary = $this->stageSummary($ptc, $this->productStages($ptcId));
            $closeEarly = ! $summary['can_complete'] || ($early && $summary['unworked']);
            $status = ! $closeEarly ? Stock::STATUS_PTC_COMPLETED : Stock::STATUS_PTC_CLOSED;

            $ptc->update(['stock_status' => $status, 'next_stage_id' => null]);

            return $status;
        });
    }

    // ==================================================
    // ================ Helpers =========================
    // ==================================================

    /**
     * Lock the PTC master row for the rest of the transaction so concurrent
     * issue/receive/release requests are validated one after another.
     */
    private function lockOpenPtc($ptcId): Stock
    {
        $ptc = Stock::where('stock_id', $ptcId)->where('is_ptc_master', 1)->lockForUpdate()->first();
        if (! $ptc) {
            throw new PtcStockException('PTC not found.');
        }
        if ($ptc->stock_status != Stock::STATUS_PTC_IN_PROGRESS) {
            throw new PtcStockException('This PTC is already completed/closed.');
        }

        return $ptc;
    }

    private function ptcProductTypeId($ptcId)
    {
        return DB::table('stock_items')
            ->where('stock_id', $ptcId)
            ->where('product_type_id', '>', 0)
            ->orderBy('stock_item_id')
            ->value('product_type_id');
    }

    /**
     * Drop empty lines and fill defaults the forms leave blank: the PTC's product type,
     * the given stage, and NULL (not 0) for "no component" - general stock queries
     * rely on component_product_type_id IS NULL for product lines.
     */
    private function normalizeLines(array $lines, $ptcProductTypeId, $defaultStageId): array
    {
        $normalized = [];
        foreach ($lines as $line) {
            $quantity = (float) ($line['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $materialId = (int) ($line['material_id'] ?? 0);
            $componentId = (int) ($line['component_id'] ?? 0) ?: null;
            $productTypeId = (int) ($line['product_type_id'] ?? 0) ?: $ptcProductTypeId;
            $stageId = (int) ($line['stage_id'] ?? 0) ?: $defaultStageId;
            $isProduct = $materialId === 0 && ! $componentId;

            $normalized[] = [
                'product_type_id' => $productTypeId,
                'material_id' => $materialId,
                'component_id' => $componentId,
                'stage_id' => $stageId,
                'quantity' => $quantity,
                'work_logs' => (string) ($line['work_logs'] ?? '0'),
                'ptc_virtual' => ($isProduct && ($line['source'] ?? 'general') === 'ptc') ? 1 : 0,
            ];
        }

        return $normalized;
    }

    /**
     * Products issued from general stock are taken from the PTC order's batches, then free stock.
     *
     * @param  array  $pins  "{product_type_id}_{stage_id}" => [batch_id => quantity] entered on the form
     */
    /**
     * Component lines are taken from the component's own stages (where its stock is), not the
     * PTC product's stage: each is replaced by one line per component stage it draws from.
     *
     * @throws PtcStockException when the component stock this order may use falls short
     */
    private function componentStageLines(array $lines, $orderId): array
    {
        $result = [];
        foreach ($lines as $line) {
            if (! $line['component_id']) {
                $result[] = $line;

                continue;
            }
            try {
                $split = $this->stockBatchRepository->componentStageSplit($line['component_id'], $line['quantity'], $orderId);
            } catch (StockBatchException $e) {
                throw new PtcStockException($e->getMessage());
            }
            foreach ($split as $stageId => $quantity) {
                $result[] = array_merge($line, ['stage_id' => $stageId, 'quantity' => $quantity]);
            }
        }

        return $result;
    }

    /** @throws PtcStockException when a material would go below 0 */
    private function assertMaterials(array $materialIds, int $stockId): void
    {
        try {
            $this->stockItemRepository->assertMaterialsAvailable($materialIds, [$stockId]);
        } catch (StockBatchException $e) {
            throw new PtcStockException($e->getMessage());
        }
    }

    private function allocateGeneralStock($stockId, array $pins = []): void
    {
        try {
            $this->stockBatchRepository->allocateRecord($stockId, $pins);
        } catch (StockBatchException $e) {
            throw new PtcStockException($e->getMessage());
        }
    }

    private function assertVirtualAvailable($ptcId, Collection $lines): void
    {
        if ($lines->isEmpty()) {
            return;
        }

        $available = $this->virtualAvailableMap($ptcId);
        $requested = $lines->groupBy(fn ($line) => $line['product_type_id'].'_'.$line['stage_id'])
            ->map(fn ($group) => $group->sum('quantity'));

        foreach ($requested as $key => $quantity) {
            $have = $available[$key] ?? 0;
            if ($quantity > $have + self::EPSILON) {
                $stageName = DB::table('heads')->where('head_id', explode('_', $key)[1])->value('name') ?? 'N/A';
                throw new PtcStockException("Only {$this->round($have)} available in this PTC's stock at {$stageName}; {$this->round($quantity)} requested.");
            }
        }
    }

    /**
     * An issuance may only be made for one of the PTC's own stages (start..end).
     */
    private function assertIssueStage(Stock $ptc, $issueFor): void
    {
        $issueStages = $this->issueStages($ptc, $this->productStages($ptc->stock_id));
        if ($issueStages->isNotEmpty() && ! $issueStages->contains(fn ($stage) => $stage->head_id == $issueFor)) {
            throw new PtcStockException("Issue For must be one of this PTC's stages ({$issueStages->first()->name} to {$issueStages->last()->name}).");
        }
    }

    /**
     * Move the PTC's current stage forward to a later stage an issuance was made
     * for. Never moves backwards (re-work at an earlier stage keeps the pointer).
     */
    private function advanceCurrentStage(Stock $ptc, $issueFor): void
    {
        $stages = $this->productStages($ptc->stock_id);
        $stageIds = $stages->pluck('head_id')->map(fn ($id) => (int) $id)->values();
        $currentIndex = $stageIds->search((int) $ptc->current_stage_id);
        $targetIndex = $stageIds->search((int) $issueFor);
        if ($targetIndex === false || ($currentIndex !== false && $targetIndex <= $currentIndex)) {
            return;
        }

        $endIndex = $stageIds->search((int) $this->endStageId($ptc, $stages));
        $endIndex = $endIndex === false ? $stageIds->count() - 1 : $endIndex;

        $ptc->update([
            'current_stage_id' => $stageIds[$targetIndex],
            'next_stage_id' => $targetIndex < $endIndex ? $stageIds[$targetIndex + 1] : null,
        ]);
    }

    /**
     * Product is received into one of the product's own stages or Rejected. The form
     * defaults to the stage after the one issued for; any product stage is allowed
     * for manual flows.
     */
    private function assertReceiveStage($ptcId, array $lines): void
    {
        $allowed = $this->productStages($ptcId)->pluck('head_id')->map(fn ($id) => (int) $id)->push(Stock::STAGE_REJECTED);
        foreach ($lines as $line) {
            $isProduct = $line['material_id'] == 0 && ! $line['component_id'];
            if ($isProduct && $allowed->count() > 1 && ! $allowed->contains((int) $line['stage_id'])) {
                throw new PtcStockException("Product can only be received into one of this product's stages or Rejected.");
            }
        }
    }

    private function assertReceivable(array $balance, array $lines): void
    {
        $products = [];
        $components = [];
        foreach ($lines as $line) {
            if ($line['component_id']) {
                $components[$line['component_id']] = ($components[$line['component_id']] ?? 0) + $line['quantity'];
            } elseif ($line['material_id'] > 0) {
                if (! isset($balance['materials'][$line['material_id']])) {
                    throw new PtcStockException('A material that was not issued on this issuance cannot be received against it.');
                }
            } else {
                $products[$line['product_type_id']] = ($products[$line['product_type_id']] ?? 0) + $line['quantity'];
            }
        }

        foreach ($products as $productTypeId => $quantity) {
            $issued = $balance['products'][$productTypeId]['issued'] ?? 0;
            if ($issued > 0) {
                $outstanding = $balance['products'][$productTypeId]['outstanding'];
                if ($quantity > $outstanding + self::EPSILON) {
                    throw new PtcStockException("Cannot receive {$this->round($quantity)} pieces - only {$outstanding} outstanding on issuance I{$balance['seq_no']}.");
                }
            } elseif ($balance['has_products']) {
                throw new PtcStockException('A product that was not issued on this issuance cannot be received against it.');
            }
            // Material-only issuance: the product is new output, not a return.
        }

        foreach ($components as $componentId => $quantity) {
            $returnable = $balance['components'][$componentId]['returnable'] ?? 0;
            if ($quantity > $returnable + self::EPSILON) {
                throw new PtcStockException("Cannot return {$this->round($quantity)} of a component - only {$returnable} left on issuance I{$balance['seq_no']}.");
            }
        }
    }

    /**
     * Stage a returned component is booked into: Rejected when returned damaged, otherwise
     * back to the stage it was issued from, so general component stock nets out on that row.
     */
    private function componentReturnStage(array $line, Collection $componentStages): int
    {
        if ((int) $line['stage_id'] === Stock::STAGE_REJECTED) {
            return Stock::STAGE_REJECTED;
        }

        return (int) ($componentStages[$line['component_id']] ?? $line['stage_id']);
    }

    /**
     * Release number {ptcNo}-REL{n}; stock_no is unique table-wide.
     */
    private function releaseRefNo(Stock $ptc): string
    {
        $seq = Stock::where('ptc_id', $ptc->stock_id)->where('stock_status', Stock::STATUS_PTC_RELEASED)->count() + 1;
        do {
            $releaseNo = $ptc->stock_no.'-REL'.$seq++;
        } while (Stock::where('stock_no', $releaseNo)->exists());

        return $releaseNo;
    }

    private function round($value): float
    {
        return round((float) $value, 4);
    }
}
