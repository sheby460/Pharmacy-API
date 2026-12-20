<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuditAndReportsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_audit_endpoint_returns_model_changes_without_secrets(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');

        $this->actingAs($manager, 'sanctum');
        $sale = Sale::query()->create([
            'invoice_number' => 'INV-AUDIT-001',
            'created_by' => $manager->id,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 0,
            'total' => 100,
            'status' => 'COMPLETED',
        ]);
        SalePayment::query()->create([
            'sale_id' => $sale->id,
            'payment_method' => 'CASH',
            'amount' => 100,
            'reference' => 'PAY-AUDIT-001',
        ]);
        $sale->update(['notes' => 'Reviewed']);

        $this->getJson('/api/audit-logs?subject=Sale&event=updated&search='.$manager->username)
            ->assertOk()
            ->assertJsonPath('data.0.event', 'updated')
            ->assertJsonPath('data.0.auditable_type', Sale::class)
            ->assertJsonPath('data.0.new_values.notes', 'Reviewed');

        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => SalePayment::class,
            'auditable_id' => (string) SalePayment::query()->firstOrFail()->id,
            'event' => 'created',
        ]);

        $userCreatedLog = AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', (string) $manager->id)
            ->firstOrFail();
        $this->assertArrayNotHasKey('password', $userCreatedLog->new_values ?? []);
    }

    public function test_customer_creation_writes_a_timestamped_audit_log(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/customers', [
                'customer_name' => 'Audit customer',
                'address' => 'Kibondo',
                'contacts' => 'demo@example.com',
            ])
            ->assertCreated();

        $customerId = $response->json('data.id');
        $auditLog = AuditLog::query()
            ->where('auditable_type', Customer::class)
            ->where('auditable_id', (string) $customerId)
            ->where('event', 'created')
            ->firstOrFail();

        $this->assertNotNull($auditLog->created_at);
        $this->assertNotNull($auditLog->updated_at);
        $this->assertSame('Audit customer', $auditLog->new_values['customer_name']);
    }

    public function test_role_and_permission_syncs_are_recorded(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole('super-admin');
        $targetUser = User::factory()->create();
        $cashierRole = Role::findByName('cashier');

        $this->actingAs($administrator, 'sanctum')
            ->putJson("/api/users/{$targetUser->id}/role", ['roles' => ['cashier']])
            ->assertOk();
        $this->actingAs($administrator, 'sanctum')
            ->putJson("/api/users/{$targetUser->id}/role", ['roles' => ['cashier']])
            ->assertOk();

        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', (string) $targetUser->id)
            ->where('event', 'roles_updated')
            ->count());

        $this->actingAs($administrator, 'sanctum')
            ->putJson("/api/roles/{$cashierRole->id}/permissions", [
                'permissions' => ['audit-logs.view'],
            ])
            ->assertOk();
        $this->actingAs($administrator, 'sanctum')
            ->putJson("/api/roles/{$cashierRole->id}/permissions", [
                'permissions' => ['audit-logs.view'],
            ])
            ->assertOk();

        $permissionLog = AuditLog::query()
            ->where('auditable_type', $cashierRole::class)
            ->where('auditable_id', (string) $cashierRole->id)
            ->where('event', 'permissions_updated')
            ->firstOrFail();

        $this->assertContains('audit-logs.view', $permissionLog->new_values['permissions']);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', $cashierRole::class)
            ->where('auditable_id', (string) $cashierRole->id)
            ->where('event', 'permissions_updated')
            ->count());
    }

    public function test_reports_summarize_completed_sales_and_export_csv(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('pharmacy-manager');
        Sale::query()->create([
            'invoice_number' => 'INV-REPORT-001',
            'created_by' => $manager->id,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 0,
            'total' => 100,
            'status' => 'COMPLETED',
        ]);
        Sale::query()->create([
            'invoice_number' => 'INV-REPORT-002',
            'created_by' => $manager->id,
            'subtotal' => 50,
            'discount' => 0,
            'tax' => 0,
            'total' => 50,
            'status' => 'CANCELLED',
        ]);

        $from = today()->toDateString();
        $to = today()->toDateString();
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/reports?from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('data.sales.count', 1)
            ->assertJsonPath('data.sales.total', 100)
            ->assertJsonPath('data.sales.cancelled_count', 1);

        $response = $this->get("/api/reports/export?report=sales&from={$from}&to={$to}");
        $response
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('INV-REPORT-001', $response->streamedContent());

        $dataResponse = $this->getJson("/api/reports/data?report=sales&from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('data.report', 'sales')
            ->assertJsonPath('data.headers.0', 'Invoice');
        $this->assertContains('INV-REPORT-001', array_column($dataResponse->json('data.rows'), 0));
    }

    public function test_audit_and_report_endpoints_enforce_permissions(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/audit-logs')
            ->assertForbidden();

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/reports/data?report=sales&from=2026-01-01&to=2026-01-31')
            ->assertForbidden();

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/reports?from=2026-01-01&to=2026-01-31')
            ->assertForbidden();
    }
}
