<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Factories\HasFactory;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;

class SubCategory extends Model
{
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'sub_category_name',
        'category_id',
        'description',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    } 
}
