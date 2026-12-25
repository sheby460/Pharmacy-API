<?php

namespace Tests\Feature\Stores;

use App\Models\Purchase;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StoreIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_multi_store_user_must_select_store_and_only_sees_that_stores_suppliers(): void
    {
        [$user, $mainStore, $branchStore] = $this->makeMultiStoreAdmin();

        app(StoreContext::class)->set($mainStore);
        Supplier::query()->create(['supplier_name' => 'Main vendor']);
        app(StoreContext::class)->set($branchStore);
        Supplier::query()->create(['supplier_name' => 'Branch vendor']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/suppliers')
            ->assertBadRequest();

        $this->getJson('/api/suppliers', ['X-Store-Id' => (string) $branchStore->id])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.supplier_name', 'Branch vendor');

        $this->getJson('/api/suppliers', ['X-Store-Id' => (string) $mainStore->id])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.supplier_name', 'Main vendor');
    }

    public function test_user_cannot_select_a_store_without_membership(): void
    {
        $user = User::factory()->create();
        $branch = Store::query()->create([
            'name' => 'Restricted Branch',
            'code' => 'RESTRICTED',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/suppliers', ['X-Store-Id' => (string) $branch->id])
            ->assertForbidden();
    }

    public function test_user_detail_is_hidden_outside_the_active_store(): void
    {
        [$admin, $mainStore, $branchStore] = $this->makeMultiStoreAdmin();

        app(StoreContext::class)->set($branchStore);
        $branchOnlyUser = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users/'.$branchOnlyUser->id, [
                'X-Store-Id' => (string) $mainStore->id,
            ])
            ->assertNotFound();
    }

    public function test_only_store_managers_can_create_stores(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');
        $mainStore = Store::query()->where('code', 'MAIN')->firstOrFail();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/stores', [
                'name' => 'Unauthorized Branch',
                'code' => 'NOACCESS',
            ], ['X-Store-Id' => (string) $mainStore->id])
            ->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/stores', [
                'name' => 'New Branch',
                'code' => 'NEWBRANCH',
            ], ['X-Store-Id' => (string) $mainStore->id])
            ->assertCreated();

        $newStoreId = $response->json('data.store.id');
        $this->assertDatabaseHas('store_user', [
            'store_id' => $newStoreId,
            'user_id' => $admin->id,
        ]);
    }

    public function test_cors_preflight_allows_the_store_context_header(): void
    {
        $this->call('OPTIONS', '/api/suppliers', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,accept,x-store-id',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->assertHeader('Access-Control-Allow-Headers');
    }

    public function test_store_owned_records_cannot_reference_another_stores_supplier(): void
    {
        [, $mainStore, $branchStore] = $this->makeMultiStoreAdmin();

        app(StoreContext::class)->set($branchStore);
        $supplier = Supplier::query()->create(['supplier_name' => 'Branch vendor']);

        app(StoreContext::class)->set($mainStore);
        $this->expectException(ValidationException::class);

        Purchase::query()->create([
            'supplier_id' => $supplier->id,
            'purchase_date' => today()->toDateString(),
            'status' => 'DRAFT',
        ]);
    }

    private function makeMultiStoreAdmin(): array
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $mainStore = Store::query()->where('code', 'MAIN')->firstOrFail();
        $branchStore = Store::query()->create([
            'name' => 'Branch Store',
            'code' => 'BRANCH',
            'is_active' => true,
        ]);
        $branchStore->users()->attach($user->id);

        return [$user, $mainStore, $branchStore];
    }
}
