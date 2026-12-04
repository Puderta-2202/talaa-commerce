<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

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

            // Pricing
            ['name' => 'pricing.view', 'display_name' => 'View Pricing Policies', 'module' => 'Pricing'],
            ['name' => 'pricing.manage', 'display_name' => 'Manage Pricing Policies', 'module' => 'Pricing'],

            // Vouchers
            ['name' => 'vouchers.view', 'display_name' => 'View Vouchers and Redemptions', 'module' => 'Vouchers'],
            ['name' => 'vouchers.manage', 'display_name' => 'Manage Vouchers', 'module' => 'Vouchers'],

            // Shipping
            ['name' => 'shipping.view', 'display_name' => 'View Shipping Configuration', 'module' => 'Shipping'],
            ['name' => 'shipping.manage', 'display_name' => 'Manage Shipping Configuration', 'module' => 'Shipping'],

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

            // Seller settlements and payouts
            ['name' => 'settlements.view', 'display_name' => 'View Seller Settlements and Ledger', 'module' => 'Settlements'],
            ['name' => 'settlements.manage', 'display_name' => 'Manage Settlement Policy', 'module' => 'Settlements'],
            ['name' => 'ledger.adjust', 'display_name' => 'Create Seller Ledger Adjustments', 'module' => 'Settlements'],
            ['name' => 'payouts.view', 'display_name' => 'View Seller Payouts', 'module' => 'Payouts'],
            ['name' => 'payouts.manage', 'display_name' => 'Manage Seller Payouts', 'module' => 'Payouts'],
            ['name' => 'payouts.request', 'display_name' => 'Request Store Payouts', 'module' => 'Payouts'],

            // Returns and disputes
            ['name' => 'returns.view', 'display_name' => 'View Returns', 'module' => 'Returns'],
            ['name' => 'returns.manage', 'display_name' => 'Manage Returns and Refund Decisions', 'module' => 'Returns'],
            ['name' => 'returns.review', 'display_name' => 'Review Store Returns', 'module' => 'Returns'],
            ['name' => 'returns.policy.manage', 'display_name' => 'Manage Return Policies', 'module' => 'Returns'],
            ['name' => 'disputes.view', 'display_name' => 'View Disputes', 'module' => 'Disputes'],
            ['name' => 'disputes.manage', 'display_name' => 'Manage Dispute Responses and Assignment', 'module' => 'Disputes'],
            ['name' => 'disputes.resolve', 'display_name' => 'Resolve Disputes', 'module' => 'Disputes'],

            // Inventory
            ['name' => 'inventory.view', 'display_name' => 'View Inventory', 'module' => 'Inventory'],
            ['name' => 'inventory.manage', 'display_name' => 'Manage Inventory', 'module' => 'Inventory'],

            // Inventory Dashboard
            ['name' => 'inventory.dashboard.global.view', 'display_name' => 'View Global Inventory Dashboard', 'module' => 'Inventory Dashboard'],
            ['name' => 'inventory.dashboard.store.view', 'display_name' => 'View Store Inventory Dashboard', 'module' => 'Inventory Dashboard'],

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
