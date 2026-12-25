<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;

class Category extends Model
{
    use BelongsToStore;

     protected $fillable = [
        'category_name',
        'description',
    ];
}
