<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use Concerns\LogsChanges; // Activity Log (Settings > Activity Log)

    use HasFactory;

    protected $primaryKey = 'category_id';

    protected $fillable = [
        'name',
        'created_by',
        'updated_at',
    ];
}
