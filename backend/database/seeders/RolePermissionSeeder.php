<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $allPermissions = Permission::all();

        // Super Admin mendapatkan seluruh permission.
        $superAdmin = Role::where('name', 'super_admin')->firstOrFail();
        $superAdmin->permissions()->sync($allPermissions->pluck('id'));

        // Admin mendapatkan akses operasional.
        $admin = Role::where('name', 'admin')->firstOrFail();

        $adminPermissions = [
            'dashboard.view',
            'users.view',
            'users.create',
            'users.update',
            'products.view',
            'products.create',
            'products.update',
            'products.delete',
            'categories.view',
            'categories.manage',
            'brands.view',
            'brands.manage',
            'orders.view',
            'orders.manage',
            'pricing.view',
            'pricing.manage',
            'vouchers.view',
            'vouchers.manage',
            'shipping.view',
            'shipping.manage',
            'sellers.view',
            'sellers.approve',
            'sellers.reject',
            'stores.view',
            'stores.manage',
            'stores.approve',
            'stores.reject',
            'payments.view',
            'payments.manage',
            'settlements.view',
            'settlements.manage',
            'ledger.adjust',
            'payouts.view',
            'payouts.manage',
            'returns.view',
            'returns.manage',
            'returns.review',
            'returns.policy.manage',
            'disputes.view',
            'disputes.manage',
            'disputes.resolve',
            'inventory.view',
            'inventory.manage',
            'inventory.dashboard.global.view',
        ];

        $admin->permissions()->sync(
            Permission::whereIn('name', $adminPermissions)->pluck('id')
        );

        // Staff mendapatkan akses operasional terbatas.
        $staff = Role::where('name', 'staff')->firstOrFail();

        $staffPermissions = [
            'dashboard.view',
            'products.view',
            'categories.view',
            'brands.view',
            'orders.view',
            'orders.manage',
            'sellers.view',
            'stores.view',
            'inventory.view',
            'inventory.manage',
        ];

        $staff->permissions()->sync(
            Permission::whereIn('name', $staffPermissions)->pluck('id')
        );

        // Vendor mendapatkan permission untuk aktivitas tokonya.
        $vendor = Role::where('name', 'vendor')->firstOrFail();

        $vendorPermissions = [
            'dashboard.view',
            'products.view',
            'products.create',
            'products.update',
            'products.delete',
            'orders.view',
            'orders.manage',
            'stores.view',
            'inventory.view',
            'inventory.manage',
            'inventory.dashboard.store.view',
            'vouchers.view',
            'vouchers.manage',
            'settlements.view',
            'payouts.request',
            'returns.view',
            'returns.review',
            'disputes.view',
            'disputes.manage',
        ];

        $vendor->permissions()->sync(
            Permission::whereIn('name', $vendorPermissions)->pluck('id')
        );

        // Customer hanya mendapatkan akses dashboard.
        $customer = Role::where('name', 'customer')->firstOrFail();

        $customer->permissions()->sync(
            Permission::where('name', 'dashboard.view')->pluck('id')
        );
    }
}
