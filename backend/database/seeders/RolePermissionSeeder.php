<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;
use App\Models\Permission;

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
            'sellers.view',
            'sellers.approve',
            'sellers.reject',
            'stores.view',
            'stores.manage',
            'stores.approve',
            'stores.reject',
            'payments.view',
            'payments.manage',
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