<?php

namespace Tests\Feature\Sales;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleReturnAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_return_permissions_are_assigned_to_the_responsible_roles(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');

        $pharmacist = User::factory()->create();
        $pharmacist->assignRole('pharmacist');

        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');

        $this->assertTrue($manager->can('sales.process-returns'));
        $this->assertTrue($manager->can('sales.approve-return-restock'));
        $this->assertTrue($pharmacist->can('sales.approve-return-restock'));
        $this->assertFalse($cashier->can('sales.approve-return-restock'));
    }

    public function test_only_authorized_roles_reach_the_restock_inspection_action(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/sale-returns/1/items/1/approve-restock')
            ->assertForbidden();

        $pharmacist = User::factory()->create();
        $pharmacist->assignRole('pharmacist');

        $this->actingAs($pharmacist, 'sanctum')
            ->postJson('/api/sale-returns/1/items/1/approve-restock')
            ->assertNotFound();
    }
}
