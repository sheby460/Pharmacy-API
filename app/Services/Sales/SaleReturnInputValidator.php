<?php

namespace App\Services\Sales;

use Illuminate\Support\Facades\Validator;

class SaleReturnInputValidator
{
    public function validate(array $data): array
    {
        $validated = Validator::make($data, [
            'sale_id' => ['required', 'integer', 'min:1', 'exists:sales,id'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'refund_method' => ['required', 'string', 'in:CASH,MOBILE_MONEY,CARD'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.disposition' => ['required', 'string', 'in:QUARANTINE,RESTOCK'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $validated['refund_method'] = strtoupper(trim($validated['refund_method']));
        foreach ($validated['items'] as &$item) {
            $item['disposition'] = strtoupper(trim($item['disposition']));
        }
        unset($item);

        return $validated;
    }
}
