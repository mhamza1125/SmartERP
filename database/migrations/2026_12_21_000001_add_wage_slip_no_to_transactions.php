<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-21 (owner request): every wage payment (transaction_type "wages") has its own slip number,
 * WS-{YYMM}-{NNN}. Existing wage payments get theirs from `php artisan wages:number-slips`.
 * The second index serves the Paid Wages page (one type, newest first, a page at a time).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('wage_slip_no', 30)->nullable()->unique()->after('transaction_type');
            $table->index(['transaction_type', 'transaction_date'], 'transactions_type_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_type_date_index');
            $table->dropUnique(['wage_slip_no']);
            $table->dropColumn('wage_slip_no');
        });
    }
};
