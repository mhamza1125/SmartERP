<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Receive extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'receive_id';

    protected $fillable = [
        'receive_no',
        'purchase_id',
        'receive_date',
        'receive_status',
        'description',
        'created_by',
        'updated_at',
    ];
}
