<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Concerns\BelongsToStore;

class Supplier extends Model
{
    use BelongsToStore;

   protected $fillable = [
    'supplier_name',
    'location',
    'address',
    'contacts',
    'tax_ID',
   ];

   public function drugBatches(): HasMany
{
    return $this->hasMany(DrugBatch::class);
}
}


