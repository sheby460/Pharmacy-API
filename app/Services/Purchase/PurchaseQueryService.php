<?php

namespace App\Services\Purchase;

use App\Models\Purchase;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class PurchaseQueryService
{
    public function paginate(int $perPage = 15, ?string $search = null, ?string $status = null): LengthAwarePaginator
    {
        $normalizedSearch = trim((string) $search);

        return Purchase::query()
            ->with(['supplier', 'createdBy', 'receivedBy', 'cancelledBy'])
            ->when($normalizedSearch !== '', function ($query) use ($normalizedSearch): void {
                $searchValue = "%{$normalizedSearch}%";
                $query->where(function ($innerQuery) use ($searchValue): void {
                    $innerQuery->where('invoice_number', 'like', $searchValue)
                        ->orWhereHas('supplier', fn ($supplierQuery) => $supplierQuery->where('supplier_name', 'like', $searchValue));
                });
            })
            ->when($status !== null && $status !== '', fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function findById(int $id): Purchase
    {
        return Purchase::query()
            ->with(['supplier', 'createdBy', 'receivedBy', 'cancelledBy', 'items.drug', 'items.drugBatch'])
            ->findOrFail($id);
    }
}
