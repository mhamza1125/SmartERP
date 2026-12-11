<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Salary extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'salary_id';

    protected $fillable = [
        'employee_id',
        'amount',
        'status',
        'created_by',
        'updated_at',
    ];
}
