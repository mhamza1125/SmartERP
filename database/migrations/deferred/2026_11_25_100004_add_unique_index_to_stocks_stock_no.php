<?php

use App\Support\UniqueIndexGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F-16 / D7: UNIQUE(stocks.stock_no). Stock document numbers (decision 2026-10-14: unique table-wide).
 *
 * DEFERRED (2026-12-07): kept out of database/migrations so a plain `php artisan migrate` does not stop
 * here. It always stopped on the 10 legacy duplicates, and when it was the last migration that was
 * harmless; newer migrations come after it, so it blocked them. It must not run before question Q20
 * is answered: delivery ("49|50"), delivery return ("RET-...") and issuance receipt ("R{n}") numbers
 * repeat by design and would fail once the index exists. Then correct the duplicates
 * (docs/DATA_FIXES.md F) and run it on purpose:
 *   php artisan migrate --path=database/migrations/deferred/2026_11_25_100004_add_unique_index_to_stocks_stock_no.php
 * Checks for duplicates first and stops with a message listing them; never changes rows (D8).
 * SQL: ALTER TABLE `stocks` ADD UNIQUE `stocks_stock_no_unique` (`stock_no`)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (UniqueIndexGuard::hasUniqueIndex('stocks', 'stock_no')) {
            return; // already unique (e.g. an older index under another name)
        }
        UniqueIndexGuard::assertNoDuplicates('stocks', 'stock_no');

        Schema::table('stocks', function (Blueprint $table) {
            $table->unique('stock_no', 'stocks_stock_no_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('stocks', 'stocks_stock_no_unique')) {
            Schema::table('stocks', function (Blueprint $table) {
                $table->dropUnique('stocks_stock_no_unique');
            });
        }
    }
};
