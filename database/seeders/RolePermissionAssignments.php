<?php

namespace Database\Seeders;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolePermissionAssignments
{
    public function sync(
        Role $superAdmin,
        Role $pharmacyManager,
        Role $pharmacist,
        Role $cashier,
        Role $inventoryOfficer,
        Role $auditor,
    ): void {
        $superAdmin->syncPermissions(Permission::where('guard_name', 'web')->get());

        $pharmacyManager->syncPermissions([
            'users.view', 'users.create', 'users.update', 'users.change-status', 'users.assign-roles',
            'roles.view', 'permissions.view',
            'categories.view', 'categories.create', 'categories.update', 'categories.delete',
            'subCategories.view', 'subCategories.create', 'subCategories.update', 'subCategories.delete',
            'drugs.view', 'drugs.create', 'drugs.update',
            'drug-batches.view', 'drug-batches.create', 'drug-batches.update',
            'inventory.view', 'inventory.receive-stock', 'inventory.adjust-stock', 'inventory.view-movements', 'inventory.view-expiry', 'inventory.approve-adjustment',
            'suppliers.view', 'suppliers.create', 'suppliers.update',
            'purchases.view', 'purchases.create', 'purchases.update', 'purchases.approve',
            'customers.view', 'customers.create', 'customers.update',
            'sales.view', 'sales.create', 'sales.cancel', 'sales.print-receipt', 'sales.process-returns', 'sales.approve-return-restock',
            'reports.view', 'reports.view-sales', 'reports.view-inventory', 'reports.export', 'audit-logs.view',
        ]);

        $pharmacist->syncPermissions([
            'categories.view', 'categories.create', 'categories.update',
            'subCategories.view', 'subCategories.create', 'subCategories.update',
            'drugs.view', 'drugs.create', 'drugs.update',
            'drug-batches.view', 'drug-batches.create', 'drug-batches.update',
            'inventory.view', 'inventory.receive-stock', 'inventory.view-movements', 'inventory.view-expiry',
            'suppliers.view',
            'customers.view', 'customers.create', 'customers.update',
            'sales.view', 'sales.create', 'sales.print-receipt', 'sales.approve-return-restock',
            'reports.view', 'reports.view-inventory',
        ]);

        $cashier->syncPermissions([
            'categories.view', 'subCategories.view', 'drugs.view', 'drug-batches.view', 'inventory.view',
            'customers.view', 'customers.create', 'customers.update',
            'sales.view', 'sales.create', 'sales.print-receipt',
        ]);

        $inventoryOfficer->syncPermissions([
            'categories.view', 'categories.create', 'categories.update',
            'subCategories.view', 'subCategories.create', 'subCategories.update',
            'drugs.view', 'drugs.create', 'drugs.update',
            'drug-batches.view', 'drug-batches.create', 'drug-batches.update',
            'inventory.view', 'inventory.receive-stock', 'inventory.adjust-stock', 'inventory.approve-adjustment', 'inventory.view-movements', 'inventory.view-expiry',
            'suppliers.view', 'suppliers.create', 'suppliers.update',
            'purchases.view', 'purchases.create', 'purchases.update',
            'reports.view', 'reports.view-inventory',
        ]);

        $auditor->syncPermissions([
            'users.view', 'roles.view', 'permissions.view',
            'categories.view', 'subCategories.view', 'drugs.view', 'drug-batches.view',
            'inventory.view', 'inventory.view-movements', 'inventory.view-expiry',
            'suppliers.view', 'purchases.view', 'customers.view', 'sales.view',
            'reports.view', 'reports.view-sales', 'reports.view-inventory', 'reports.export', 'audit-logs.view',
        ]);
    }
}
