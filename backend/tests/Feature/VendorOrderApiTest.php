<?php

namespace Tests\Feature;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Store;
use App\Models\StoreMember;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorOrderApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_owner_can_list_store_orders_with_filters_and_customer_item_summary(): void
    {
        $owner = $this->createUser();
        $otherOwner = $this->createUser('other@example.test');
        $store = $this->createStore($owner);
        $secondOwnedStore = $this->createStore($owner, 'Second Store');
        $otherStore = $this->createStore($otherOwner, 'Other Store');
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test')),
            $store,
            ['order_number' => 'VENDOR-ABC-1']
        );
        $secondOwnedOrder = $this->createOrder(
            $this->createOrderGroup($this->createUser('second-buyer@example.test')),
            $secondOwnedStore,
            ['order_number' => 'VENDOR-ABC-SECOND']
        );
        $otherStoreOrder = $this->createOrder(
            $this->createOrderGroup($this->createUser('other-buyer@example.test')),
            $otherStore,
            ['order_number' => 'VENDOR-ABC-2']
        );
        OrderItem::create([
            'order_id' => $order->id,
            'product_name' => 'Test product',
            'quantity' => 3,
            'unit_price' => 10,
            'subtotal' => 30,
            'total' => 30,
        ]);
        $order->forceFill(['created_at' => '2026-01-15 12:00:00'])->save();

        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/vendor/orders?search=abc&store_id={$store->id}&from_date=2026-01-01&to_date=2026-01-31&per_page=1")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.order_number', 'VENDOR-ABC-1')
            ->assertJsonPath('data.data.0.customer.name', 'Test User')
            ->assertJsonPath('data.data.0.items_count', 3)
            ->assertJsonMissing(['order_number' => $otherStoreOrder->order_number]);

        $this->getJson('/api/v1/vendor/orders?search=abc')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonMissing(['order_number' => $otherStoreOrder->order_number]);
        $this->assertNotSame($order->id, $secondOwnedOrder->id);
    }

    public function test_store_owner_can_view_order_detail_without_sensitive_customer_or_payment_fields(): void
    {
        $owner = $this->createUser();
        $customer = $this->createUser('buyer@example.test');
        $store = $this->createStore($owner);
        $order = $this->createOrder(
            $this->createOrderGroup($customer, [
                'payment_reference' => 'internal-payment-reference',
            ]),
            $store
        );

        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/vendor/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Test User')
            ->assertJsonPath('data.shipping_address.city', 'Jakarta')
            ->assertJsonMissingPath('data.customer.email')
            ->assertJsonMissingPath('data.order_group.payment_reference')
            ->assertJsonMissingPath('data.payment');
    }

    public function test_manager_and_staff_active_members_can_access_store_orders(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test')),
            $store
        );
        $order->update(['payment_status' => OrderPaymentStatus::PAID]);
        $order->orderGroup->update(['payment_status' => OrderPaymentStatus::PAID]);

        foreach (['manager', 'staff'] as $role) {
            $member = $this->createUser($role.'@example.test');
            StoreMember::create([
                'store_id' => $store->id,
                'user_id' => $member->id,
                'role' => $role,
                'status' => 'active',
            ]);

            Sanctum::actingAs($member);

            $this->getJson('/api/v1/vendor/orders')
                ->assertOk()
                ->assertJsonPath('data.total', 1);
            $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertOk();
            $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
                'status' => OrderStatus::CONFIRMED->value,
            ])->assertOk()->assertJsonPath('data.status', 'confirmed');
            $order->update(['status' => OrderStatus::PENDING]);
        }
    }

    public function test_inactive_or_unauthorized_members_cannot_access_orders(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test')),
            $store
        );
        $inactive = $this->createUser('inactive@example.test');
        StoreMember::create([
            'store_id' => $store->id,
            'user_id' => $inactive->id,
            'role' => 'staff',
            'status' => 'inactive',
        ]);
        $outsider = $this->createUser('outsider@example.test');

        Sanctum::actingAs($inactive);
        $this->getJson('/api/v1/vendor/orders')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertNotFound();

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertNotFound();
        $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertNotFound();
    }

    public function test_unauthenticated_user_cannot_access_vendor_orders(): void
    {
        $this->getJson('/api/v1/vendor/orders')->assertUnauthorized();
        $this->getJson('/api/v1/vendor/orders/1')->assertUnauthorized();
        $this->patchJson('/api/v1/vendor/orders/1/status', [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertUnauthorized();
    }

    public function test_vendor_can_advance_paid_order_one_valid_status_at_a_time(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $group = $this->createOrderGroup($this->createUser('buyer@example.test'), [
            'payment_status' => OrderPaymentStatus::PAID,
        ]);
        $order = $this->createOrder($group, $store, [
            'payment_status' => OrderPaymentStatus::PAID,
        ]);
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => OrderStatus::PROCESSING->value,
        ])->assertOk()->assertJsonPath('data.status', 'processing');

        $this->assertSame('pending', $group->fresh()->status);
    }

    public function test_vendor_cannot_skip_status_transitions_or_cancel_a_paid_order(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $paidOrder = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test'), [
                'payment_status' => OrderPaymentStatus::PAID,
            ]),
            $store,
            ['payment_status' => OrderPaymentStatus::PAID]
        );
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/vendor/orders/{$paidOrder->id}/status", [
            'status' => OrderStatus::PROCESSING->value,
        ])->assertUnprocessable();
        $this->patchJson("/api/v1/vendor/orders/{$paidOrder->id}/status", [
            'status' => OrderStatus::CANCELLED->value,
        ])->assertUnprocessable();

        $this->assertSame(OrderStatus::PENDING, $paidOrder->fresh()->status);
    }

    public function test_unpaid_online_order_cannot_be_confirmed_or_processed(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test')),
            $store,
            ['payment_method' => 'bank_transfer']
        );
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertUnprocessable();
        $this->assertSame(OrderStatus::PENDING, $order->fresh()->status);
    }

    public function test_cod_can_be_fulfilled_while_pending_but_not_completed_before_collection(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test')),
            $store,
            [
                'payment_method' => 'cod',
                'payment_status' => OrderPaymentStatus::PENDING,
            ]
        );
        Sanctum::actingAs($owner);

        foreach ([
            OrderStatus::CONFIRMED,
            OrderStatus::PROCESSING,
            OrderStatus::SHIPPED,
            OrderStatus::DELIVERED,
        ] as $status) {
            if ($status === OrderStatus::SHIPPED) {
                DB::table('shipments')->insert([
                    'order_id' => $order->id,
                    'status' => 'shipped',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($status === OrderStatus::DELIVERED) {
                DB::table('shipments')
                    ->where('order_id', $order->id)
                    ->update(['status' => 'delivered']);
            }

            $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
                'status' => $status->value,
            ])->assertOk()->assertJsonPath('data.status', $status->value);
        }

        $this->patchJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => OrderStatus::COMPLETED->value,
        ])->assertUnprocessable();
        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
    }

    public function test_vendor_cancellation_only_updates_the_cancelled_order_until_all_siblings_are_cancelled(): void
    {
        $owner = $this->createUser();
        $store = $this->createStore($owner);
        $group = $this->createOrderGroup($this->createUser('buyer@example.test'));
        $firstOrder = $this->createOrder($group, $store);
        $secondOrder = $this->createOrder($group, $store, [
            'order_number' => 'ORDER-SECOND',
        ]);
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/vendor/orders/{$firstOrder->id}/status", [
            'status' => OrderStatus::CANCELLED->value,
        ])->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $firstOrder->fresh()->status);
        $this->assertSame(OrderStatus::PENDING, $secondOrder->fresh()->status);
        $this->assertSame('pending', $group->fresh()->status);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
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
            $table->string('order_group_number');
            $table->string('idempotency_key')->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->string('pricing_status')->default('finalized');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->string('payment_status')->default('unpaid');
            $table->string('status')->default('pending');
            $table->string('payment_method')->nullable();
            $table->string('payment_reference')->nullable();
            $table->json('billing_address')->nullable();
            $table->json('shipping_address')->nullable();
            $table->timestamp('paid_at')->nullable();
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
            $table->decimal('shipping_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->string('shipping_method')->nullable();
            $table->string('tracking_number')->nullable();
            $table->json('shipping_address')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->string('variant_name')->nullable();
            $table->string('variant_sku')->nullable();
            $table->json('variant_attributes')->nullable();
            $table->string('product_image')->nullable();
            $table->decimal('unit_price', 15, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('total', 15, 2)->nullable();
            $table->decimal('unit_weight', 12, 3)->nullable();
            $table->decimal('total_weight', 12, 3)->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_id');
            $table->string('type');
            $table->unsignedInteger('quantity');
            $table->integer('quantity_before');
            $table->integer('quantity_after');
            $table->integer('reserved_quantity_before');
            $table->integer('reserved_quantity_after');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    private function createUser(string $email = 'vendor@example.test'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createStore(User $owner, string $name = 'Test Store'): Store
    {
        return Store::create([
            'owner_id' => $owner->id,
            'name' => $name,
        ]);
    }

    private function createOrderGroup(User $customer, array $overrides = []): OrderGroup
    {
        static $groupNumber = 0;

        return OrderGroup::create(array_merge([
            'user_id' => $customer->id,
            'order_group_number' => 'GROUP-'.(++$groupNumber),
            'status' => 'pending',
            'payment_status' => OrderPaymentStatus::UNPAID,
            'subtotal' => 30,
            'grand_total' => 30,
            'shipping_address' => ['city' => 'Jakarta'],
        ], $overrides));
    }

    private function createOrder(
        OrderGroup $group,
        Store $store,
        array $overrides = []
    ): Order {
        static $orderNumber = 0;

        return Order::create(array_merge([
            'order_group_id' => $group->id,
            'store_id' => $store->id,
            'store_name' => $store->name,
            'order_number' => 'ORDER-'.(++$orderNumber),
            'status' => OrderStatus::PENDING,
            'payment_status' => OrderPaymentStatus::UNPAID,
            'subtotal' => 30,
            'grand_total' => 30,
            'shipping_address' => ['city' => 'Jakarta'],
        ], $overrides));
    }
}
