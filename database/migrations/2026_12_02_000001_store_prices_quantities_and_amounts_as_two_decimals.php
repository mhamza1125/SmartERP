<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-02 (owner request): prices, quantities and amounts hold up to 2 decimal places.
 * These columns were DOUBLE (inexact sums, shown as "10" instead of "10.00"), DECIMAL(15,3)
 * or BIGINT (salaries); they become DECIMAL(15,2).
 *
 * Left as they are on purpose:
 *  - stock_items.work_wages: a "|"-separated list of wage rates (one per work), may be ''
 *  - product_materials.quantity, igroup_items.quantity: per-piece ratios (e.g. 1/12 box per piece)
 *    that are multiplied up and rounded up (CEIL); 2 decimals would miscount boxes
 *  - packing carton / pallet numbers and pieces, attendance minutes: whole numbers by nature
 *  - transactions, assets, payroll, freight, weights: already DECIMAL(x,2)
 *
 * Stops (changes nothing) if any value has more than 2 decimals, so
 * no stored value is ever rounded by this migration. DB::statement because doctrine/dbal is not
 * installed (Laravel 10's ->change() needs it).
 */
return new class extends Migration
{
    /** table => [column => [new definition, old definition]] */
    private const COLUMNS = [
        'delivery_boxes' => ['totalQty' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'employees' => ['salary' => ['DECIMAL(15,2) NULL DEFAULT 0.00', 'DOUBLE NULL DEFAULT 0']],
        'materials' => ['cprice' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'material_price_logs' => ['price' => ['DECIMAL(15,2) NOT NULL DEFAULT 0.00', 'DECIMAL(15,3) NOT NULL DEFAULT 0.000']],
        'mprocess' => ['before_qty' => ['DECIMAL(15,2) NOT NULL', 'DOUBLE NOT NULL']],
        'order_items' => [
            'quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'price' => ['DECIMAL(15,2) UNSIGNED NULL DEFAULT NULL', 'DOUBLE UNSIGNED NULL DEFAULT NULL'],
            'price2' => ['DECIMAL(15,2) UNSIGNED NULL DEFAULT NULL', 'DOUBLE UNSIGNED NULL DEFAULT NULL'],
            'total' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
        ],
        'party_prices' => ['price' => ['DECIMAL(15,2) NOT NULL DEFAULT 0.00', 'DECIMAL(15,3) NOT NULL DEFAULT 0.000']],
        'party_price_logs' => [
            'old_price' => ['DECIMAL(15,2) NULL DEFAULT NULL', 'DECIMAL(15,3) NULL DEFAULT NULL'],
            'price' => ['DECIMAL(15,2) NULL DEFAULT NULL', 'DECIMAL(15,3) NULL DEFAULT NULL'],
        ],
        'product_costs' => ['amount' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'product_cost_logs' => [
            'old_amount' => ['DECIMAL(15,2) NULL DEFAULT NULL', 'DOUBLE NULL DEFAULT NULL'],
            'amount' => ['DECIMAL(15,2) NULL DEFAULT NULL', 'DOUBLE NULL DEFAULT NULL'],
        ],
        'purchase_items' => [
            'quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'price' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'total' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
        ],
        'receive_materials' => [
            'quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'pending_qty' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'approved_qty' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
            'rejected_qty' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL'],
        ],
        'return_materials' => ['quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'salaries' => ['amount' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'BIGINT(20) UNSIGNED NOT NULL']],
        'stock_batch_transfers' => ['quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'stock_items' => ['quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
        'stock_item_batches' => ['quantity' => ['DECIMAL(15,2) UNSIGNED NOT NULL', 'DOUBLE UNSIGNED NOT NULL']],
    ];

    public function up(): void
    {
        $this->assertNothingIsRounded();
        $this->alter(0);
    }

    public function down(): void
    {
        $this->alter(1);
    }

    private function alter(int $which): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $parts = [];
            foreach ($columns as $column => $definitions) {
                if (Schema::hasColumn($table, $column)) {
                    $parts[] = "MODIFY `{$column}` {$definitions[$which]}";
                }
            }
            if ($parts) {
                DB::statement("ALTER TABLE `{$table}` ".implode(', ', $parts));
            }
        }
    }

    private function assertNothingIsRounded(): void
    {
        $problems = [];
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (array_keys($columns) as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                $moreThanTwo = DB::table($table)->whereNotNull($column)
                    ->whereRaw("ABS(`{$column}` - ROUND(`{$column}`, 2)) > 0.0000001")->count();
                if ($moreThanTwo) {
                    $problems[] = "{$table}.{$column}: {$moreThanTwo} value(s) with more than 2 decimals";
                }
            }
        }
        if ($problems) {
            throw new \RuntimeException("Nothing was changed. These values would be rounded or lost by DECIMAL(15,2); correct them first:\n- ".implode("\n- ", $problems));
        }
    }
};
