<?php

namespace App\Models\Concerns;

use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use RuntimeException;

trait BelongsToStore
{
    protected static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', function (Builder $query): void {
            $storeId = app(StoreContext::class)->id();

            if ($storeId !== null) {
                $query->where($query->getModel()->qualifyColumn('store_id'), $storeId);
            }
        });

        static::saving(function ($model): void {
            $contextStoreId = app(StoreContext::class)->id();

            if ($model->exists) {
                $originalStoreId = (int) $model->getOriginal('store_id');
                if ($contextStoreId !== null && $contextStoreId !== $originalStoreId) {
                    throw new AuthorizationException('A record cannot be moved between stores.');
                }
                $model->store_id = $originalStoreId;
            } else {
                $storeId = $contextStoreId
                    ?? $model->store_id
                    ?? Store::query()->value('id');

                if ($storeId === null) {
                    throw new RuntimeException('A store must exist before creating store-owned records.');
                }

                $model->store_id = $storeId;
            }

            foreach ($model->storeForeignKeys() as $foreignKey => $relatedModel) {
                $relatedId = $model->getAttribute($foreignKey);
                if ($relatedId === null) {
                    continue;
                }

                $belongsToStore = $relatedModel::withoutGlobalScopes()
                    ->whereKey($relatedId)
                    ->where('store_id', $model->store_id)
                    ->exists();

                if (! $belongsToStore) {
                    throw ValidationException::withMessages([
                        $foreignKey => ['The selected record does not belong to the active store.'],
                    ]);
                }
            }
        });
    }

    protected function storeForeignKeys(): array
    {
        return [
            'category_id' => \App\Models\Category::class,
            'sub_category_id' => \App\Models\SubCategory::class,
            'supplier_id' => \App\Models\Supplier::class,
            'customer_id' => \App\Models\Customer::class,
            'drug_id' => \App\Models\Drug::class,
            'drug_batch_id' => \App\Models\DrugBatch::class,
            'sale_id' => \App\Models\Sale::class,
            'sale_item_id' => \App\Models\SaleItem::class,
            'purchase_id' => \App\Models\Purchase::class,
            'sale_return_id' => \App\Models\SaleReturn::class,
        ];
    }
}