<?php

namespace Tests\Feature;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerOrderApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_customer_can_filter_search_and_paginate_only_their_orders(): void
    {
        $customer = $this->createCustomer();
        $otherCustomer = $this->createCustomer('other@example.test');
        $store = $this->createStore();

        $matchingOrder = $this->createOrder(
            $this->createOrderGroup($customer),
            $store,
            ['order_number' => 'ORD-ABC-001']
        );
        $this->createOrder(
            $this->createOrderGroup($customer),
            $store,
            [
                'order_number' => 'ORD-ABC-002',
                'status' => OrderStatus::CONFIRMED,
            ]
        );
        $this->createOrder(
            $this->createOrderGroup($otherCustomer),
            $store,
            ['order_number' => 'ORD-ABC-003']
        );

        OrderItem::create([
            'order_id' => $matchingOrder->id,
            'product_name' => 'Snapshot product',
            'quantity' => 2,
            'unit_price' => 12.50,
            'subtotal' => 25,
            'total' => 25,
        ]);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/orders?status=pending&search=abc&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.per_page', 1)
            ->assertJsonPath('data.data.0.order_number', 'ORD-ABC-001')
            ->assertJsonPath('data.data.0.store.name', 'Test Store')
            ->assertJsonPath('data.data.0.items_count', 2)
            ->assertJsonPath('data.data.0.items.0.product_name', 'Snapshot product');
    }

    public function test_customer_with_no_orders_receives_an_empty_paginated_list(): void
    {
        Sanctum::actingAs($this->createCustomer());

        $this->getJson('/api/v1/orders')
            ->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.data', []);
    }

    public function test_customer_can_view_order_detail_without_internal_payment_data(): void
    {
        $customer = $this->createCustomer();
        $orderGroup = $this->createOrderGroup($customer);
        $order = $this->createOrder($orderGroup, $this->createStore());
        $orderGroup->forceFill(['payment_reference' => 'internal-reference'])->save();
        OrderItem::create([
            'order_id' => $order->id,
            'product_name' => 'Snapshot product',
            'product_sku' => 'SKU-1',
            'quantity' => 1,
            'unit_price' => 25,
            'subtotal' => 25,
            'total' => 25,
        ]);

        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.order_group.order_group_number', $orderGroup->order_group_number)
            ->assertJsonPath('data.items.0.product_name', 'Snapshot product')
            ->assertJsonMissingPath('data.order_group.payment_reference');
    }

    public function test_unauthenticated_customer_cannot_list_orders(): void
    {
        $this->getJson('/api/v1/orders')->assertUnauthorized();
        $this->postJson('/api/v1/orders/1/cancel')->assertUnauthorized();
    }

    public function test_customer_cannot_view_or_cancel_another_customers_order(): void
    {
        $owner = $this->createCustomer();
        $intruder = $this->createCustomer('intruder@example.test');
        $order = $this->createOrder(
            $this->createOrderGroup($owner),
            $this->createStore()
        );

        Sanctum::actingAs($intruder);

        $this->getJson("/api/v1/orders/{$order->id}")->assertNotFound();
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertNotFound();
    }

    public function test_customer_can_cancel_an_unpaid_order_and_group_when_all_sibling_orders_are_cancelled(): void
    {
        $customer = $this->createCustomer();
        $group = $this->createOrderGroup($customer);
        $store = $this->createStore();
        $order = $this->createOrder($group, $store);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::CANCELLED->value);

        $this->assertSame(
            OrderStatus::CANCELLED,
            $order->fresh()->status
        );
        $this->assertNotNull($order->fresh()->cancelled_at);
        $this->assertSame(OrderStatus::CANCELLED->value, $group->fresh()->status);
        $this->assertSame(OrderPaymentStatus::UNPAID, $group->fresh()->payment_status);
    }

    public function test_order_group_is_not_cancelled_until_every_sibling_order_is_cancelled(): void
    {
        $customer = $this->createCustomer();
        $group = $this->createOrderGroup($customer);
        $store = $this->createStore();
        $firstOrder = $this->createOrder($group, $store);
        $secondOrder = $this->createOrder(
            $group,
            $store,
            ['order_number' => 'ORDER-SECOND']
        );
        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$firstOrder->id}/cancel")->assertOk();
        $this->assertSame('pending', $group->fresh()->status);

        $this->postJson("/api/v1/orders/{$secondOrder->id}/cancel")->assertOk();
        $this->assertSame(OrderStatus::CANCELLED->value, $group->fresh()->status);
    }

    public function test_customer_cannot_cancel_paid_or_pending_payment_orders(): void
    {
        $customer = $this->createCustomer();
        $store = $this->createStore();
        $paidOrder = $this->createOrder(
            $this->createOrderGroup($customer, [
                'payment_status' => OrderPaymentStatus::PAID,
            ]),
            $store,
            ['payment_status' => OrderPaymentStatus::PAID]
        );
        $pendingOrder = $this->createOrder(
            $this->createOrderGroup($customer, [
                'order_group_number' => 'GROUP-PENDING',
                'payment_status' => OrderPaymentStatus::PENDING,
            ]),
            $store,
            [
                'order_number' => 'ORDER-PENDING',
                'payment_status' => OrderPaymentStatus::PENDING,
            ]
        );
        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$paidOrder->id}/cancel")->assertUnprocessable();
        $this->postJson("/api/v1/orders/{$pendingOrder->id}/cancel")->assertUnprocessable();
        $this->assertSame(OrderStatus::PENDING, $paidOrder->fresh()->status);
        $this->assertSame(OrderStatus::PENDING, $pendingOrder->fresh()->status);
    }

    public function test_order_list_rejects_invalid_filters_and_page_size(): void
    {
        Sanctum::actingAs($this->createCustomer());

        $this->getJson('/api/v1/orders?status=unknown')->assertUnprocessable();
        $this->getJson('/api/v1/orders?per_page=101')->assertUnprocessable();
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

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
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
            $table->string('pricing_status')->default('finalized');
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

    private function createCustomer(string $email = 'customer@example.test'): User
    {
        return User::create([
            'name' => 'Test Customer',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createStore(): Store
    {
        return Store::create(['name' => 'Test Store']);
    }

    private function createOrderGroup(User $customer, array $overrides = []): OrderGroup
    {
        static $groupNumber = 0;

        return OrderGroup::create(array_merge([
            'user_id' => $customer->id,
            'order_group_number' => 'GROUP-'.++$groupNumber,
            'status' => 'pending',
            'payment_status' => OrderPaymentStatus::UNPAID,
            'subtotal' => 25,
            'grand_total' => 25,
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
            'order_number' => 'ORDER-'.++$orderNumber,
            'status' => OrderStatus::PENDING,
            'payment_status' => OrderPaymentStatus::UNPAID,
            'subtotal' => 25,
            'grand_total' => 25,
        ], $overrides));
    }
}
