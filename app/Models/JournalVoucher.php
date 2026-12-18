<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Header of a journal voucher; its lines are transactions rows (App\Repositories\JournalVoucherRepository). */
class JournalVoucher extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    protected $primaryKey = 'journal_voucher_id';

    protected $fillable = [
        'jv_no',
        'voucher_date',
        'total',
        'description',
        'created_by',
        'updated_at',
    ];
}
