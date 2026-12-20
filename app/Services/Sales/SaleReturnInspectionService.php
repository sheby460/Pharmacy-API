<?php

namespace App\Services\Sales;

use App\Models\DrugBatch;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleReturnInspectionService
{
    public function approve(int $saleReturnId, int $itemId, User $user, ?string $notes = null): SaleReturnItem
    {
        return DB::transaction(function () use ($saleReturnId, $itemId, $user, $notes): SaleReturnItem {
            $return = SaleReturn::query()->whereKey($saleReturnId)->lockForUpdate()->firstOrFail();
            if ($return->status !== 'COMPLETED') {
                throw ValidationException::withMessages(['sale_return' => 'Only completed returns can be inspected.']);
            }

            $item = $return->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($item->inspection_status !== 'PENDING') {
                throw ValidationException::withMessages(['inspection' => 'This item has already been inspected.']);
            }
            if ($item->disposition !== 'QUARANTINE') {
                throw ValidationException::withMessages(['disposition' => 'Only quarantined items can be approved for restocking.']);
            }

            $batch = DrugBatch::query()->whereKey($item->drug_batch_id)->lockForUpdate()->firstOrFail();
            if ($batch->drug_id !== $item->drug_id) {
                throw ValidationException::withMessages(['batch' => 'The returned item does not match its original batch.']);
            }
            if ($batch->isExpired()) {
                throw ValidationException::withMessages(['batch' => 'Expired or undated batches cannot be returned to sellable stock.']);
            }

            $item->update([
                'disposition' => 'RESTOCK',
                'inspection_status' => 'APPROVED',
                'inspected_by' => $user->id,
                'inspected_at' => now(),
                'inspection_notes' => $notes,
            ]);

            return $item->fresh(['drug', 'drugBatch', 'inspectedBy', 'saleReturn']);
        }, 3);
    }

    public function reject(int $saleReturnId, int $itemId, User $user, string $notes): SaleReturnItem
    {
        return DB::transaction(function () use ($saleReturnId, $itemId, $user, $notes): SaleReturnItem {
            $return = SaleReturn::query()->whereKey($saleReturnId)->lockForUpdate()->firstOrFail();
            $item = $return->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();

            if ($item->inspection_status !== 'PENDING') {
                throw ValidationException::withMessages(['inspection' => 'This item has already been inspected.']);
            }
            if ($item->disposition !== 'QUARANTINE') {
                throw ValidationException::withMessages(['disposition' => 'Only quarantined items can be rejected.']);
            }

            $item->update([
                'inspection_status' => 'REJECTED',
                'inspected_by' => $user->id,
                'inspected_at' => now(),
                'inspection_notes' => $notes,
                'disposition' => 'QUARANTINE',
            ]);

            return $item->fresh(['drug', 'drugBatch', 'inspectedBy', 'saleReturn']);
        }, 3);
    }
}
