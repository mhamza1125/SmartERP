<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Carbon\Carbon;

class Purchase extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'purchase_id';

    protected $fillable = [
        'purchase_no',
        'purchase_type',
        'order_id',
        'vendor_id',
        'description',
        'purchase_date',
        'require_date',
        'created_by',
        'updated_at',
    ];
}
