<?php

namespace Tests\Feature\Dashboard;

use App\Models\Sale;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_dashboard_requires_authentication_and_report_permission(): void
    {
        $this->getJson('/api/dashboard')->assertUnauthorized();

        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertForbidden();
    }

    public function test_dashboard_returns_completed_sales_and_a_filled_trend_window(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');

        Sale::query()->create([
            'invoice_number' => 'INV-DASH-001',
            'created_by' => $manager->id,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 0,
            'total' => 100,
            'status' => 'COMPLETED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sale::query()->create([
            'invoice_number' => 'INV-DASH-002',
            'created_by' => $manager->id,
            'subtotal' => 50,
            'discount' => 0,
            'tax' => 0,
            'total' => 50,
            'status' => 'CANCELLED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/dashboard?days=7')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.sales_today.count', 1)
            ->assertJsonPath('data.summary.sales_today.total', 100)
            ->assertJsonPath('data.sales_trend.6.sales_count', 1)
            ->assertJsonPath('data.sales_trend.6.sales_total', 100)
            ->assertJsonCount(7, 'data.sales_trend')
            ->assertJsonCount(1, 'data.recent_sales');
    }
}
