<?php

namespace App\Services\Sales;

use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;
use App\Enums\StockMovementType;
use App\Models\DrugBatch;

class SaleReturnService
{

    public function create(array $data, User $user): SaleReturn
    {
        $validated = $this->validateInput($data);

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
                ->map(fn($id) => (int) $id);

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

            $allocations = $this->allocateSaleAdjustments($sale, $saleItems);

            $previousReturns = $this->previousReturns(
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
                        "items.{$saleItemId}.quantity" =>
                        "Only {$returnableQuantity} unit(s) remain returnable.",
                    ]);
                }

                /*
                 * RESTOCK is deliberately blocked here.
                 * A returned medicine must not enter sellable stock
                 * until a separate inspection/approval workflow approves it.
                 */
                if ($requestedItem['disposition'] !== 'QUARANTINE') {
                    throw ValidationException::withMessages([
                        "items.{$saleItemId}.disposition" =>
                        'Returned medicines must be quarantined. Restocking requires an approved inspection workflow.',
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
                $grossCents = $this->allocateAmount(
                    $lineAllocation['gross_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $discountCents = $this->allocateAmount(
                    $lineAllocation['discount_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $taxCents = $this->allocateAmount(
                    $lineAllocation['tax_cents'],
                    $soldQuantity,
                    $alreadyReturned,
                    $quantity
                );

                $lineRefundCents = $this->safeAdd(
                    $grossCents - $discountCents,
                    $taxCents
                );

                if ($lineRefundCents < 0) {
                    throw ValidationException::withMessages([
                        'items' => 'A return line has an invalid calculated amount.',
                    ]);
                }

                $refundCents = $this->safeAdd(
                    $refundCents,
                    $lineRefundCents
                );

                $returnLines[] = [
                    'sale_item' => $saleItem,
                    'quantity' => $quantity,
                    'unit_price' => $this->toCents($saleItem->unit_price),
                    'discount_cents' => $discountCents,
                    'tax_cents' => $taxCents,
                    'line_total_cents' => $lineRefundCents,
                    'disposition' => 'QUARANTINE',
                    'notes' => $requestedItem['notes'] ?? null,
                ];
            }

            $saleTotalCents = $this->toCents($sale->total);
            $previousRefundCents = $this->previousSaleRefundCents(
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
                'refund_amount' => $this->fromCents($refundCents),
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
                    'unit_price' => $this->fromCents($line['unit_price']),
                    'discount' => $this->fromCents($line['discount_cents']),
                    'tax' => $this->fromCents($line['tax_cents']),
                    'line_total' => $this->fromCents($line['line_total_cents']),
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
        return DB::transaction(function () use (
            $saleReturnId,
            $user,
            $notes
        ): SaleReturn {
            /** @var SaleReturn $saleReturn */
            $saleReturn = SaleReturn::query()
                ->whereKey($saleReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($saleReturn->status !== 'COMPLETED') {
                throw ValidationException::withMessages([
                    'sale_return' => 'Only completed returns can be refunded.',
                ]);
            }

            if ($saleReturn->refund_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'refund_status' => 'This return has already been processed for refund.',
                ]);
            }

            if ($this->toCents($saleReturn->refund_amount) <= 0) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'A refund must have a positive amount.',
                ]);
            }

            $update = [
                'refund_status' => 'REFUNDED',
                'refunded_at' => now(),
            ];

            /*
             * Add refunded_by to the model and migration before enabling
             * this audit field in your database.
             */
            if ($this->hasRefundedByColumn()) {
                $update['refunded_by'] = $user->id;
            }

            if ($notes !== null && trim($notes) !== '') {
                $existingNotes = trim((string) $saleReturn->notes);
                $refundNote = 'Refund confirmed by user #' . $user->id
                    . ': ' . trim($notes);

                $update['notes'] = $existingNotes === ''
                    ? $refundNote
                    : $existingNotes . PHP_EOL . $refundNote;
            }

            $saleReturn->update($update);

            return $saleReturn->fresh([
                'sale.customer',
                'processedBy',
                'items.saleItem',
                'items.drug',
                'items.drugBatch',
            ]);
        }, 5);
    }

    private function validateInput(array $data): array
    {
        $validator = Validator::make($data, [
            'sale_id' => ['required', 'integer', 'min:1', 'exists:sales,id'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'refund_method' => [
                'required',
                'string',
                'in:CASH,MOBILE_MONEY,CARD',
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],
            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
            ],
            'items.*.disposition' => [
                'required',
                'string',
                'in:QUARANTINE,RESTOCK',
            ],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated = $validator->validate();

        $validated['refund_method'] = strtoupper(
            trim($validated['refund_method'])
        );

        foreach ($validated['items'] as &$item) {
            $item['disposition'] = strtoupper(
                trim($item['disposition'])
            );
        }
        unset($item);

        return $validated;
    }

    private function allocateSaleAdjustments(
        Sale $sale,
        Collection $saleItems
    ): array {
        $subtotalCents = $this->toCents($sale->subtotal);
        $discountCents = $this->toCents($sale->discount);
        $taxCents = $this->toCents($sale->tax);
        $totalCents = $this->toCents($sale->total);

        if ($discountCents > $subtotalCents) {
            throw ValidationException::withMessages([
                'sale_id' => 'The recorded sale discount exceeds the subtotal.',
            ]);
        }

        $expectedTotalCents = $this->safeAdd(
            $subtotalCents - $discountCents,
            $taxCents
        );

        if ($expectedTotalCents !== $totalCents) {
            throw ValidationException::withMessages([
                'sale_id' => 'The sale financial totals are inconsistent. Review the original sale before processing a return.',
            ]);
        }

        $itemSubtotals = [];
        $itemSubtotalSum = 0;

        foreach ($saleItems as $saleItem) {
            $itemSubtotal = $this->toCents($saleItem->subtotal);

            if ($itemSubtotal < 0) {
                throw ValidationException::withMessages([
                    'sale_id' => 'A sale item has an invalid subtotal.',
                ]);
            }

            $itemSubtotals[(int) $saleItem->id] = $itemSubtotal;
            $itemSubtotalSum = $this->safeAdd(
                $itemSubtotalSum,
                $itemSubtotal
            );
        }

        if ($itemSubtotalSum !== $subtotalCents) {
            throw ValidationException::withMessages([
                'sale_id' => 'The sale item subtotals do not match the sale subtotal. Review the sale before processing a return.',
            ]);
        }

        $allocations = [];
        $allocatedDiscount = 0;
        $allocatedTax = 0;
        $lastIndex = count($itemSubtotals) - 1;
        $index = 0;

        foreach ($itemSubtotals as $saleItemId => $itemSubtotal) {
            if ($index === $lastIndex) {
                $itemDiscount = $discountCents - $allocatedDiscount;
                $itemTax = $taxCents - $allocatedTax;
            } elseif ($subtotalCents === 0) {
                $itemDiscount = 0;
                $itemTax = 0;
            } else {
                $itemDiscount = $this->proportionalCents(
                    $discountCents,
                    $itemSubtotal,
                    $subtotalCents
                );

                $itemTax = $this->proportionalCents(
                    $taxCents,
                    $itemSubtotal,
                    $subtotalCents
                );

                $allocatedDiscount = $this->safeAdd(
                    $allocatedDiscount,
                    $itemDiscount
                );

                $allocatedTax = $this->safeAdd(
                    $allocatedTax,
                    $itemTax
                );
            }

            if ($itemDiscount > $itemSubtotal) {
                throw ValidationException::withMessages([
                    'sale_id' => 'An allocated discount exceeds its item subtotal.',
                ]);
            }

            $allocations[$saleItemId] = [
                'gross_cents' => $itemSubtotal,
                'discount_cents' => $itemDiscount,
                'tax_cents' => $itemTax,
            ];

            $index++;
        }

        return $allocations;
    }

    private function previousReturns(array $saleItemIds): array
    {
        if ($saleItemIds === []) {
            return [];
        }

        $rows = SaleReturnItem::query()
            ->whereIn('sale_item_id', $saleItemIds)
            ->whereHas('saleReturn', function ($query): void {
                $query->where('status', 'COMPLETED');
            })
            ->selectRaw('sale_item_id, SUM(quantity) AS returned_quantity')
            ->groupBy('sale_item_id')
            ->get()
            ->keyBy('sale_item_id');

        $amountRows = SaleReturnItem::query()
            ->whereIn('sale_item_id', $saleItemIds)
            ->whereHas('saleReturn', function ($query): void {
                $query->where('status', 'COMPLETED');
            })
            ->get([
                'sale_item_id',
                'line_total',
                'discount',
                'tax',
            ])
            ->groupBy('sale_item_id');

        $result = [];

        foreach ($saleItemIds as $saleItemId) {
            $saleItemId = (int) $saleItemId;
            $quantityRow = $rows->get($saleItemId);

            $result[$saleItemId] = [
                'quantity' => (int) ($quantityRow->returned_quantity ?? 0),
                'gross_cents' => 0,
                'discount_cents' => 0,
                'tax_cents' => 0,
            ];

            foreach ($amountRows->get($saleItemId, collect()) as $row) {
                $lineTotal = $this->toCents($row->line_total);
                $discount = $this->toCents($row->discount);
                $tax = $this->toCents($row->tax);

                $result[$saleItemId]['gross_cents'] = $this->safeAdd(
                    $result[$saleItemId]['gross_cents'],
                    $lineTotal + $discount - $tax
                );

                $result[$saleItemId]['discount_cents'] = $this->safeAdd(
                    $result[$saleItemId]['discount_cents'],
                    $discount
                );

                $result[$saleItemId]['tax_cents'] = $this->safeAdd(
                    $result[$saleItemId]['tax_cents'],
                    $tax
                );
            }
        }

        return $result;
    }

    private function previousSaleRefundCents(int $saleId): int
    {
        $returns = SaleReturn::query()
            ->where('sale_id', $saleId)
            ->where('status', 'COMPLETED')
            ->get(['refund_amount']);

        $total = 0;

        foreach ($returns as $return) {
            $total = $this->safeAdd(
                $total,
                $this->toCents($return->refund_amount)
            );
        }

        return $total;
    }

    private function allocateAmount(
        int $originalCents,
        int $soldQuantity,
        int $alreadyReturned,
        int $currentQuantity
    ): int {
        if (
            $originalCents < 0
            || $soldQuantity <= 0
            || $alreadyReturned < 0
            || $currentQuantity <= 0
            || $alreadyReturned + $currentQuantity > $soldQuantity
        ) {
            throw ValidationException::withMessages([
                'items' => 'The return quantity or original line amount is invalid.',
            ]);
        }

        $remainingQuantity = $soldQuantity - $alreadyReturned;

        $previouslyAllocated = $this->proportionalCents(
            $originalCents,
            $alreadyReturned,
            $soldQuantity
        );

        $remainingCents = $originalCents - $previouslyAllocated;

        if ($currentQuantity === $remainingQuantity) {
            return $remainingCents;
        }

        return $this->proportionalCents(
            $remainingCents,
            $currentQuantity,
            $remainingQuantity
        );
    }

    /**
     * Rounded integer proportional allocation.
     *
     * Uses quotient/remainder decomposition to avoid multiplying the
     * entire monetary amount by the weight.
     */
    private function proportionalCents(
        int $amountCents,
        int $weight,
        int $totalWeight
    ): int {
        if (
            $amountCents < 0
            || $weight < 0
            || $totalWeight <= 0
            || $weight > $totalWeight
        ) {
            throw new InvalidArgumentException(
                'Invalid proportional money allocation.'
            );
        }

        if ($weight === 0 || $amountCents === 0) {
            return 0;
        }

        if ($weight === $totalWeight) {
            return $amountCents;
        }

        $whole = intdiv($amountCents, $totalWeight);
        $remainder = $amountCents % $totalWeight;

        $base = $this->safeMultiply($whole, $weight);
        $fractionNumerator = $this->safeMultiply($remainder, $weight);

        $fraction = intdiv($fractionNumerator, $totalWeight);
        $leftover = $fractionNumerator % $totalWeight;

        if ($leftover >= intdiv($totalWeight, 2) + ($totalWeight % 2)) {
            $fraction++;
        }

        return $this->safeAdd($base, $fraction);
    }

    /**
     * Convert non-negative decimal money into integer cents.
     */
    private function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new InvalidArgumentException(
                'Money must be a non-negative decimal with at most two decimal places.'
            );
        }

        $wholeString = ltrim($matches[1], '0');
        $wholeString = $wholeString === '' ? '0' : $wholeString;
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');

        $maxWhole = intdiv(PHP_INT_MAX - $fraction, 100);

        if (
            strlen($wholeString) > strlen((string) $maxWhole)
            || (
                strlen($wholeString) === strlen((string) $maxWhole)
                && strcmp($wholeString, (string) $maxWhole) > 0
            )
        ) {
            throw new OverflowException(
                'The monetary amount exceeds the supported range.'
            );
        }

        return ((int) $wholeString * 100) + $fraction;
    }

    /**
     * Format integer cents as a database-compatible decimal string.
     */
    private function fromCents(int $cents): string
    {
        if ($cents < 0) {
            throw new InvalidArgumentException(
                'Money cannot be negative.'
            );
        }

        return intdiv($cents, 100)
            . '.'
            . str_pad(
                (string) ($cents % 100),
                2,
                '0',
                STR_PAD_LEFT
            );
    }

    private function safeAdd(int $left, int $right): int
    {
        if (
            ($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)
        ) {
            throw new OverflowException('Money calculation overflow.');
        }

        return $left + $right;
    }

    private function safeMultiply(int $left, int $right): int
    {
        if ($left < 0 || $right < 0) {
            throw new InvalidArgumentException(
                'Money multiplication expects non-negative integers.'
            );
        }

        if ($left !== 0 && $right > intdiv(PHP_INT_MAX, $left)) {
            throw new OverflowException('Money calculation overflow.');
        }

        return $left * $right;
    }

    private function generateReturnNumber(): string
    {
        return 'RET-' . strtoupper(
            str_replace('-', '', (string) str()->ulid())
        );
    }

    public function approveRestock(
        int $saleReturnId,
        int $itemId,
        User $user,
        ?string $notes = null,
    ): SaleReturnItem {
        return DB::transaction(function () use (
            $saleReturnId,
            $itemId,
            $user,
            $notes
        ) {
            $return = SaleReturn::query()
                ->whereKey($saleReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'COMPLETED') {
                throw ValidationException::withMessages([
                    'sale_return' => 'Only completed returns can be inspected.',
                ]);
            }

            $item = $return->items()
                ->whereKey($itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->inspection_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'inspection' => 'This item has already been inspected.',
                ]);
            }

            if ($item->disposition !== 'QUARANTINE') {
                throw ValidationException::withMessages([
                    'disposition' => 'Only quarantined items can be approved for restocking.',
                ]);
            }

            $batch = DrugBatch::query()
                ->whereKey($item->drug_batch_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($batch->drug_id !== $item->drug_id) {
                throw ValidationException::withMessages([
                    'batch' => 'The returned item does not match its original batch.',
                ]);
            }

            if ($batch->isExpired()) {
                throw ValidationException::withMessages([
                    'batch' => 'Expired or undated batches cannot be returned to sellable stock.',
                ]);
            }

            // Increase stock and record the SALE_RETURN movement atomically.
            // $this->inventoryService->increase(
            //     drugBatch: $batch,
            //     quantity: $item->quantity,
            //     movementType: StockMovementType::SALE_RETURN,
            //     user: $user,
            //     referenceType: SaleReturnItem::class,
            //     referenceId: $item->id,
            //     notes: $notes ?? "Approved inspection for return {$return->return_number}.",
            // );

            $item->update([
                'disposition' => 'RESTOCK',
                'inspection_status' => 'APPROVED',
                'inspected_by' => $user->id,
                'inspected_at' => now(),
                'inspection_notes' => $notes,
            ]);

            return $item->fresh([
                'drug',
                'drugBatch',
                'inspectedBy',
                'saleReturn',
            ]);
        }, 3);
    }

    public function rejectRestock(
        int $saleReturnId,
        int $itemId,
        User $user,
        string $notes,
    ): SaleReturnItem {
        return DB::transaction(function () use (
            $saleReturnId,
            $itemId,
            $user,
            $notes
        ) {
            $return = SaleReturn::query()
                ->whereKey($saleReturnId)
                ->lockForUpdate()
                ->firstOrFail();

            $item = $return->items()
                ->whereKey($itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->inspection_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'inspection' => 'This item has already been inspected.',
                ]);
            }

            if ($item->disposition !== 'QUARANTINE') {
                throw ValidationException::withMessages([
                    'disposition' => 'Only quarantined items can be rejected.',
                ]);
            }

            $item->update([
                'inspection_status' => 'REJECTED',
                'inspected_by' => $user->id,
                'inspected_at' => now(),
                'inspection_notes' => $notes,
                'disposition' => 'QUARANTINE',
            ]);

            return $item->fresh([
                'drug',
                'drugBatch',
                'inspectedBy',
                'saleReturn',
            ]);
        }, 3);
    }

    /**
     * Temporary compatibility helper.
     *
     * Prefer adding the refunded_by column in the migration and removing
     * this helper once that migration is installed in every environment.
     */
    private function hasRefundedByColumn(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn(
            'sale_returns',
            'refunded_by'
        );
    }
}
