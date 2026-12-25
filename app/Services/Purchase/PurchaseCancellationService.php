<?php

namespace App\Services\Purchase;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Models\DrugBatch;
use App\Models\Purchase;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseCancellationService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function cancel(int $purchaseId, User $user): Purchase
    {
        return DB::transaction(function () use ($purchaseId, $user) {
            $purchase = Purchase::query()
                ->lockForUpdate()
                ->findOrFail($purchaseId);

            if ($purchase->status === PurchaseStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'purchase' => ['This purchase has already been cancelled.'],
                ]);
            }

            if ($purchase->status === PurchaseStatus::DRAFT) {
                $purchase->update([
                    'status' => PurchaseStatus::CANCELLED,
                    'cancelled_by' => $user->id,
                    'cancelled_at' => now(),
                ]);

                return $purchase->fresh($this->purchaseRelations());
            }

            if ($purchase->status !== PurchaseStatus::RECEIVED) {
                throw ValidationException::withMessages([
                    'purchase' => ['Only draft or received purchases can be cancelled.'],
                ]);
            }

            $items = $purchase->items()->orderBy('id')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'purchase' => ['Cannot cancel a purchase without items.'],
                ]);
            }

            $reversals = [];
            foreach ($items as $item) {
                $quantity = (int) $item->quantity_received;
                if (! $item->drug_batch_id || $quantity <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ["Purchase item {$item->id} has an invalid batch or quantity."],
                    ]);
                }

                $drugBatch = DrugBatch::query()
                    ->lockForUpdate()
                    ->findOrFail($item->drug_batch_id);

                if ($quantity > (int) $drugBatch->quantity_available) {
                    throw ValidationException::withMessages([
                        'items' => ["Batch {$drugBatch->batch_number} does not have enough available stock to reverse this purchase."],
                    ]);
                }

                if ($quantity > (int) $drugBatch->quantity_received) {
                    throw ValidationException::withMessages([
                        'items' => ["Batch {$drugBatch->batch_number} has insufficient recorded received quantity."],
                    ]);
                }

                $reversals[] = [
                    'batch' => $drugBatch,
                    'quantity' => $quantity,
                ];
            }

            foreach ($reversals as $reversal) {
                /** @var DrugBatch $drugBatch */
                $drugBatch = $reversal['batch'];
                $quantity = $reversal['quantity'];

                $this->inventoryService->decrease(
                    drugBatch: $drugBatch,
                    quantity: $quantity,
                    movementType: StockMovementType::PURCHASE_CANCELLATION,
                    user: $user,
                    referenceType: Purchase::class,
                    referenceId: $purchase->id,
                    notes: "Cancellation of purchase #{$purchase->id}.",
                );
                $drugBatch->decrement('quantity_received', $quantity);
            }

            $purchase->update([
                'status' => PurchaseStatus::CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
            ]);

            return $purchase->fresh($this->purchaseRelations());
        }, 3);
    }

    private function purchaseRelations(): array
    {
        return ['supplier', 'createdBy', 'receivedBy', 'cancelledBy', 'items.drug', 'items.drugBatch'];
    }
}
