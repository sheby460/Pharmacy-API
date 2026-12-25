<?php

namespace App\Services\Sales;

use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SaleReturnRefundService
{
    public function __construct(
        private readonly SaleReturnCalculator $calculator,
    ) {}

    public function confirm(
        int $saleReturnId,
        User $user,
        ?string $notes = null,
    ): SaleReturn {
        return DB::transaction(function () use ($saleReturnId, $user, $notes): SaleReturn {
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

            if ($this->calculator->toCents($saleReturn->refund_amount) <= 0) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'A refund must have a positive amount.',
                ]);
            }

            $update = [
                'refund_status' => 'REFUNDED',
                'refunded_at' => now(),
            ];

            if (Schema::hasColumn('sale_returns', 'refunded_by')) {
                $update['refunded_by'] = $user->id;
            }

            if ($notes !== null && trim($notes) !== '') {
                $existingNotes = trim((string) $saleReturn->notes);
                $refundNote = 'Refund confirmed by user #'.$user->id
                    .': '.trim($notes);

                $update['notes'] = $existingNotes === ''
                    ? $refundNote
                    : $existingNotes.PHP_EOL.$refundNote;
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
}
