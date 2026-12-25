<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const STORE_TABLES = [
        'categories', 'sub_categories', 'drugs', 'suppliers', 'customers',
        'drug_batches', 'stock_movements', 'purchases', 'purchase_items',
        'sales', 'sale_items', 'sale_payments', 'sale_returns',
        'sale_return_items', 'audit_logs',
    ];

    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 40)->unique();
            $table->string('address')->nullable();
            $table->string('phone', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('store_user', function (Blueprint $table): void {
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['store_id', 'user_id']);
            $table->index('user_id');
        });

        $now = now();
        $storeId = DB::table('stores')->insertGetId([
            'name' => 'Main Store',
            'code' => 'MAIN',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (self::STORE_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($storeId): void {
                $table->foreignId('store_id')->default($storeId)->constrained('stores')->restrictOnDelete();
                $table->index('store_id');
            });
        }

        DB::table('store_user')->insertUsing(
            ['store_id', 'user_id', 'created_at', 'updated_at'],
            DB::table('users')->selectRaw('? as store_id, id as user_id, ? as created_at, ? as updated_at', [$storeId, $now, $now]),
        );

        $permissionId = DB::table('permissions')->where('name', 'stores.manage')->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'stores.manage',
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdminRoleId = DB::table('roles')->where('name', 'super-admin')->where('guard_name', 'web')->value('id');
        if ($superAdminRoleId !== null) {
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $superAdminRoleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (array_reverse(self::STORE_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropForeign(['store_id']);
                $table->dropIndex($tableName.'_store_id_index');
                $table->dropColumn('store_id');
            });
        }

        Schema::dropIfExists('store_user');
        Schema::dropIfExists('stores');
    }
};