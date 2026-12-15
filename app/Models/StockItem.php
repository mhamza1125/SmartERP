<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockItem extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'stock_item_id';

    protected $fillable = [
        'stock_id',
        'product_type_id',
        'material_id',
        'quantity',
        'stage_id',
        'rejected_stage_id', // Rejection lines: the work stage the pieces were rejected at
        'component_product_type_id',
        'ptc_virtual',
        'order_id',
        'work_logs',
        'work_wages',
        'created_by',
        'updated_at',
    ];

    /**
     * "No component" is NULL, never 0: general product stock selects product lines with
     * component_product_type_id IS NULL, so a 0 hides the line from /stock (F-13).
     */
    public function setComponentProductTypeIdAttribute($value): void
    {
        $this->attributes['component_product_type_id'] = empty($value) ? null : (int) $value;
    }

    /**
     * Lines a worker earns wages on: a work log was picked ("0" / empty = None) and a rate was
     * found (work_wages "0" / empty = none). Every wages page, ledger and balance uses this, so
     * a receiving saved with work log None never shows or counts wages.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query  joined to stock_items
     */
    public static function whereEarnsWages($query)
    {
        return $query->whereNotIn('stock_items.work_logs', ['0', ''])
            ->whereNotNull('stock_items.work_wages')
            ->whereNotIn('stock_items.work_wages', ['0', '']);
    }
}
