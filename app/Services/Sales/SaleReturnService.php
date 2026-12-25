<?php

namespace App\Services\Sales;

use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleReturnService
{
    public function __construct(
        private readonly SaleReturnCalculator $calculator,
        private readonly SaleReturnInspectionService $inspectionService,
        private readonly SaleReturnInputValidator $inputValidator,
        private readonly SaleReturnRefundService $refundService,
    ) {}

    public function create(array $data, User $user): SaleReturn
    {
        $validated = $this->inputValidator->validate($data);

        return DB::transaction(function () use ($validated, $user): SaleReturn {
            /** @var Sale $sale */
            $sale = Sale::query()
                ->whereKey($validated['sale_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($sale->status !== SaleStatus::COMPLETED) {
                throw ValidationException::withMessages([
                    'sale_id' => 'Only completed sales can be returned.',
                ]);
            }

            $requestedItems = collect($validated['items']);

            $saleItemIds = $requestedItems
                ->pluck('sale_item_id')
                ->map(fn ($id) => (int) $id);

            if ($saleItemIds->unique()->count() !== $saleItemIds->count()) {
                throw ValidationException::withMessages([
                    'items' => 'A sale item can appear only once in a return.',
                ]);
            }

            /*
             * Always lock sale items in a consistent order.
             * This reduces the risk of deadlocks when requests overlap.
             */
            $saleItems = SaleItem::query()
                ->where('sale_id', $sale->id)
                ->whereIn('id', $saleItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($saleItems->count() !== $saleItemIds->count()) {
                throw ValidationException::withMessages([
                    'items' => 'One or more items do not belong to this sale.',
                ]);
            }

            $allocations = $this->calculator->allocateSaleAdjustments($sale, $saleItems);

            $previousReturns = $this->calculator->previousReturns(
                $saleItems->keys()->all()
            );

            $returnLines = [];
            $refundCents = 0;

            foreach ($requestedItems as $requestedItem) {
                $saleItemId = (int) $requestedItem['sale_item_id'];
                $quantity = (int) $requestedItem['quantity'];

                /** @var SaleItem $saleItem */
                $saleItem = $saleItems->get($saleItemId);

                $soldQuantity = (int) $saleItem->quantity;
                $alreadyReturned = (int) (
                    $previousReturns[$saleItemId]['quantity'] ?? 0
                );

                $returnableQuantity = $soldQuantity - $alreadyReturned;

                if ($quantity > $returnableQuantity) {
                    throw ValidationException::withMessages([
                        "items.{$saleItemId}.quantity" => "Only {$returnableQuantity} unit(s) remain returnable.",
                    ]);
                }

                /*
                 * RESTOCK is deliberately blocked here.
                 * A returned medicine must not enter sellable stock
                 * until a separate inspection/approval workflow approves it.
                 */
                if ($requestedItem['disposition'] !== 'QUARANTINE') {
                    throw ValidationException::withMessages([
                        "items.{$saleItemId}.disposition" => 'Returned medicines must be quarantined. Restocking requires an approved inspection workflow.',
                    ]);
                }

                $lineAllocation = $allocations[$saleItemId];

                $previous = $previousReturns[$saleItemId] ?? [
                    'quantity' => 0,
                    'gross_cents' => 0,
                    'discount_cents' => 0,
                    'tax_cents' => 0,
                ];

                /*
                 * Allocate each returned unit's original sale value.
                 * Previous returned amounts are subtracted before
                 * calculating the value of the current return.
                 */
                $grossCents = $this->calculator->allocateAmount(
                    $lineAllocation['gross_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $discountCents = $this->calculator->allocateAmount(
                    $lineAllocation['discount_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $taxCents = $this->calculator->allocateAmount(
                    $lineAllocation['tax_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $lineRefundCents = $this->calculator->add(
                    $grossCents - $discountCents,
                    $taxCents
                );

                if ($lineRefundCents < 0) {
                    throw ValidationException::withMessages([
                        'items' => 'A return line has an invalid calculated amount.',
                    ]);
                }

                $refundCents = $this->calculator->add(
                    $refundCents,
                    $lineRefundCents
                );

                $returnLines[] = [
                    'sale_item' => $saleItem,
                    'quantity' => $quantity,
                    'unit_price' => $this->calculator->toCents($saleItem->unit_price),
                    'discount_cents' => $discountCents,
                    'tax_cents' => $taxCents,
                    'line_total_cents' => $lineRefundCents,
                    'disposition' => 'QUARANTINE',
                    'notes' => $requestedItem['notes'] ?? null,
                ];
            }

            $saleTotalCents = $this->calculator->toCents($sale->total);
            $previousRefundCents = $this->calculator->previousSaleRefundCents(
                (int) $sale->id
            );

            $remainingRefundableCents = $saleTotalCents - $previousRefundCents;

            if ($remainingRefundableCents < 0) {
                throw ValidationException::withMessages([
                    'sale_id' => 'The sale has inconsistent return/refund totals. Please review it before processing another return.',
                ]);
            }

            if ($refundCents > $remainingRefundableCents) {
                throw ValidationException::withMessages([
                    'items' => 'The calculated return exceeds the remaining refundable sale amount.',
                ]);
            }

            if ($refundCents <= 0) {
                throw ValidationException::withMessages([
                    'items' => 'The return must have a positive refund amount.',
                ]);
            }

            $saleReturn = SaleReturn::query()->create([
                'return_number' => $this->generateReturnNumber(),
                'sale_id' => $sale->id,
                'processed_by' => $user->id,
                'status' => 'COMPLETED',
                'refund_method' => $validated['refund_method'],
                'refund_status' => 'PENDING',
                'refund_amount' => $this->calculator->fromCents($refundCents),
                'reason' => $validated['reason'],
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($returnLines as $line) {
                /** @var SaleItem $saleItem */
                $saleItem = $line['sale_item'];

                SaleReturnItem::query()->create([
                    'sale_return_id' => $saleReturn->id,
                    'sale_item_id' => $saleItem->id,
                    'drug_id' => $saleItem->drug_id,
                    'drug_batch_id' => $saleItem->drug_batch_id,
                    'quantity' => $line['quantity'],
                    'unit_price' => $this->calculator->fromCents($line['unit_price']),
                    'discount' => $this->calculator->fromCents($line['discount_cents']),
                    'tax' => $this->calculator->fromCents($line['tax_cents']),
                    'line_total' => $this->calculator->fromCents($line['line_total_cents']),
                    'disposition' => $line['disposition'],
                    'notes' => $line['notes'],
                ]);
            }

            return $saleReturn->fresh([
                'sale.customer',
                'sale.createdBy',
                'processedBy',
                'items.saleItem',
                'items.drug',
                'items.drugBatch',
            ]);
        }, 5);
    }

    public function confirmRefund(
        int $saleReturnId,
        User $user,
        ?string $notes = null
    ): SaleReturn {
        return $this->refundService->confirm($saleReturnId, $user, $notes);
    }

    private function generateReturnNumber(): string
    {
        return 'RET-'.strtoupper(
            str_replace('-', '', (string) str()->ulid())
        );
    }

    public function approveRestock(
        int $saleReturnId,
        int $itemId,
        User $user,
        ?string $notes = null,
    ): SaleReturnItem {
        return $this->inspectionService->approve($saleReturnId, $itemId, $user, $notes);
    }

    public function rejectRestock(
        int $saleReturnId,
        int $itemId,
        User $user,
        string $notes,
    ): SaleReturnItem {
        return $this->inspectionService->reject($saleReturnId, $itemId, $user, $notes);
    }

}
