<?php

namespace App\Services\Sales;

use App\Models\DrugBatch;
use Illuminate\Support\Collection;

class SaleBatchPreparationService
{
    public function __construct(private readonly SaleMoney $money) {}

    public function prepare(Collection $items): Collection
    {
        $batchIds = $items->pluck('drug_batch_id')->map(fn ($id): int => (int) $id)->sort()->values();
        $batches = DrugBatch::query()->with('drug')->whereIn('id', $batchIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $prepared = collect();

        foreach ($items as $index => $item) {
            $batchId = (int) $item['drug_batch_id'];
            $batch = $batches->get($batchId);
            if ($batch === null) {
                $this->money->fail("items.{$index}.drug_batch_id", "Drug batch {$batchId} was not found.");
            }
            $this->validateBatch($batch);
            $quantity = (int) $item['quantity'];
            if ($quantity > (int) $batch->quantity_available) {
                $this->money->fail("items.{$index}.quantity", sprintf('Insufficient stock for batch %s. Available: %d.', $batch->batch_number, $batch->quantity_available));
            }
            $unitPriceCents = $this->money->toCents($batch->selling_price, "items.{$index}.unit_price");
            if ($unitPriceCents > 0 && $quantity > intdiv(SaleMoney::MAX_CENTS, $unitPriceCents)) {
                $this->money->fail("items.{$index}.quantity", 'The item subtotal exceeds the maximum supported amount.');
            }
            $subtotalCents = $unitPriceCents * $quantity;
            $prepared->push([
                'drug_id' => $batch->drug_id, 'drug_batch_id' => $batch->id, 'quantity' => $quantity,
                'unit_price' => $this->money->toDecimal($unitPriceCents), 'discount' => '0.00', 'tax' => '0.00',
                'subtotal' => $this->money->toDecimal($subtotalCents), 'total' => $this->money->toDecimal($subtotalCents),
                'subtotal_cents' => $subtotalCents, 'drug_code_snapshot' => $batch->drug->drug_code,
                'drug_name_snapshot' => $batch->drug->drug_name, 'batch_number_snapshot' => $batch->batch_number,
                'expiry_date_snapshot' => $batch->expiry_date?->toDateString(), 'batch' => $batch,
            ]);
        }

        return $prepared;
    }

    private function validateBatch(DrugBatch $batch): void
    {
        if (! $batch->relationLoaded('drug') || $batch->drug === null) {
            $this->money->fail('items', 'The drug associated with this batch could not be found.');
        }
        if ($batch->isExpired()) {
            $this->money->fail('items', "Batch {$batch->batch_number} is expired or has no expiry date.");
        }
        if (! $batch->hasAvailableStock()) {
            $this->money->fail('items', "Batch {$batch->batch_number} has no available stock.");
        }
        if (! $batch->drug->is_active) {
            $this->money->fail('items', "The drug associated with batch {$batch->batch_number} is inactive.");
        }
    }
}
