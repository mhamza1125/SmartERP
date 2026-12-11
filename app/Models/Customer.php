<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'customer_id';

    protected $fillable = [
        'customer_no',
        'fname',
        'lname',
        'email',
        'phone',
        'fax',
        'country_id',
        'currency_id',
        'address',
        'port_no',
        'description',
        'created_by',
        'updated_at',
    ];
}
