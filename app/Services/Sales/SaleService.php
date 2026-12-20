<?php

namespace App\Services\Sales;

use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Models\Sale;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaleService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly SaleMoney $money,
        private readonly SaleInputValidator $inputValidator,
        private readonly SaleBatchPreparationService $batchPreparation,
    ) {}

    /**
     * Create a sale, deduct stock, and record payments atomically.
     *
     * Prices are taken from the database, never from client input.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $user): Sale
    {
        return DB::transaction(function () use ($data, $user): Sale {
            $items = collect($data['items'] ?? []);
            $payments = collect($data['payments'] ?? []);

            $this->inputValidator->validate($items, $payments);

            $calculatedItems = $this->batchPreparation->prepare($items);

            $subtotalCents = 0;

            foreach ($calculatedItems as $item) {
                $lineSubtotal = $item['subtotal_cents'];

                if (
                    $lineSubtotal > SaleMoney::MAX_CENTS - $subtotalCents
                ) {
                    $this->money->fail(
                        'items',
                        'The sale subtotal exceeds the maximum supported amount.',
                    );
                }

                $subtotalCents += $lineSubtotal;
            }

            $discountCents = $this->money->toCents(
                $data['discount'] ?? 0,
                'discount',
            );

            $taxCents = $this->money->toCents(
                $data['tax'] ?? 0,
                'tax',
            );

            if ($discountCents > $subtotalCents) {
                $this->money->fail(
                    'discount',
                    'The discount cannot exceed the subtotal.',
                );
            }

            $netSubtotalCents = $subtotalCents - $discountCents;

            if ($taxCents > SaleMoney::MAX_CENTS - $netSubtotalCents) {
                $this->money->fail(
                    'tax',
                    'The sale total exceeds the maximum supported amount.',
                );
            }

            $totalCents = $netSubtotalCents + $taxCents;

            if ($totalCents <= 0) {
                $this->money->fail(
                    'total',
                    'The sale total must be greater than zero.',
                );
            }

            $this->inputValidator->validatePayments($payments, $totalCents);

            $sale = Sale::query()->create([
                'invoice_number' => $this->generateInvoiceNumber(),
                'customer_id' => $data['customer_id'] ?? null,
                'created_by' => $user->id,
                'subtotal' => $this->money->toDecimal($subtotalCents),
                'discount' => $this->money->toDecimal($discountCents),
                'tax' => $this->money->toDecimal($taxCents),
                'total' => $this->money->toDecimal($totalCents),
                'status' => SaleStatus::COMPLETED,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->createSaleItems(
                sale: $sale,
                items: $calculatedItems,
                user: $user,
            );

            $this->createSalePayments(
                sale: $sale,
                payments: $payments,
            );

            return $sale->load([
                'customer',
                'createdBy',
                'items.drug',
                'items.drugBatch',
                'payments',
            ]);
        }, 3);
    }

    /**
     * Deduct inventory and persist each sale item.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     */
    private function createSaleItems(
        Sale $sale,
        Collection $items,
        User $user,
    ): void {
        foreach ($items as $item) {
            $this->inventoryService->decrease(
                drugBatch: $item['batch'],
                quantity: $item['quantity'],
                movementType: StockMovementType::SALE,
                user: $user,
                referenceType: Sale::class,
                referenceId: $sale->id,
                notes: "Stock deducted for invoice {$sale->invoice_number}.",
            );

            $sale->items()->create([
                'drug_id' => $item['drug_id'],
                'drug_batch_id' => $item['drug_batch_id'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'discount' => $item['discount'],
                'tax' => $item['tax'],
                'subtotal' => $item['subtotal'],
                'total' => $item['total'],
                'drug_code_snapshot' => $item['drug_code_snapshot'] ?? null,
                'drug_name_snapshot' => $item['drug_name_snapshot'] ?? null,
                'batch_number_snapshot' => $item['batch_number_snapshot'] ?? null,
                'expiry_date_snapshot' => $item['expiry_date_snapshot'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int|string, mixed>  $payments
     */
    private function createSalePayments(
        Sale $sale,
        Collection $payments,
    ): void {
        foreach ($payments as $index => $payment) {
            $sale->payments()->create([
                'payment_method' => trim($payment['payment_method']),
                'amount' => $this->money->toDecimal(
                    $this->money->toCents(
                        $payment['amount'],
                        "payments.{$index}.amount",
                    ),
                ),
                'reference' => $payment['reference'] ?? null,
                'notes' => $payment['notes'] ?? null,
            ]);
        }
    }

    private function generateInvoiceNumber(): string
    {
        do {
            $invoiceNumber = sprintf(
                'INV-%s-%s',
                now()->format('YmdHis'),
                Str::upper(Str::random(8)),
            );
        } while (
            Sale::query()
                ->where('invoice_number', $invoiceNumber)
                ->exists()
        );

        return $invoiceNumber;
    }
}
