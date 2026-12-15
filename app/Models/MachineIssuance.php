<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * Machine material issuance: a stocks row with stock_type 2 and stock_status
 * Stock::STATUS_MACHINE_MATERIAL. The MachineIssuancePolicy target (machine_issuances_*);
 * documents are still written as Stock (StockController / StockRepository).
 */
class MachineIssuance extends Stock
{
    protected $table = 'stocks';

    protected static function booted(): void
    {
        static::addGlobalScope('machineIssuance', fn (Builder $query) => $query->where('stocks.stock_status', Stock::STATUS_MACHINE_MATERIAL));
    }
}
