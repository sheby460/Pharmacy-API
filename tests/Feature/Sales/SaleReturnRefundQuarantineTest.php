<?php

namespace Tests\Feature\Sales;

use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use App\Services\Sales\SaleReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SaleReturnRefundQuarantineTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirming_a_refund_does_not_release_quarantined_stock(): void
    {
        $user = User::factory()->create();
        $now = now();

        $categoryId = DB::table('categories')->insertGetId([
            'category_name' => 'Medicine',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $subCategoryId = DB::table('sub_categories')->insertGetId([
            'sub_category_name' => 'Tablets',
            'category_id' => $categoryId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $drugId = DB::table('drugs')->insertGetId([
            'drug_code' => 'TEST-DRUG-001',
            'drug_name' => 'Test medicine',
            'category_id' => $categoryId,
            'sub_category_id' => $subCategoryId,
            'selling_price' => 10,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $supplierId = DB::table('suppliers')->insertGetId([
            'supplier_name' => 'Test supplier',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $batchId = DB::table('drug_batches')->insertGetId([
            'drug_id' => $drugId,
            'supplier_id' => $supplierId,
            'batch_number' => 'TEST-BATCH-001',
            'expiry_date' => today()->addYear()->toDateString(),
            'purchase_price' => 5,
            'selling_price' => 10,
            'quantity_received' => 10,
            'quantity_available' => 4,
            'received_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $saleId = DB::table('sales')->insertGetId([
            'invoice_number' => 'TEST-INVOICE-001',
            'created_by' => $user->id,
            'subtotal' => 10,
            'discount' => 0,
            'tax' => 0,
            'total' => 10,
            'status' => 'COMPLETED',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $saleItemId = DB::table('sale_items')->insertGetId([
            'sale_id' => $saleId,
            'drug_id' => $drugId,
            'drug_batch_id' => $batchId,
            'quantity' => 1,
            'unit_price' => 10,
            'discount' => 0,
            'tax' => 0,
            'subtotal' => 10,
            'total' => 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $saleReturn = SaleReturn::query()->create([
            'return_number' => 'TEST-RETURN-001',
            'sale_id' => $saleId,
            'processed_by' => $user->id,
            'status' => 'COMPLETED',
            'refund_method' => 'CASH',
            'refund_status' => 'PENDING',
            'refund_amount' => 10,
            'reason' => 'Test return',
        ]);

        $returnItem = SaleReturnItem::query()->create([
            'sale_return_id' => $saleReturn->id,
            'sale_item_id' => $saleItemId,
            'drug_id' => $drugId,
            'drug_batch_id' => $batchId,
            'quantity' => 1,
            'unit_price' => 10,
            'discount' => 0,
            'tax' => 0,
            'line_total' => 10,
            'disposition' => 'QUARANTINE',
            'inspection_status' => 'PENDING',
        ]);

        app(SaleReturnService::class)->confirmRefund(
            saleReturnId: $saleReturn->id,
            user: $user,
            notes: 'Refund issued.',
        );

        $this->assertSame(
            'REFUNDED',
            $saleReturn->fresh()->refund_status
        );
        $this->assertSame(
            'QUARANTINE',
            $returnItem->fresh()->disposition
        );
        $this->assertSame(
            'PENDING',
            $returnItem->fresh()->inspection_status
        );
        $this->assertSame(
            4,
            (int) DB::table('drug_batches')->where('id', $batchId)->value('quantity_available')
        );
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
