<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-18 (owner request): packing list pieces (per carton and total delivered) hold up to
 * 2 decimal places, like the delivered quantities they come from. Whole numbers are kept exactly.
 * Carton and pallet numbers stay whole. DB::statement because doctrine/dbal is not installed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE `packing_carton_items`
            MODIFY `pcs_each_carton` DECIMAL(15,2) NOT NULL,
            MODIFY `total_pcs` DECIMAL(15,2) NOT NULL');
    }

    /** Going back rounds any pieces saved with decimals. */
    public function down(): void
    {
        DB::statement('ALTER TABLE `packing_carton_items`
            MODIFY `pcs_each_carton` INT NOT NULL,
            MODIFY `total_pcs` INT NOT NULL');
    }
};
