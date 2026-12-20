<?php

namespace App\Services\Sales;

use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SaleReturnCalculator
{
    public function __construct(private readonly SaleReturnMoney $money) {}

    public function toCents(string|int|float $amount): int
    {
        return $this->money->toCents($amount);
    }

    public function fromCents(int $cents): string
    {
        return $this->money->fromCents($cents);
    }

    public function add(int $left, int $right): int
    {
        return $this->money->add($left, $right);
    }

    public function allocateSaleAdjustments(Sale $sale, Collection $saleItems): array
    {
        $subtotalCents = $this->toCents($sale->subtotal);
        $discountCents = $this->toCents($sale->discount);
        $taxCents = $this->toCents($sale->tax);
        $totalCents = $this->toCents($sale->total);

        if ($discountCents > $subtotalCents) {
            throw ValidationException::withMessages(['sale_id' => 'The recorded sale discount exceeds the subtotal.']);
        }
        if ($this->add($subtotalCents - $discountCents, $taxCents) !== $totalCents) {
            throw ValidationException::withMessages(['sale_id' => 'The sale financial totals are inconsistent. Review the original sale before processing a return.']);
        }

        $subtotals = [];
        $subtotalSum = 0;
        foreach ($saleItems as $saleItem) {
            $itemSubtotal = $this->toCents($saleItem->subtotal);
            if ($itemSubtotal < 0) {
                throw ValidationException::withMessages(['sale_id' => 'A sale item has an invalid subtotal.']);
            }
            $subtotals[(int) $saleItem->id] = $itemSubtotal;
            $subtotalSum = $this->add($subtotalSum, $itemSubtotal);
        }
        if ($subtotalSum !== $subtotalCents) {
            throw ValidationException::withMessages(['sale_id' => 'The sale item subtotals do not match the sale subtotal. Review the sale before processing a return.']);
        }

        $allocations = [];
        $allocatedDiscount = 0;
        $allocatedTax = 0;
        $lastIndex = count($subtotals) - 1;
        foreach ($subtotals as $index => $itemSubtotal) {
            if ($index === array_key_last($subtotals)) {
                $itemDiscount = $discountCents - $allocatedDiscount;
                $itemTax = $taxCents - $allocatedTax;
            } elseif ($subtotalCents === 0) {
                $itemDiscount = $itemTax = 0;
            } else {
                $itemDiscount = $this->money->proportional($discountCents, $itemSubtotal, $subtotalCents);
                $itemTax = $this->money->proportional($taxCents, $itemSubtotal, $subtotalCents);
                $allocatedDiscount = $this->add($allocatedDiscount, $itemDiscount);
                $allocatedTax = $this->add($allocatedTax, $itemTax);
            }
            if ($itemDiscount > $itemSubtotal) {
                throw ValidationException::withMessages(['sale_id' => 'An allocated discount exceeds its item subtotal.']);
            }
            $allocations[$index] = ['gross_cents' => $itemSubtotal, 'discount_cents' => $itemDiscount, 'tax_cents' => $itemTax];
        }

        return $allocations;
    }

    public function previousReturns(array $saleItemIds): array
    {
        if ($saleItemIds === []) {
            return [];
        }

        $quantityRows = SaleReturnItem::query()
            ->whereIn('sale_item_id', $saleItemIds)
            ->whereHas('saleReturn', fn ($query) => $query->where('status', 'COMPLETED'))
            ->selectRaw('sale_item_id, SUM(quantity) AS returned_quantity')
            ->groupBy('sale_item_id')->get()->keyBy('sale_item_id');
        $amountRows = SaleReturnItem::query()
            ->whereIn('sale_item_id', $saleItemIds)
            ->whereHas('saleReturn', fn ($query) => $query->where('status', 'COMPLETED'))
            ->get(['sale_item_id', 'line_total', 'discount', 'tax'])->groupBy('sale_item_id');

        $result = [];
        foreach ($saleItemIds as $saleItemId) {
            $saleItemId = (int) $saleItemId;
            $quantityRow = $quantityRows->get($saleItemId);
            $result[$saleItemId] = ['quantity' => (int) ($quantityRow->returned_quantity ?? 0), 'gross_cents' => 0, 'discount_cents' => 0, 'tax_cents' => 0];
            foreach ($amountRows->get($saleItemId, collect()) as $row) {
                $lineTotal = $this->toCents($row->line_total);
                $discount = $this->toCents($row->discount);
                $tax = $this->toCents($row->tax);
                $result[$saleItemId]['gross_cents'] = $this->add($result[$saleItemId]['gross_cents'], $lineTotal + $discount - $tax);
                $result[$saleItemId]['discount_cents'] = $this->add($result[$saleItemId]['discount_cents'], $discount);
                $result[$saleItemId]['tax_cents'] = $this->add($result[$saleItemId]['tax_cents'], $tax);
            }
        }

        return $result;
    }

    public function previousSaleRefundCents(int $saleId): int
    {
        $total = 0;
        foreach (SaleReturn::query()->where('sale_id', $saleId)->where('status', 'COMPLETED')->get(['refund_amount']) as $return) {
            $total = $this->add($total, $this->toCents($return->refund_amount));
        }

        return $total;
    }

    public function allocateAmount(int $originalCents, int $soldQuantity, int $alreadyReturned, int $currentQuantity): int
    {
        if ($originalCents < 0 || $soldQuantity <= 0 || $alreadyReturned < 0 || $currentQuantity <= 0 || $alreadyReturned + $currentQuantity > $soldQuantity) {
            throw ValidationException::withMessages(['items' => 'The return quantity or original line amount is invalid.']);
        }
        $remainingQuantity = $soldQuantity - $alreadyReturned;
        $previouslyAllocated = $this->money->proportional($originalCents, $alreadyReturned, $soldQuantity);
        $remainingCents = $originalCents - $previouslyAllocated;
        if ($currentQuantity === $remainingQuantity) {
            return $remainingCents;
        }

        return $this->money->proportional($remainingCents, $currentQuantity, $remainingQuantity);
    }
}
