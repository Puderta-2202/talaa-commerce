<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Dashboard
            ['name' => 'dashboard.view', 'display_name' => 'View Dashboard', 'module' => 'Dashboard'],

            // Users
            ['name' => 'users.view', 'display_name' => 'View Users', 'module' => 'Users'],
            ['name' => 'users.create', 'display_name' => 'Create Users', 'module' => 'Users'],
            ['name' => 'users.update', 'display_name' => 'Update Users', 'module' => 'Users'],
            ['name' => 'users.delete', 'display_name' => 'Delete Users', 'module' => 'Users'],

            // Roles & Permissions
            ['name' => 'roles.view', 'display_name' => 'View Roles', 'module' => 'Access Control'],
            ['name' => 'roles.manage', 'display_name' => 'Manage Roles', 'module' => 'Access Control'],

            // Products
            ['name' => 'products.view', 'display_name' => 'View Products', 'module' => 'Products'],
            ['name' => 'products.create', 'display_name' => 'Create Products', 'module' => 'Products'],
            ['name' => 'products.update', 'display_name' => 'Update Products', 'module' => 'Products'],
            ['name' => 'products.delete', 'display_name' => 'Delete Products', 'module' => 'Products'],

            // Categories
            ['name' => 'categories.view', 'display_name' => 'View Categories', 'module' => 'Categories'],
            ['name' => 'categories.manage', 'display_name' => 'Manage Categories', 'module' => 'Categories'],

            // Brands
            ['name' => 'brands.view', 'display_name' => 'View Brands', 'module' => 'Brands'],
            ['name' => 'brands.manage', 'display_name' => 'Manage Brands', 'module' => 'Brands'],

            // Orders
            ['name' => 'orders.view', 'display_name' => 'View Orders', 'module' => 'Orders'],
            ['name' => 'orders.manage', 'display_name' => 'Manage Orders', 'module' => 'Orders'],

            // Sellers
            ['name' => 'sellers.view', 'display_name' => 'View Seller Applications', 'module' => 'Sellers'],
            ['name' => 'sellers.approve', 'display_name' => 'Approve Sellers', 'module' => 'Sellers'],
            ['name' => 'sellers.reject', 'display_name' => 'Reject Sellers', 'module' => 'Sellers'],

            // Stores
            ['name' => 'stores.view', 'display_name' => 'View Stores', 'module' => 'Stores'],
            ['name' => 'stores.manage', 'display_name' => 'Manage Stores', 'module' => 'Stores'],
            ['name' => 'stores.approve', 'display_name' => 'Approve Stores', 'module' => 'Stores'],
            ['name' => 'stores.reject', 'display_name' => 'Reject Stores', 'module' => 'Stores'],

            // Payments
            ['name' => 'payments.view', 'display_name' => 'View Payments', 'module' => 'Payments'],
            ['name' => 'payments.manage', 'display_name' => 'Manage Payments', 'module' => 'Payments'],

            // Inventory
            [ 'name' => 'inventory.view', 'display_name' => 'View Inventory', 'module' => 'Inventory'],
            [ 'name' => 'inventory.manage', 'display_name' => 'Manage Inventory', 'module' => 'Inventory'],

            // Inventory Dashboard
            [ 'name' => 'inventory.dashboard.global.view', 'display_name' => 'View Global Inventory Dashboard', 'module' => 'Inventory Dashboard',],
            [ 'name' => 'inventory.dashboard.store.view', 'display_name' => 'View Store Inventory Dashboard', 'module' => 'Inventory Dashboard',],

            // Settings
            ['name' => 'settings.view', 'display_name' => 'View Settings', 'module' => 'Settings'],
            ['name' => 'settings.update', 'display_name' => 'Update Settings', 'module' => 'Settings'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                ['name' => $permission['name']],
                $permission
            );
        }
    }
}