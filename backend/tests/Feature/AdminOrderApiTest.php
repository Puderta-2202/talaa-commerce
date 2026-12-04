<?php

namespace Tests\Feature;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrderApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_admin_can_list_all_orders_and_filter_results(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.view']);
        $customer = $this->createUser('customer@example.test');
        $store = $this->createStore('Store One');
        $otherStore = $this->createStore('Store Two');
        $group = $this->createOrderGroup($customer, [
            'order_group_number' => 'GROUP-ADMIN-1',
            'payment_status' => OrderPaymentStatus::PAID,
        ]);
        $matchingOrder = $this->createOrder($group, $store, [
            'order_number' => 'ADMIN-ORDER-001',
            'status' => OrderStatus::CONFIRMED,
            'payment_status' => OrderPaymentStatus::PAID,
        ]);
        $matchingOrder->forceFill(['created_at' => '2026-02-05 10:00:00'])->save();
        $otherOrder = $this->createOrder(
            $this->createOrderGroup($this->createUser('other-customer@example.test')),
            $otherStore,
            [
                'order_number' => 'ADMIN-ORDER-002',
            ]
        );
        $otherOrder->forceFill(['created_at' => '2026-02-07 10:00:00'])->save();

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/orders?status=confirmed&payment_status=paid&store_id={$store->id}&customer_id={$customer->id}&search=admin-order&from_date=2026-02-01&to_date=2026-02-06&sort=oldest&per_page=1")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.order_number', 'ADMIN-ORDER-001')
            ->assertJsonPath('data.data.0.order_group_number', 'GROUP-ADMIN-1')
            ->assertJsonPath('data.data.0.customer.name', 'Test User')
            ->assertJsonPath('data.data.0.store.name', 'Store One')
            ->assertJsonPath('data.data.0.payment_status', 'paid');

        $this->getJson('/api/v1/admin/orders?sort=oldest')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.order_number', $matchingOrder->order_number)
            ->assertJsonPath('data.data.1.order_number', $otherOrder->order_number);
    }

    public function test_admin_can_view_order_and_order_group_details_without_internal_payment_payloads(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.view']);
        $customer = $this->createUser('customer@example.test');
        $store = $this->createStore('Store One');
        $otherStore = $this->createStore('Store Two');
        $group = $this->createOrderGroup($customer, [
            'payment_reference' => 'internal-reference',
        ]);
        $order = $this->createOrder($group, $store);
        $siblingOrder = $this->createOrder($group, $otherStore, [
            'order_number' => 'ORDER-SIBLING',
            'payment_method' => 'cod',
            'payment_status' => OrderPaymentStatus::PENDING,
        ]);
        $codMethod = PaymentMethod::create([
            'code' => 'cod',
            'name' => 'Cash on Delivery',
            'type' => 'cod',
        ]);
        Payment::create([
            'order_id' => $siblingOrder->id,
            'payment_method_id' => $codMethod->id,
            'payment_number' => 'PAYMENT-COD-1',
            'amount' => 100,
            'currency' => 'IDR',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.email', 'customer@example.test')
            ->assertJsonPath('data.order_group_orders.1.order_number', $siblingOrder->order_number)
            ->assertJsonMissingPath('data.order_group.payment_reference')
            ->assertJsonMissingPath('data.payments.0.transactions.0.request_payload');

        $this->getJson('/api/v1/admin/order-groups')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.orders_count', 2);

        $this->getJson("/api/v1/admin/order-groups/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.order_group_number', $group->order_group_number)
            ->assertJsonPath('data.orders.1.store.name', 'Store Two')
            ->assertJsonPath('data.orders.1.payments.0.payment_method.code', 'cod')
            ->assertJsonMissingPath('data.payment_reference');
    }

    public function test_status_management_requires_admin_role_and_separate_manage_permission(): void
    {
        $adminViewOnly = $this->createUserWithRole('admin', ['orders.view']);
        $vendor = $this->createUserWithRole('vendor', ['orders.view', 'orders.manage']);
        $customer = $this->createUserWithRole('customer', ['orders.view', 'orders.manage']);
        $store = $this->createStore('Test Store');
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test'), [
                'payment_status' => OrderPaymentStatus::PAID,
            ]),
            $store,
            ['payment_status' => OrderPaymentStatus::PAID]
        );

        Sanctum::actingAs($adminViewOnly);
        $this->getJson('/api/v1/admin/orders')->assertOk();
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertForbidden();

        foreach ([$vendor, $customer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/orders')->assertForbidden();
            $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
                'status' => OrderStatus::CONFIRMED->value,
            ])->assertForbidden();
        }

        $adminWithoutPermission = $this->createUserWithRole('admin', []);
        Sanctum::actingAs($adminWithoutPermission);
        $this->getJson('/api/v1/admin/orders')->assertForbidden();
    }

    public function test_admin_with_manage_permission_can_update_a_valid_order_status(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.manage']);
        $store = $this->createStore('Test Store');
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test'), [
                'payment_status' => OrderPaymentStatus::PAID,
            ]),
            $store,
            ['payment_status' => OrderPaymentStatus::PAID]
        );

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->assertSame(OrderStatus::CONFIRMED, $order->fresh()->status);
    }

    public function test_admin_cannot_skip_status_or_cancel_a_paid_order_without_refund(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.manage']);
        $store = $this->createStore('Test Store');
        $order = $this->createOrder(
            $this->createOrderGroup($this->createUser('buyer@example.test'), [
                'payment_status' => OrderPaymentStatus::PAID,
            ]),
            $store,
            ['payment_status' => OrderPaymentStatus::PAID]
        );

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => OrderStatus::PROCESSING->value,
        ])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => OrderStatus::CANCELLED->value,
        ])->assertUnprocessable();

        $this->assertSame(OrderStatus::PENDING, $order->fresh()->status);
    }

    public function test_admin_respects_online_and_cod_payment_rules(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.manage']);
        $store = $this->createStore('Test Store');
        $customer = $this->createUser('buyer@example.test');
        $onlineOrder = $this->createOrder(
            $this->createOrderGroup($customer),
            $store,
            ['payment_method' => 'bank_transfer']
        );
        $codOrder = $this->createOrder(
            $this->createOrderGroup($customer, [
                'order_group_number' => 'GROUP-COD',
            ]),
            $store,
            [
                'order_number' => 'ORDER-COD',
                'payment_method' => 'cod',
                'payment_status' => OrderPaymentStatus::PENDING,
            ]
        );
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/orders/{$onlineOrder->id}/status", [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertUnprocessable();

        foreach ([
            OrderStatus::CONFIRMED,
            OrderStatus::PROCESSING,
            OrderStatus::SHIPPED,
            OrderStatus::DELIVERED,
        ] as $status) {
            if ($status === OrderStatus::SHIPPED) {
                DB::table('shipments')->insert([
                    'order_id' => $codOrder->id,
                    'status' => 'shipped',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($status === OrderStatus::DELIVERED) {
                DB::table('shipments')
                    ->where('order_id', $codOrder->id)
                    ->update(['status' => 'delivered']);
            }

            $this->patchJson("/api/v1/admin/orders/{$codOrder->id}/status", [
                'status' => $status->value,
            ])->assertOk()->assertJsonPath('data.status', $status->value);
        }

        $this->patchJson("/api/v1/admin/orders/{$codOrder->id}/status", [
            'status' => OrderStatus::COMPLETED->value,
        ])->assertUnprocessable();
    }

    public function test_admin_status_change_does_not_change_other_order_in_the_same_group(): void
    {
        $admin = $this->createUserWithRole('admin', ['orders.manage']);
        $customer = $this->createUser('buyer@example.test');
        $store = $this->createStore('Store One');
        $otherStore = $this->createStore('Store Two');
        $group = $this->createOrderGroup($customer);
        $order = $this->createOrder($group, $store);
        $sibling = $this->createOrder($group, $otherStore, [
            'order_number' => 'ORDER-SIBLING',
        ]);
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => OrderStatus::CANCELLED->value,
        ])->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        $this->assertSame(OrderStatus::PENDING, $sibling->fresh()->status);
        $this->assertSame('pending', $group->fresh()->status);
    }

    public function test_unauthenticated_user_is_rejected_from_admin_endpoints(): void
    {
        $this->getJson('/api/v1/admin/orders')->assertUnauthorized();
        $this->getJson('/api/v1/admin/order-groups')->assertUnauthorized();
        $this->patchJson('/api/v1/admin/orders/1/status', [
            'status' => OrderStatus::CONFIRMED->value,
        ])->assertUnauthorized();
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
            $table->string('display_name')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->string('module')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('permission_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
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
            $table->timestamp('paid_at')->nullable();
            $table->json('billing_address')->nullable();
            $table->json('shipping_address')->nullable();
            $table->text('notes')->nullable();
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
            $table->string('name');
            $table->string('type');
            $table->timestamps();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_number');
            $table->decimal('amount', 15, 2);
            $table->string('currency');
            $table->string('status');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->string('transaction_number');
            $table->string('type');
            $table->string('status');
            $table->decimal('amount', 15, 2);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->string('refund_number');
            $table->decimal('amount', 15, 2);
            $table->text('reason')->nullable();
            $table->string('status');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    private function createUser(string $email = 'test@example.test'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createUserWithRole(string $roleName, array $permissionNames): User
    {
        $user = $this->createUser($roleName.'-'.uniqid().'@example.test');
        $role = Role::create(['name' => $roleName]);
        $user->roles()->attach($role->id);

        foreach ($permissionNames as $permissionName) {
            $permission = Permission::firstOrCreate(
                ['name' => $permissionName],
                ['display_name' => $permissionName, 'module' => 'Orders']
            );
            $role->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createStore(string $name): Store
    {
        return Store::create(['name' => $name]);
    }

    private function createOrderGroup(User $customer, array $overrides = []): OrderGroup
    {
        static $groupNumber = 0;

        return OrderGroup::create(array_merge([
            'user_id' => $customer->id,
            'order_group_number' => 'GROUP-'.(++$groupNumber),
            'status' => 'pending',
            'payment_status' => OrderPaymentStatus::UNPAID,
            'subtotal' => 100,
            'grand_total' => 100,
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
            'subtotal' => 100,
            'grand_total' => 100,
        ], $overrides));
    }
}
