<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShippingManagementApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_admin_can_manage_shipping_methods_zones_and_rates(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $method = $this->postJson('/api/v1/admin/shipping-methods', [
            'name' => 'Configured Carrier',
            'code' => 'configured-carrier',
            'description' => 'Configured, not externally integrated.',
            'calculation_type' => 'flat',
            'estimate_min_days' => 2,
            'estimate_max_days' => 5,
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'configured-carrier')
            ->json('data.id');

        $this->getJson('/api/v1/admin/shipping-methods')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $method);
        $this->putJson('/api/v1/admin/shipping-methods/'.$method, [
            'name' => 'Configured Carrier Updated',
            'code' => 'configured-carrier',
            'calculation_type' => 'flat',
            'estimate_min_days' => 3,
            'estimate_max_days' => 6,
        ])->assertOk()->assertJsonPath('data.name', 'Configured Carrier Updated');

        $zone = $this->postJson('/api/v1/admin/shipping-zones', [
            'name' => 'Central Zone',
            'country_code' => 'id',
            'province' => 'Example Province',
            'city' => 'Example City',
            'postal_code' => '12345',
            'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.country_code', 'ID')->json('data.id');

        $this->getJson('/api/v1/admin/shipping-zones')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $zone);
        $this->putJson('/api/v1/admin/shipping-zones/'.$zone, [
            'name' => 'Central Zone Updated',
            'country_code' => 'ID',
            'province' => 'Example Province',
            'city' => 'Example City',
            'postal_code' => '12345',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.name', 'Central Zone Updated');

        $rate = $this->postJson('/api/v1/admin/shipping-rates', [
            'shipping_method_id' => $method,
            'shipping_zone_id' => $zone,
            'base_amount' => '125.50',
            'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.base_amount', '125.50')->json('data.id');

        $this->getJson('/api/v1/admin/shipping-rates')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $rate);
        $this->putJson('/api/v1/admin/shipping-rates/'.$rate, [
            'shipping_method_id' => $method,
            'shipping_zone_id' => $zone,
            'base_amount' => '150.75',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.base_amount', '150.75');

        $this->deleteJson('/api/v1/admin/shipping-rates/'.$rate)
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->deleteJson('/api/v1/admin/shipping-zones/'.$zone)
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->deleteJson('/api/v1/admin/shipping-methods/'.$method)
            ->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_weight_rates_require_explicit_product_weight_unit_and_non_overlapping_ranges(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $method = ShippingMethod::query()->create([
            'name' => 'Weight method',
            'code' => 'weight-method',
            'calculation_type' => 'per_weight_unit',
            'is_active' => true,
        ]);
        $zone = ShippingZone::query()->create([
            'name' => 'Weight zone',
            'country_code' => 'ID',
            'province' => 'Example Province',
            'city' => 'Example City',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/admin/shipping-rates', [
            'shipping_method_id' => $method->id,
            'shipping_zone_id' => $zone->id,
            'base_amount' => '10.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('amount_per_weight_unit');

        $payload = [
            'shipping_method_id' => $method->id,
            'shipping_zone_id' => $zone->id,
            'base_amount' => '10.00',
            'amount_per_weight_unit' => '2.50',
            'product_weight_unit' => 'kg',
            'minimum_weight' => '0.00',
            'maximum_weight' => '3.00',
            'is_active' => true,
        ];
        $this->postJson('/api/v1/admin/shipping-rates', $payload)->assertCreated();
        $this->postJson('/api/v1/admin/shipping-rates', [
            ...$payload,
            'minimum_weight' => '2.00',
            'maximum_weight' => '4.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('minimum_weight');
    }

    public function test_vendor_shipment_tracking_is_scoped_and_transitions_sync_order_status(): void
    {
        [$customer, $storeOwner, $order] = $this->createOrderContext();
        Sanctum::actingAs($storeOwner);

        $shipmentId = $this->postJson('/api/v1/vendor/orders/'.$order->id.'/shipment', [
            'carrier_name' => 'Vendor-selected carrier',
            'tracking_number' => 'TRACK-001',
            'description' => 'Packed and ready.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.shipping_method', 'Configured Carrier')
            ->json('data.id');

        $this->patchJson('/api/v1/vendor/shipments/'.$shipmentId, [
            'status' => 'ready_to_ship',
        ])->assertOk()->assertJsonPath('data.status', 'ready_to_ship');
        $this->patchJson('/api/v1/vendor/shipments/'.$shipmentId, [
            'status' => 'shipped',
            'location' => 'Origin facility',
            'tracking_number' => 'TRACK-002',
            'shipping_amount' => '0.01',
        ])->assertOk()->assertJsonPath('data.status', 'shipped');
        $this->assertSame('500.00', $order->fresh()->shipping_amount);
        $this->assertSame('TRACK-002', $order->fresh()->tracking_number);
        $this->assertSame('shipped', $order->fresh()->status->value);

        $this->patchJson('/api/v1/vendor/shipments/'.$shipmentId, [
            'status' => 'delivered',
            'location' => 'Destination',
        ])->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->assertSame('delivered', $order->fresh()->status->value);
        $this->assertDatabaseCount('shipment_events', 4);
        $this->getJson('/api/v1/vendor/shipments')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $shipmentId);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/'.$order->id.'/shipment')
            ->assertOk()
            ->assertJsonPath('data.tracking_number', 'TRACK-002')
            ->assertJsonCount(4, 'data.events');

        $otherCustomer = $this->createUser('different-customer@example.test');
        Sanctum::actingAs($otherCustomer);
        $this->getJson('/api/v1/orders/'.$order->id.'/shipment')->assertNotFound();

        $otherOwner = $this->createUser('different-vendor@example.test');
        Sanctum::actingAs($otherOwner);
        $this->patchJson('/api/v1/vendor/shipments/'.$shipmentId, [
            'status' => 'returned',
        ])->assertNotFound();
    }

    public function test_vendor_cannot_create_a_shipment_for_another_store(): void
    {
        [, , $order] = $this->createOrderContext();
        $otherOwner = $this->createUser('other-store-owner@example.test');
        Sanctum::actingAs($otherOwner);

        $this->postJson('/api/v1/vendor/orders/'.$order->id.'/shipment', [
            'carrier_name' => 'Unauthorized carrier',
        ])->assertNotFound();
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_admin_can_monitor_shipments_with_shipping_view_permission(): void
    {
        $admin = $this->createAdmin(['shipping.view']);
        [, $owner, $order] = $this->createOrderContext();
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/vendor/orders/'.$order->id.'/shipment', [
            'carrier_name' => 'Configured carrier',
        ])->assertCreated();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/shipments')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    private function createAdmin(array $permissions = ['shipping.view', 'shipping.manage']): User
    {
        $user = $this->createUser('admin@example.test');
        $role = Role::query()->create(['name' => 'admin', 'display_name' => 'Admin']);
        $user->roles()->attach($role->id);

        foreach ($permissions as $permissionName) {
            $permission = Permission::query()->create([
                'name' => $permissionName,
                'display_name' => $permissionName,
                'module' => 'Shipping',
            ]);
            $role->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createOrderContext(): array
    {
        $customer = $this->createUser('buyer@example.test');
        $storeOwner = $this->createUser('owner@example.test');
        $store = Store::query()->create([
            'owner_id' => $storeOwner->id,
            'name' => 'Vendor store',
            'status' => 'active',
        ]);
        $method = ShippingMethod::query()->create([
            'name' => 'Configured Carrier',
            'code' => 'configured-carrier',
            'calculation_type' => 'flat',
            'is_active' => true,
        ]);
        $group = OrderGroup::query()->create([
            'user_id' => $customer->id,
            'order_group_number' => 'GROUP-'.uniqid(),
            'subtotal' => '1000.00',
            'shipping_amount' => '500.00',
            'payment_status' => 'paid',
            'status' => 'processing',
            'payment_method' => 'manual',
        ]);
        $order = Order::query()->create([
            'order_group_id' => $group->id,
            'store_id' => $store->id,
            'store_name' => $store->name,
            'order_number' => 'ORDER-'.uniqid(),
            'status' => 'processing',
            'payment_status' => 'paid',
            'payment_method' => 'manual',
            'subtotal' => '1000.00',
            'shipping_amount' => '500.00',
            'shipping_method' => $method->name,
            'shipping_address' => ['city' => 'Example City'],
            'pricing_snapshot' => [
                'shipping' => [
                    'status' => 'quoted',
                    'shipping_method_id' => $method->id,
                    'method_name' => $method->name,
                    'rate_id' => 1,
                    'zone_id' => 1,
                    'calculation_type' => 'flat',
                    'estimate_min_days' => 2,
                    'estimate_max_days' => 5,
                    'buyer_amount_minor' => 50000,
                ],
            ],
        ]);

        return [$customer, $storeOwner, $order];
    }

    private function createUser(string $email): User
    {
        return User::query()->create([
            'name' => 'Test user',
            'email' => $email,
            'password' => 'password',
        ]);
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
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name');
            $table->string('module');
            $table->text('description')->nullable();
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('permission_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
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
        Schema::create('order_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('order_group_number')->unique();
            $table->string('status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('grand_total', 15, 2)->nullable();
            $table->json('shipping_address')->nullable();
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
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('grand_total', 15, 2)->nullable();
            $table->string('shipping_method')->nullable();
            $table->string('tracking_number')->nullable();
            $table->json('shipping_address')->nullable();
            $table->json('pricing_snapshot')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('shipping_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('calculation_type')->default('flat');
            $table->unsignedSmallInteger('estimate_min_days')->nullable();
            $table->unsignedSmallInteger('estimate_max_days')->nullable();
            $table->timestamps();
        });
        Schema::create('shipping_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('country_code', 2);
            $table->string('province');
            $table->string('city');
            $table->string('postal_code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('shipping_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shipping_method_id');
            $table->unsignedBigInteger('shipping_zone_id');
            $table->decimal('base_amount', 15, 2)->default(0);
            $table->decimal('amount_per_weight_unit', 15, 2)->nullable();
            $table->string('product_weight_unit', 2)->nullable();
            $table->decimal('minimum_weight', 12, 2)->nullable();
            $table->decimal('maximum_weight', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('shipping_method_id')->nullable();
            $table->string('shipping_method_name');
            $table->string('carrier_name')->nullable();
            $table->string('tracking_number')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('estimate_min_days')->nullable();
            $table->unsignedSmallInteger('estimate_max_days')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shipment_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('shipment_id');
            $table->string('status');
            $table->string('description')->nullable();
            $table->string('location')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });
    }
}
