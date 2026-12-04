<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PricingAndSellerProfitApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_admin_pricing_policy_routes_require_admin_role_and_permission(): void
    {
        $this->getJson('/api/v1/admin/pricing-policies')->assertUnauthorized();

        $customer = $this->createUser();
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/admin/pricing-policies')->assertForbidden();

        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/pricing-policies')->assertForbidden();

        $this->grantPermission($admin, 'pricing.view');
        $this->getJson('/api/v1/admin/pricing-policies')->assertOk();
    }

    public function test_admin_can_create_update_and_deactivate_scoped_policies(): void
    {
        $admin = $this->createAdmin(['pricing.view', 'pricing.manage']);
        Sanctum::actingAs($admin);

        $platform = $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'platform',
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 200,
            'tax_rate_bps' => 1100,
            'tax_basis' => 'after_all_discounts',
        ])->assertCreated()
            ->assertJsonPath('data.scope_key', 'platform')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.fixed_fee_basis', 'per_order')
            ->assertJsonPath('data.fixed_fee_idr', 0);

        $store = Store::query()->create([
            'owner_id' => $admin->id,
            'name' => 'Policy Store',
            'slug' => 'policy-store',
            'status' => 'active',
        ]);
        $storePolicy = $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'store',
            'store_id' => $store->id,
            'commission_rate_bps' => 1200,
            'service_fee_rate_bps' => 250,
        ])->assertCreated()
            ->assertJsonPath('data.scope_key', 'store:'.$store->id);

        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Category Policy',
            'slug' => 'category-policy',
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'category',
            'category_id' => $categoryId,
            'commission_rate_bps' => 900,
            'fixed_fee_idr' => 750,
            'fixed_fee_basis' => 'per_unit',
        ])->assertCreated()
            ->assertJsonPath('data.scope_key', 'category:'.$categoryId)
            ->assertJsonPath('data.fixed_fee_basis', 'per_unit')
            ->assertJsonPath('data.fixed_fee_idr', 750);

        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'category',
            'category_id' => $categoryId,
            'commission_rate_bps' => 800,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('scope');

        $this->putJson('/api/v1/admin/pricing-policies/'.$storePolicy->json('data.id'), [
            'commission_rate_bps' => 1300,
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('data.commission_rate_bps', 1300);

        $this->deleteJson('/api/v1/admin/pricing-policies/'.$storePolicy->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->putJson('/api/v1/admin/pricing-policies/'.$platform->json('data.id'), [
            'is_active' => '0',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pricing_policy');

        $this->deleteJson('/api/v1/admin/pricing-policies/'.$platform->json('data.id'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pricing_policy');

        $this->assertDatabaseHas('pricing_policies', [
            'id' => $platform->json('data.id'),
            'is_active' => true,
        ]);
    }

    public function test_pricing_policy_validation_rejects_missing_or_invalid_configuration(): void
    {
        $admin = $this->createAdmin(['pricing.manage']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'platform',
            'commission_rate_bps' => 10001,
            'service_fee_rate_bps' => 200,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('commission_rate_bps');

        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'platform',
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 200,
            'tax_rate_bps' => 1100,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('tax_basis');

        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'platform',
            'commission_rate_bps' => null,
            'service_fee_rate_bps' => 200,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('commission_rate_bps');

        $platform = $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'platform',
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 200,
            'fixed_fee_idr' => 1250,
        ])->assertCreated()
            ->assertJsonPath('data.fixed_fee_basis', 'per_order');

        $store = Store::query()->create([
            'owner_id' => $admin->id,
            'name' => 'Invalid Scope Store',
            'slug' => 'invalid-scope-store',
            'status' => 'active',
        ]);
        $this->postJson('/api/v1/admin/pricing-policies', [
            'scope' => 'store',
            'store_id' => $store->id,
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => 'per_checkout',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('fixed_fee_basis');

        $this->putJson('/api/v1/admin/pricing-policies/'.$platform->json('data.id'), [
            'fixed_fee_basis' => 'per_unit',
            'fixed_fee_idr' => 100,
        ])->assertOk()
            ->assertJsonPath('data.fixed_fee_basis', 'per_unit')
            ->assertJsonPath('data.fixed_fee_idr', 100);

        $this->putJson('/api/v1/admin/pricing-policies/'.$platform->json('data.id'), [
            'fixed_fee_basis' => 'per_group',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('fixed_fee_basis');

        $this->assertDatabaseCount('pricing_policies', 1);
    }

    public function test_vendor_can_record_separate_profit_costs_and_view_settlement_estimates(): void
    {
        $vendor = $this->createUser();
        $store = $this->createStore($vendor, 'Vendor Store');
        $order = $this->createOrder($store, [
            'seller_settlement_amount' => '1234.55',
            'pricing_snapshot' => [
                'seller' => [
                    'commission_minor' => 12345,
                    'service_fee_minor' => 5000,
                    'fixed_fee_minor' => 2500,
                    'settlement_minor' => 123455,
                    'settlement_status' => 'estimated',
                ],
            ],
        ]);
        Sanctum::actingAs($vendor);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/profit-costs", [
            'cogs_idr' => 100,
            'packing_idr' => 20,
            'advertising_idr' => 30,
        ])->assertOk()
            ->assertJsonPath('data.cogs_idr', 100)
            ->assertJsonPath('data.packing_idr', 20)
            ->assertJsonPath('data.advertising_idr', 30);

        $this->getJson('/api/v1/vendor/profit-analytics')
            ->assertOk()
            ->assertJsonPath('data.data.0.estimated_settlement_idr', 1235)
            ->assertJsonPath('data.data.0.cogs_idr', 100)
            ->assertJsonPath('data.data.0.packing_idr', 20)
            ->assertJsonPath('data.data.0.advertising_idr', 30)
            ->assertJsonPath('data.data.0.estimated_profit_idr', 1085);

        $secondOrder = $this->createOrder($store, [
            'seller_settlement_amount' => '100.00',
            'pricing_snapshot' => [
                'seller' => [
                    'commission_minor' => 1000,
                    'service_fee_minor' => 500,
                    'fixed_fee_minor' => 0,
                    'settlement_minor' => 10000,
                    'settlement_status' => 'estimated',
                ],
            ],
        ]);
        DB::table('vendor_order_profit_costs')->insert([
            'order_id' => $secondOrder->id,
            'store_id' => $store->id,
            'updated_by' => $vendor->id,
            'cogs_idr' => 10,
            'packing_idr' => 5,
            'advertising_idr' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/vendor/settlement-estimates?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('totals.estimated_settlement_idr', 1335)
            ->assertJsonPath('totals.cogs_idr', 110)
            ->assertJsonPath('totals.packing_idr', 25)
            ->assertJsonPath('totals.advertising_idr', 31)
            ->assertJsonPath('totals.estimated_profit_idr', 1169);
    }

    public function test_vendor_cannot_record_costs_or_read_analytics_for_another_store(): void
    {
        $owner = $this->createUser();
        $otherVendor = $this->createUser('other-vendor@example.test');
        $otherStore = $this->createStore($otherVendor, 'Other Store');
        $foreignOrder = $this->createOrder($otherStore);
        Sanctum::actingAs($owner);

        $this->putJson("/api/v1/vendor/orders/{$foreignOrder->id}/profit-costs", [
            'cogs_idr' => 10,
            'packing_idr' => 5,
            'advertising_idr' => 1,
        ])->assertNotFound();

        $this->getJson('/api/v1/vendor/profit-analytics?store_id='.$otherStore->id)
            ->assertNotFound();
        $this->getJson('/api/v1/vendor/profit-analytics')
            ->assertOk()
            ->assertJsonPath('data.total', 0);
        $this->assertDatabaseCount('vendor_order_profit_costs', 0);
    }

    public function test_profit_analytics_does_not_double_count_fixed_fees_or_platform_checkout_fee(): void
    {
        $vendor = $this->createUser();
        $store = $this->createStore($vendor, 'Fixed Fee Store');
        $orderA = $this->createOrder($store, [
            'seller_settlement_amount' => '58750.00',
            'pricing_snapshot' => [
                'seller' => [
                    'fixed_fee_minor' => 125000,
                    'settlement_minor' => 5875000,
                    'settlement_status' => 'estimated',
                ],
            ],
        ]);
        $orderB = $this->createOrder($store, [
            'seller_settlement_amount' => '28750.00',
            'pricing_snapshot' => [
                'seller' => [
                    'fixed_fee_minor' => 125000,
                    'settlement_minor' => 2875000,
                    'settlement_status' => 'estimated',
                ],
            ],
        ]);
        DB::table('order_groups')
            ->where('id', $orderA->order_group_id)
            ->update([
                'pricing_snapshot' => json_encode([
                    'platform' => [
                        'fixed_fee_minor' => 125000,
                        'fixed_fee_basis' => 'per_checkout',
                        'allocation' => 'platform_absorbed',
                        'seller_deduction_minor' => 0,
                    ],
                ], JSON_THROW_ON_ERROR),
            ]);
        DB::table('vendor_order_profit_costs')->insert([
            [
                'order_id' => $orderA->id,
                'store_id' => $store->id,
                'updated_by' => $vendor->id,
                'cogs_idr' => 10000,
                'packing_idr' => 1000,
                'advertising_idr' => 500,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'order_id' => $orderB->id,
                'store_id' => $store->id,
                'updated_by' => $vendor->id,
                'cogs_idr' => 5000,
                'packing_idr' => 500,
                'advertising_idr' => 250,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        Sanctum::actingAs($vendor);

        $this->getJson('/api/v1/vendor/settlement-estimates?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.fixed_fee_idr', 1250)
            ->assertJsonPath('totals.fixed_fee_idr', 2500)
            ->assertJsonPath('totals.estimated_settlement_idr', 87500)
            ->assertJsonPath('totals.cogs_idr', 15000)
            ->assertJsonPath('totals.packing_idr', 1500)
            ->assertJsonPath('totals.advertising_idr', 750)
            ->assertJsonPath('totals.estimated_profit_idr', 70250);
    }

    public function test_vendor_cost_fields_require_non_negative_integer_idr_amounts(): void
    {
        $vendor = $this->createUser();
        $order = $this->createOrder($this->createStore($vendor));
        Sanctum::actingAs($vendor);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/profit-costs", [
            'cogs_idr' => -1,
            'packing_idr' => 1.5,
            'advertising_idr' => 'invalid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'cogs_idr',
                'packing_idr',
                'advertising_idr',
            ]);

        $this->assertDatabaseCount('vendor_order_profit_costs', 0);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->primary(['role_id', 'user_id']);
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name');
            $table->string('module')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('store_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role');
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('pricing_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('scope');
            $table->string('scope_key')->unique();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('commission_rate_bps')->nullable();
            $table->unsignedSmallInteger('service_fee_rate_bps')->nullable();
            $table->unsignedBigInteger('fixed_fee_idr')->nullable();
            $table->string('fixed_fee_basis', 20)->nullable();
            $table->unsignedSmallInteger('seller_discount_rate_bps')->nullable();
            $table->unsignedSmallInteger('store_voucher_rate_bps')->nullable();
            $table->unsignedSmallInteger('platform_voucher_rate_bps')->nullable();
            $table->unsignedSmallInteger('buyer_service_fee_rate_bps')->nullable();
            $table->unsignedBigInteger('buyer_fixed_fee_per_unit_idr')->nullable();
            $table->unsignedSmallInteger('tax_rate_bps')->nullable();
            $table->string('tax_basis')->nullable();
            $table->timestamps();
        });

        Schema::create('order_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('order_group_number');
            $table->json('pricing_snapshot')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id');
            $table->unsignedBigInteger('store_id');
            $table->string('store_name');
            $table->string('order_number')->unique();
            $table->string('status')->default('pending');
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_order_profit_costs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('updated_by');
            $table->unsignedBigInteger('cogs_idr')->default(0);
            $table->unsignedBigInteger('packing_idr')->default(0);
            $table->unsignedBigInteger('advertising_idr')->default(0);
            $table->timestamps();
        });
    }

    private function createUser(string $email = 'vendor@example.test'): User
    {
        return User::query()->create([
            'name' => 'Test user',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createAdmin(array $permissions = []): User
    {
        $admin = $this->createUser('admin-'.uniqid().'@example.test');
        $role = Role::query()->create([
            'name' => 'admin',
            'display_name' => 'Admin',
        ]);
        $admin->roles()->attach($role);

        foreach ($permissions as $permission) {
            $this->grantPermission($admin, $permission);
        }

        return $admin;
    }

    private function grantPermission(User $user, string $permissionName): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['name' => $permissionName],
            ['display_name' => $permissionName]
        );
        $role = $user->roles()->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->id]);
    }

    private function createStore(User $owner, string $name = 'Test Store'): Store
    {
        return Store::query()->create([
            'owner_id' => $owner->id,
            'name' => $name,
            'slug' => str_replace(' ', '-', strtolower($name)),
            'status' => 'active',
        ]);
    }

    private function createOrder(Store $store, array $overrides = []): Order
    {
        $groupId = DB::table('order_groups')->insertGetId([
            'user_id' => $store->owner_id,
            'order_group_number' => 'GRP-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Order::query()->create([
            'order_group_id' => $groupId,
            'store_id' => $store->id,
            'store_name' => $store->name,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'pending',
            ...$overrides,
        ]);
    }
}
