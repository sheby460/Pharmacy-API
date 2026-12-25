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

    public function test_pharmacy_manager_cannot_assign_the_super_admin_role(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');
        $target = User::factory()->create();

        $this->actingAs($manager, 'sanctum')
            ->putJson('/api/users/'.$target->id.'/role', [
                'roles' => ['super-admin'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('roles.0');
    }

    public function test_deactivating_a_user_revokes_existing_tokens(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $target = User::factory()->create(['is_active' => true]);
        $token = $target->createToken('test-device')->plainTextToken;

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/users/'.$target->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $target->id,
        ]);
    }
}
