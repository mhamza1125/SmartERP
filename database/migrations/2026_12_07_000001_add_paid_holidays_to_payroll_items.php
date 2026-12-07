<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paid company holidays per payroll line (HR / Payroll > Work Holidays): the holiday days of the
 * payroll's month, paid like worked days. Lines saved before this get 0, so their salary does not
 * change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payroll_items', 'paid_holidays')) {
            Schema::table('payroll_items', function (Blueprint $table) {
                $table->decimal('paid_holidays', 5, 2)->default(0)->after('paid_leaves');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payroll_items', 'paid_holidays')) {
            Schema::table('payroll_items', function (Blueprint $table) {
                $table->dropColumn('paid_holidays');
            });
        }
    }
};
