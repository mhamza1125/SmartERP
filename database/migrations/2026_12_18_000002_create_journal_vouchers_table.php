<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal vouchers with two or more lines, total debit = total credit (2026-12-18).
 *
 * journal_vouchers holds the document; each of its lines is one transactions row
 * (transaction_type generalVoucher), so party ledgers, the Expense page and vendor payments
 * against a voucher keep reading one table. jv_debit / jv_credit are the line's own side in PKR.
 * Existing one-line vouchers have no header and are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_vouchers', function (Blueprint $table) {
            $table->bigIncrements('journal_voucher_id');
            $table->string('jv_no', 30)->unique();
            $table->date('voucher_date');
            $table->decimal('total', 15, 2);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('journal_voucher_id')->nullable()->index();
            $table->decimal('jv_debit', 15, 2)->nullable();
            $table->decimal('jv_credit', 15, 2)->nullable();
        });
    }

    /** Refused while vouchers exist: their lines would be left as unbalanced single entries. */
    public function down(): void
    {
        if (Schema::hasTable('journal_vouchers') && DB::table('journal_vouchers')->exists()) {
            throw new RuntimeException('Journal vouchers exist; delete them before rolling this migration back.');
        }
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['journal_voucher_id']);
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['journal_voucher_id', 'jv_debit', 'jv_credit']);
        });
        Schema::dropIfExists('journal_vouchers');
    }
};
