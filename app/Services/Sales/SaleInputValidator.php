<?php

namespace App\Services\Sales;

use Illuminate\Support\Collection;

class SaleInputValidator
{
    public function __construct(private readonly SaleMoney $money) {}

    public function validate(Collection $items, Collection $payments): void
    {
        if ($items->isEmpty()) {
            $this->money->fail('items', 'A sale must contain at least one item.');
        }
        if ($payments->isEmpty()) {
            $this->money->fail('payments', 'A sale must contain at least one payment.');
        }

        $seenBatchIds = [];
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                $this->money->fail("items.{$index}", 'The sale item is invalid.');
            }
            $batchId = filter_var($item['drug_batch_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($batchId === false) {
                $this->money->fail("items.{$index}.drug_batch_id", 'A valid drug batch is required.');
            }
            if (filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $this->money->fail("items.{$index}.quantity", 'Quantity must be a positive whole number.');
            }
            if (isset($seenBatchIds[$batchId])) {
                $this->money->fail("items.{$index}.drug_batch_id", 'Each drug batch must appear only once per sale.');
            }
            $seenBatchIds[$batchId] = true;
        }

        foreach ($payments as $index => $payment) {
            if (! is_array($payment)) {
                $this->money->fail("payments.{$index}", 'The payment is invalid.');
            }
            if (! is_string($payment['payment_method'] ?? null) || trim($payment['payment_method']) === '') {
                $this->money->fail("payments.{$index}.payment_method", 'A payment method is required.');
            }
            $this->money->toCents($payment['amount'] ?? null, "payments.{$index}.amount");
        }
    }

    public function validatePayments(Collection $payments, int $totalCents): void
    {
        $paymentCents = 0;
        foreach ($payments as $index => $payment) {
            $amountCents = $this->money->toCents($payment['amount'] ?? null, "payments.{$index}.amount");
            if ($amountCents <= 0) {
                $this->money->fail("payments.{$index}.amount", 'Payment amount must be greater than zero.');
            }
            if ($amountCents > SaleMoney::MAX_CENTS - $paymentCents) {
                $this->money->fail('payments', 'The payment total exceeds the maximum supported amount.');
            }
            $paymentCents += $amountCents;
        }
        if ($paymentCents !== $totalCents) {
            $this->money->fail('payments', sprintf('Payment total must equal the sale total. Expected: %s, received: %s.', $this->money->toDecimal($totalCents), $this->money->toDecimal($paymentCents)));
        }
    }
}
