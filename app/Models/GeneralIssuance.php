<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * General issuance and its returns: stocks rows with stock_status Stock::STATUS_GENERAL_ISSUANCE.
 * The GeneralIssuancePolicy target (general_issuances_*); documents are written as Stock
 * through GeneralIssuanceRepository.
 */
class GeneralIssuance extends Stock
{
    protected $table = 'stocks';

    protected static function booted(): void
    {
        static::addGlobalScope('generalIssuance', fn (Builder $query) => $query->where('stocks.stock_status', Stock::STATUS_GENERAL_ISSUANCE));
    }
}
