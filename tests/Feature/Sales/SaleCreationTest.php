<?php

namespace Tests\Feature\Sales;

use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\Drug;
use App\Models\DrugBatch;
use App\Models\Sale;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Sales\SaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaleCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_uses_database_price_and_posts_stock_and_payment_atomically(): void
    {
        [$user, $batch] = $this->createSaleInventory();
        $sale = app(SaleService::class)->create([
            'items' => [['drug_batch_id' => $batch->id, 'quantity' => 2, 'unit_price' => 0.01]],
            'payments' => [['payment_method' => 'CASH', 'amount' => '40.50']],
        ], $user);

        $this->assertSame(SaleStatus::COMPLETED, $sale->status);
        $this->assertSame('40.50', $sale->total);
        $this->assertSame(3, $batch->fresh()->quantity_available);
        $this->assertDatabaseHas('sale_payments', ['sale_id' => $sale->id, 'payment_method' => 'CASH', 'amount' => '40.50']);
        $this->assertDatabaseHas('stock_movements', [
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
            'movement_type' => StockMovementType::SALE->value,
            'quantity_before' => 5,
            'quantity_after' => 3,
        ]);
    }

    public function test_mismatched_payment_does_not_create_sale_or_change_stock(): void
    {
        [$user, $batch] = $this->createSaleInventory();

        try {
            app(SaleService::class)->create([
                'items' => [['drug_batch_id' => $batch->id, 'quantity' => 2]],
                'payments' => [['payment_method' => 'CASH', 'amount' => '40.49']],
            ], $user);
            $this->fail('A sale with a mismatched payment total must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payments', $exception->errors());
        }

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(5, $batch->fresh()->quantity_available);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    private function createSaleInventory(): array
    {
        $user = User::factory()->create();
        $category = Category::query()->create(['category_name' => 'Test category']);
        $subCategory = SubCategory::query()->create([
            'sub_category_name' => 'Test subcategory',
            'category_id' => $category->id,
        ]);
        $supplier = Supplier::query()->create(['supplier_name' => 'Test supplier']);
        $drug = Drug::query()->create([
            'drug_code' => 'TEST-SALE-01',
            'drug_name' => 'Test medicine',
            'category_id' => $category->id,
            'sub_category_id' => $subCategory->id,
            'selling_price' => 1,
            'is_active' => true,
        ]);
        $batch = DrugBatch::query()->create([
            'drug_id' => $drug->id,
            'supplier_id' => $supplier->id,
            'batch_number' => 'TEST-BATCH-01',
            'expiry_date' => today()->addYear(),
            'purchase_price' => 5,
            'selling_price' => 20.25,
            'quantity_received' => 5,
            'quantity_available' => 5,
            'received_at' => now(),
        ]);

        return [$user, $batch];
    }
}
