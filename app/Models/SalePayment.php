<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalePayment extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'sale_id',
        'payment_method',
        'amount',
        'reference',
        'notes',
    ];

    protected $casts = [
        'payment_method' => PaymentMethod::class,
        'amount' => 'decimal:2',
    ];



    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}