<?php

namespace Tests\Feature\Roles;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_authorized_admin_can_create_a_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/roles', ['name' => 'inventory-auditor'])
            ->assertCreated()
            ->assertJsonPath('data.role.name', 'inventory-auditor');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/roles', ['name' => 'inventory-auditor'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }
}
