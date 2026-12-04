<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\PricingPolicy;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use App\Models\Voucher;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Payment\Gateways\PaymentGatewayRegistry;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Payment\Services\PaymentRefundService;
use App\Modules\Payment\Services\PaymentService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakePaymentGatewayAdapter;
use Tests\TestCase;

class OrderCreationApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_guest_cannot_create_orders(): void
    {
        $this->postJson('/api/v1/checkout/complete', [], [
            'Idempotency-Key' => 'guest-checkout-0001',
        ])->assertUnauthorized();
    }

    public function test_platform_percentage_voucher_is_previewed_without_redemption_and_snapshotted_on_checkout(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore('Promo Platform Store');
        $product = $this->createProduct($store, ['price' => '100.00']);
        $inventory = $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $voucher = $this->createVoucher([
            'code' => 'HALFOFFCAP',
            'discount_type' => 'percentage',
            'discount_value_bps' => 7500,
            'maximum_discount_minor' => 5000,
            'usage_limit' => 3,
            'per_user_usage_limit' => 1,
        ], ['store_ids' => [$store->id]]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => 'halfoffcap'])
            ->assertOk()
            ->assertJsonPath('data.totals.discount.amount', '50.00')
            ->assertJsonPath('data.totals.discount.platform_funded_minor', 5000)
            ->assertJsonPath('data.totals.discount.voucher.sponsor', 'platform')
            ->assertJsonPath('data.stores.0.discount.amount', '50.00');
        $this->assertDatabaseCount('voucher_redemptions', 0);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);

        $response = $this->complete([
            'voucher_code' => 'halfoffcap',
            'discount_amount' => '0.01',
            'voucher_discount_minor' => 1,
        ], 'platform-voucher-01')
            ->assertCreated()
            ->assertJsonPath('data.discount_amount', '50.00')
            ->assertJsonPath('data.voucher.sponsor', 'platform')
            ->assertJsonPath('data.voucher.discount_minor', 5000)
            ->assertJsonPath('data.orders.0.seller_settlement_amount', '100.00');

        $group = OrderGroup::query()->with('orders.items')->findOrFail($response->json('data.id'));
        $item = $group->orders->first()->items->first();
        $this->assertSame(5000, $item->pricing_snapshot['platform_promotion_minor']);
        $this->assertSame('HALFOFFCAP', $group->pricing_snapshot['voucher']['code']);
        $this->assertSame(5000, $group->pricing_snapshot['voucher']['platform_funded_minor']);
        $voucher->update(['discount_value_bps' => 9000]);
        $this->assertSame('50.00', $group->fresh()->discount_amount);
        $this->assertSame(7500, $group->fresh()->pricing_snapshot['voucher']['discount_value_bps']);
        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => $voucher->id,
            'order_group_id' => $group->id,
            'discount_minor' => 5000,
            'seller_funded_minor' => 0,
            'platform_funded_minor' => 5000,
        ]);
    }

    public function test_platform_fixed_voucher_is_limited_to_its_configured_store_in_multi_store_checkout(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeA = $this->createStore('Promo Store A');
        $storeB = $this->createStore('Promo Store B');
        $productA = $this->createProduct($storeA, ['price' => '100.00']);
        $productB = $this->createProduct($storeB, ['price' => '100.00']);
        $this->createInventory($productA, 5);
        $this->createInventory($productB, 5);
        $this->createCartItem($cart, $productA, 1);
        $this->createCartItem($cart, $productB, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $this->createVoucher([
            'code' => 'STOREA100',
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 10000,
        ], ['store_ids' => [$storeA->id]]);
        Sanctum::actingAs($customer);

        $response = $this->complete(['voucher_code' => 'STOREA100'], 'multi-voucher-01')
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '200.00')
            ->assertJsonPath('data.discount_amount', '100.00')
            ->assertJsonCount(2, 'data.orders');

        $orders = Order::query()->where('order_group_id', $response->json('data.id'))
            ->orderBy('store_id')
            ->get();
        $this->assertSame('100.00', $orders[0]->discount_amount);
        $this->assertSame('0.00', $orders[1]->discount_amount);
        $this->assertSame(10000, $orders[0]->pricing_snapshot['voucher']['platform_funded_minor']);
        $this->assertNull($orders[1]->pricing_snapshot['voucher']);
        $this->assertSame(['100.00', '100.00'], $orders->pluck('seller_settlement_amount')->all());
    }

    public function test_product_scoped_platform_voucher_only_discounts_eligible_items(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore('Product Scope Store');
        $eligible = $this->createProduct($store, ['price' => '100.00']);
        $ineligible = $this->createProduct($store, ['price' => '100.00']);
        foreach ([$eligible, $ineligible] as $product) {
            $this->createInventory($product, 5);
            $this->createCartItem($cart, $product, 1);
        }
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $this->createVoucher([
            'code' => 'PRODUCTONLY',
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 10000,
        ], ['product_ids' => [$eligible->id]]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => 'PRODUCTONLY'])
            ->assertOk()
            ->assertJsonPath('data.totals.discount.amount', '100.00')
            ->assertJsonPath('data.stores.0.items.0.discount_amount', '100.00')
            ->assertJsonPath('data.stores.0.items.1.discount_amount', '0.00');
    }

    public function test_seller_voucher_is_store_scoped_and_reduces_only_seller_settlement(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeA = $this->createStore('Seller Promo A');
        $storeB = $this->createStore('Seller Promo B');
        $productA = $this->createProduct($storeA, ['price' => '100.00']);
        $productB = $this->createProduct($storeB, ['price' => '100.00']);
        $this->createInventory($productA, 5);
        $this->createInventory($productB, 5);
        $this->createCartItem($cart, $productA, 1);
        $this->createCartItem($cart, $productB, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $voucher = $this->createVoucher([
            'code' => 'SELLERA20',
            'sponsor' => 'seller',
            'store_id' => $storeA->id,
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 2000,
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete(['voucher_code' => 'SELLERA20'], 'seller-voucher-01')
            ->assertCreated()
            ->assertJsonPath('data.discount_amount', '20.00')
            ->assertJsonPath('data.voucher.seller_funded_minor', 2000);

        $orders = Order::query()->where('order_group_id', $response->json('data.id'))
            ->orderBy('store_id')
            ->get();
        $this->assertSame('72.00', $orders[0]->seller_settlement_amount);
        $this->assertSame('90.00', $orders[1]->seller_settlement_amount);
        $this->assertSame(2000, $orders[0]->pricing_snapshot['voucher']['seller_funded_minor']);
        $this->assertNull($orders[1]->pricing_snapshot['voucher']);
        $this->assertSame(2000, $orders[0]->pricing_snapshot['seller']['seller_funded_discount_minor']);
        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => Voucher::query()->where('code', 'SELLERA20')->value('id'),
            'seller_funded_minor' => 2000,
            'platform_funded_minor' => 0,
        ]);

        Sanctum::actingAs(User::query()->findOrFail($storeA->owner_id));
        $this->getJson('/api/v1/vendor/settlement-estimates')
            ->assertOk()
            ->assertJsonPath('totals.estimated_settlement_idr', 72)
            ->assertJsonPath('totals.seller_funded_discount_idr', 20)
            ->assertJsonPath('data.data.0.estimated_profit_idr', 72);
        $storeOwner = User::query()->findOrFail($storeA->owner_id);
        $this->assignRole($storeOwner, 'vendor', ['vouchers.view']);
        $this->getJson('/api/v1/vendor/stores/'.$storeA->id.'/vouchers/'.$voucher->id.'/redemptions')
            ->assertOk()
            ->assertJsonPath('data.data.0.seller_funded_minor', 2000);
        $this->getJson('/api/v1/vendor/stores/'.$storeB->id.'/vouchers/'.$voucher->id.'/redemptions')
            ->assertNotFound();
    }

    public function test_voucher_usage_is_not_duplicated_by_idempotent_replay_and_is_rechecked_for_new_checkouts(): void
    {
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $store = $this->createStore('Single Use Store');
        $voucher = $this->createVoucher([
            'code' => 'ONEONLY',
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 1000,
            'usage_limit' => 1,
            'per_user_usage_limit' => 1,
        ], ['store_ids' => [$store->id]]);
        $customer = $this->createUser();
        $this->prepareSimpleCart($customer, $store);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $first = $this->complete(['voucher_code' => 'ONEONLY'], 'same-voucher-key')
            ->assertCreated();
        $this->complete(['voucher_code' => 'oneonly'], 'same-voucher-key')
            ->assertOk()
            ->assertJsonPath('idempotent_replay', true)
            ->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertDatabaseCount('voucher_redemptions', 1);

        $otherCustomer = $this->createUser('other-voucher@example.test');
        $this->prepareSimpleCart($otherCustomer, $store);
        Sanctum::actingAs($otherCustomer);
        $this->complete(['voucher_code' => 'ONEONLY'], 'second-voucher-key')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');
        $this->assertDatabaseCount('voucher_redemptions', 1);
    }

    public function test_voucher_period_minimum_purchase_and_per_user_limit_are_revalidated(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore('Rule Check Store');
        $product = $this->createProduct($store, ['price' => '100.00']);
        $this->createInventory($product, 10);
        $this->createCartItem($cart, $product, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $voucher = $this->createVoucher([
            'code' => 'LIMITEDUSER',
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 1000,
            'minimum_purchase_minor' => 10001,
            'usage_limit' => 5,
            'per_user_usage_limit' => 1,
        ], ['store_ids' => [$store->id]]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => $voucher->code])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');
        $voucher->update([
            'minimum_purchase_minor' => 0,
            'min_eligible_items' => 2,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);
        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => $voucher->code])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');
        $voucher->update([
            'min_eligible_items' => 1,
            'starts_at' => now()->addDay(),
        ]);
        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => $voucher->code])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');
        $voucher->update([
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);
        $this->postJson('/api/v1/checkout/preview', ['voucher_code' => $voucher->code])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');

        $voucher->update([
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);
        $this->complete(['voucher_code' => $voucher->code], 'per-user-first')
            ->assertCreated();
        $this->createCartItem($cart, $product, 1);
        $this->complete(['voucher_code' => $voucher->code], 'per-user-second')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_code');
        $this->assertDatabaseCount('voucher_redemptions', 1);
    }

    public function test_voucher_checkout_failure_rolls_back_order_inventory_and_redemption(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $store = $this->createStore('Rollback Promo Store');
        $product = $this->createProduct($store, ['price' => '100.00']);
        $inventory = $this->createInventory($product, 5);
        $cart = $this->createCart($customer);
        $this->createCartItem($cart, $product, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        $this->createVoucher([
            'code' => 'ROLLBACK',
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 500,
        ], ['store_ids' => [$store->id]]);
        $this->mock(InventoryService::class)
            ->shouldReceive('reserveStock')
            ->once()
            ->andThrow(new \RuntimeException('Simulated reservation failure.'));
        Sanctum::actingAs($customer);

        $this->withoutExceptionHandling();
        try {
            $this->complete(['voucher_code' => 'ROLLBACK'], 'voucher-rollback-key');
            $this->fail('The simulated reservation failure should be thrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated reservation failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('voucher_redemptions', 0);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_admin_and_seller_voucher_apis_apply_permissions_and_store_limits(): void
    {
        $admin = $this->createUser('voucher-admin@example.test');
        $this->assignRole($admin, 'admin', ['vouchers.view', 'vouchers.manage']);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/admin/voucher-settings', [
            'max_seller_percentage_bps' => 2000,
            'max_seller_fixed_discount_minor' => 50000,
            'max_seller_maximum_discount_minor' => 50000,
            'max_seller_duration_days' => 30,
            'max_active_seller_vouchers_per_store' => 2,
            'max_seller_usage_limit' => 100,
            'max_seller_per_user_usage_limit' => 2,
        ])->assertOk();

        $platformStore = $this->createStore('Platform Scoped Store');
        $platformResponse = $this->postJson('/api/v1/admin/vouchers', [
            ...$this->voucherPayload('ADMINSAVE'),
            'discount_type' => 'percentage',
            'discount_value_bps' => 1000,
            'maximum_discount_minor' => 5000,
            'store_ids' => [$platformStore->id],
        ])->assertCreated()
            ->assertJsonPath('data.code', 'ADMINSAVE')
            ->assertJsonPath('data.sponsor', 'platform');
        $this->getJson('/api/v1/admin/vouchers')->assertOk()
            ->assertJsonPath('data.data.0.id', $platformResponse->json('data.id'));
        $this->getJson('/api/v1/admin/voucher-analytics')->assertOk()
            ->assertJsonPath('data.data.0.redemptions_count', 0);
        $this->postJson('/api/v1/admin/vouchers', [
            ...$this->voucherPayload('adminsave'),
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 1000,
            'store_ids' => [$platformStore->id],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $seller = $this->createUser('voucher-seller@example.test');
        $this->assignRole($seller, 'vendor', ['vouchers.view', 'vouchers.manage']);
        $sellerStore = $this->createStore('Seller Owned Promo', ['owner_id' => $seller->id]);
        $foreignStore = $this->createStore('Foreign Promo Store');
        Sanctum::actingAs($seller);

        $payload = [
            ...$this->voucherPayload('SELLERSAVE'),
            'discount_type' => 'fixed_amount',
            'discount_value_minor' => 2500,
            'usage_limit' => 10,
            'per_user_usage_limit' => 1,
        ];
        $this->postJson('/api/v1/vendor/stores/'.$sellerStore->id.'/vouchers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.sponsor', 'seller')
            ->assertJsonPath('data.store_id', $sellerStore->id);
        $this->postJson('/api/v1/vendor/stores/'.$foreignStore->id.'/vouchers', $payload)
            ->assertNotFound();
        $this->postJson('/api/v1/vendor/stores/'.$sellerStore->id.'/vouchers', [
            ...$this->voucherPayload('TOOHIGH'),
            'discount_type' => 'percentage',
            'discount_value_bps' => 2500,
            'maximum_discount_minor' => 5000,
            'usage_limit' => 10,
            'per_user_usage_limit' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('discount_value_bps');

        Sanctum::actingAs($admin);
        $this->deleteJson('/api/v1/admin/vouchers/'.$platformResponse->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_checkout_requires_the_authenticated_users_cart_and_owned_address(): void
    {
        $customer = $this->createUser();
        $otherCustomer = $this->createUser('other@example.test');
        $this->createAddress($otherCustomer, ['is_default' => true]);
        $this->createCart($otherCustomer);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('order_groups', 0);

        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $foreignAddress = Address::query()->where('user_id', $otherCustomer->id)->firstOrFail();

        $this->complete()->assertUnprocessable()->assertJsonValidationErrors('address_id');
        $this->complete(['address_id' => $foreignAddress->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address_id');
        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_order_creation_uses_default_address_and_persists_price_and_address_snapshots(): void
    {
        $customer = $this->createUser();
        $address = $this->createAddress($customer, [
            'recipient_name' => 'Original Recipient',
            'is_default' => true,
        ]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['price' => '12.35']);
        $inventory = $this->createInventory($product, 8, 2);
        $this->createCartItem($cart, $product, 3);
        $paymentMethod = $this->createPaymentMethod(['code' => 'cod', 'type' => 'cod']);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated()
            ->assertJsonPath('data.pricing_status', 'awaiting_tax_configuration')
            ->assertJsonPath('data.subtotal', '37.05')
            ->assertJsonPath('data.shipping_amount', '0.00')
            ->assertJsonPath('data.tax_amount', null)
            ->assertJsonPath('data.grand_total', null)
            ->assertJsonPath('data.payment', null)
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.shipping_address.recipient_name', 'Original Recipient')
            ->assertJsonPath('data.orders.0.items.0.unit_price', '12.35')
            ->assertJsonPath('data.buyer_pricing.shipping.status', 'quoted')
            ->assertJsonPath('data.orders.0.items.0.buyer_pricing.seller_discount_minor', 0);

        $group = OrderGroup::query()->with('orders.items')->findOrFail($response->json('data.id'));
        $order = $group->orders->first();
        $item = $order->items->first();

        $address->update(['recipient_name' => 'Changed Recipient']);
        $product->update(['price' => '99.99']);

        $this->assertSame('Original Recipient', $group->fresh()->shipping_address['recipient_name']);
        $this->assertSame('Original Recipient', $order->fresh()->shipping_address['recipient_name']);
        $this->assertSame('12.35', $item->fresh()->unit_price);
        $this->assertSame('37.05', $group->subtotal);
        $this->assertSame('37.05', $order->subtotal);
        $this->assertSame('32.60', $order->seller_settlement_amount);
        $this->assertSame(3260, $order->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame(371, $item->pricing_snapshot['commission_minor']);
        $this->assertSame(74, $item->pricing_snapshot['service_fee_minor']);
        $this->assertSame(8, $inventory->fresh()->quantity);
        $this->assertSame(5, $inventory->fresh()->reserved_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('type', 'reservation')->count());
        $this->assertSame('order', InventoryMovement::query()->first()->reference_type);
        $this->assertSame($order->id, InventoryMovement::query()->first()->reference_id);
        $this->assertDatabaseCount('cart_items', 0);
        $this->assertSame($paymentMethod->code, $group->payment_method);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_checkout_creates_one_group_with_orders_separated_by_store(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $firstStore = $this->createStore('Store A');
        $secondStore = $this->createStore('Store B');
        $firstProduct = $this->createProduct($firstStore, [
            'sku' => 'A-1',
            'price' => '10.10',
        ]);
        $secondProduct = $this->createProduct($firstStore, [
            'sku' => 'A-2',
            'price' => '5.25',
        ]);
        $thirdProduct = $this->createProduct($secondStore, [
            'sku' => 'B-1',
            'price' => '3.50',
        ]);

        foreach ([$firstProduct, $secondProduct, $thirdProduct] as $product) {
            $this->createInventory($product, 20);
        }

        $this->createCartItem($cart, $firstProduct, 2);
        $this->createCartItem($cart, $secondProduct, 1);
        $this->createCartItem($cart, $thirdProduct, 3);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated()
            ->assertJsonCount(2, 'data.orders')
            ->assertJsonPath('data.subtotal', '35.95')
            ->assertJsonPath('data.orders.0.store_id', $firstStore->id)
            ->assertJsonPath('data.orders.0.subtotal', '25.45')
            ->assertJsonCount(2, 'data.orders.0.items')
            ->assertJsonPath('data.orders.1.store_id', $secondStore->id)
            ->assertJsonPath('data.orders.1.subtotal', '10.50')
            ->assertJsonCount(1, 'data.orders.1.items');

        $this->assertSame(1, OrderGroup::query()->count());
        $this->assertSame(2, Order::query()->count());
        $this->assertSame(3, OrderItem::query()->count());
        $this->assertSame(3, InventoryMovement::query()->where('type', 'reservation')->count());
    }

    public function test_shipping_is_priced_per_order_snapshotted_and_never_uses_client_amount(): void
    {
        $customer = $this->createUser();
        $address = $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeA = $this->createStore('Shipping A');
        $storeB = $this->createStore('Shipping B');
        $productA = $this->createProduct($storeA, ['price' => '100.00']);
        $productB = $this->createProduct($storeB, ['price' => '100.00']);
        $this->createInventory($productA, 5);
        $this->createInventory($productB, 5);
        $this->createCartItem($cart, $productA, 1);
        $this->createCartItem($cart, $productB, 1);
        $this->createPaymentMethod();
        $shippingMethod = ShippingMethod::query()->create([
            'name' => 'Database priced',
            'code' => 'database-priced',
            'calculation_type' => 'flat',
            'is_active' => true,
        ]);
        $zone = ShippingZone::query()->create([
            'name' => 'Exact destination',
            'country_code' => $address->country_code,
            'province' => $address->province,
            'city' => $address->city,
            'postal_code' => $address->postal_code,
            'is_active' => true,
        ]);
        $rate = ShippingRate::query()->create([
            'shipping_method_id' => $shippingMethod->id,
            'shipping_zone_id' => $zone->id,
            'base_amount' => '12.50',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete([
            'shipping_method_ids' => [
                $storeA->id => $shippingMethod->id,
                $storeB->id => $shippingMethod->id,
            ],
            'shipping_amount' => '0.01',
        ])->assertCreated()
            ->assertJsonPath('data.shipping_amount', '25.00')
            ->assertJsonCount(2, 'data.orders');

        $group = OrderGroup::query()->with('orders')->findOrFail($response->json('data.id'));
        $orders = $group->orders->keyBy('store_id');
        $this->assertSame('12.50', $orders[$storeA->id]->shipping_amount);
        $this->assertSame('12.50', $orders[$storeB->id]->shipping_amount);
        $this->assertSame(1250, $orders[$storeA->id]->pricing_snapshot['shipping']['buyer_amount_minor']);
        $this->assertSame(2500, $group->pricing_snapshot['buyer']['shipping_minor']);
        $this->assertSame('88.00', $orders[$storeA->id]->seller_settlement_amount);

        $rate->update(['base_amount' => '999.99']);
        $this->assertSame('12.50', $orders[$storeA->id]->fresh()->shipping_amount);
        $this->assertSame(1250, $orders[$storeA->id]->fresh()->pricing_snapshot['shipping']['buyer_amount_minor']);
    }

    public function test_fixed_fee_per_unit_scales_by_quantity_across_multi_store_orders(): void
    {
        [$response, $stores, $products] = $this->completeFixedFeeCheckout([
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => 'per_unit',
        ]);
        $group = OrderGroup::query()->with('orders.items')->findOrFail($response->json('data.id'));
        $orders = $group->orders->keyBy('store_id');
        $orderA = $orders->get($stores['a']->id);
        $orderB = $orders->get($stores['b']->id);

        $this->assertSame(750000, $orderA->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(375000, $orderB->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame('per_unit', $orderA->pricing_snapshot['seller']['fixed_fee_basis']);
        $this->assertSame(1125000, $group->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(5250000, $orderA->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame(2625000, $orderB->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame(750000, $orderA->items->sum(
            fn (OrderItem $item): int => $item->pricing_snapshot['fixed_fee_minor']
        ));
        $this->assertSame(375000, $orderB->items->sum(
            fn (OrderItem $item): int => $item->pricing_snapshot['fixed_fee_minor']
        ));
        $this->assertSame($products['a1']->id, $orderA->items->first()->product_id);
    }

    public function test_fixed_fee_per_order_is_charged_once_for_a_single_store_checkout(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $products = [
            $this->createProduct($store, ['price' => '10000.00']),
            $this->createProduct($store, ['sku' => 'SINGLE-2', 'price' => '10000.00']),
        ];
        foreach ($products as $product) {
            $this->createInventory($product, 10);
        }
        $this->createCartItem($cart, $products[0], 2);
        $this->createCartItem($cart, $products[1], 4);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => 'per_order',
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated()
            ->assertJsonCount(1, 'data.orders');
        $order = Order::query()->findOrFail($response->json('data.orders.0.id'));

        $this->assertSame(125000, $order->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(5875000, $order->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame('58750.00', $order->seller_settlement_amount);
        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_fixed_fee_per_order_is_charged_once_for_each_store_order_and_snapshotted(): void
    {
        [$response, $stores, , $policy] = $this->completeFixedFeeCheckout([
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => 'per_order',
        ]);
        $group = OrderGroup::query()->with('orders.items')->findOrFail($response->json('data.id'));
        $orders = $group->orders->keyBy('store_id');
        $orderA = $orders->get($stores['a']->id);
        $orderB = $orders->get($stores['b']->id);

        $this->assertSame(125000, $orderA->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(125000, $orderB->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(250000, $group->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(5875000, $orderA->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame(2875000, $orderB->pricing_snapshot['seller']['settlement_minor']);
        $this->assertSame('per_order', $orderA->pricing_snapshot['seller']['fixed_fee_basis']);
        $this->assertSame(0, $orderA->items->sum(
            fn (OrderItem $item): int => $item->pricing_snapshot['fixed_fee_minor']
        ));

        $policy->update([
            'fixed_fee_idr' => 9000,
            'fixed_fee_basis' => 'per_unit',
        ]);
        $this->assertSame(125000, $orderA->fresh()->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(125000, $orderB->fresh()->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame('per_order', $orderA->fresh()->pricing_snapshot['seller']['fixed_fee_basis']);
        $this->assertSame('58750.00', $orderA->fresh()->seller_settlement_amount);
    }

    public function test_fixed_fee_per_checkout_is_snapshotted_once_and_never_deducted_from_seller_orders(): void
    {
        [$response, $stores] = $this->completeFixedFeeCheckout([
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => 'per_checkout',
        ]);
        $group = OrderGroup::query()->with('orders')->findOrFail($response->json('data.id'));
        $orders = $group->orders->keyBy('store_id');

        $this->assertSame(125000, $group->pricing_snapshot['platform']['fixed_fee_minor']);
        $this->assertSame('per_checkout', $group->pricing_snapshot['platform']['fixed_fee_basis']);
        $this->assertSame('platform_absorbed', $group->pricing_snapshot['platform']['allocation']);
        $this->assertSame(0, $group->pricing_snapshot['platform']['seller_deduction_minor']);
        $this->assertSame(0, $group->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame('90000.00', $group->seller_settlement_amount);
        $this->assertSame('60000.00', $orders->get($stores['a']->id)->seller_settlement_amount);
        $this->assertSame('30000.00', $orders->get($stores['b']->id)->seller_settlement_amount);
        $this->assertSame(0, $orders->get($stores['a']->id)->pricing_snapshot['seller']['fixed_fee_minor']);
        $this->assertSame(0, $orders->get($stores['b']->id)->pricing_snapshot['seller']['fixed_fee_minor']);
    }

    public function test_fixed_fee_policy_inherits_amount_and_basis_then_applies_store_override(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeOverride = $this->createStore('Override store');
        $categoryOnlyStore = $this->createStore('Category store');
        $platformOnlyStore = $this->createStore('Platform store');
        $storeProduct = $this->createProduct($storeOverride, [
            'category_id' => 77,
            'price' => '10000.00',
        ]);
        $categoryProduct = $this->createProduct($categoryOnlyStore, [
            'category_id' => 77,
            'price' => '10000.00',
        ]);
        $platformProduct = $this->createProduct($platformOnlyStore, [
            'price' => '10000.00',
        ]);
        foreach ([$storeProduct, $categoryProduct, $platformProduct] as $product) {
            $this->createInventory($product, 10);
            $this->createCartItem($cart, $product, 2);
        }
        $this->createPaymentMethod();
        $platformPolicy = $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'fixed_fee_idr' => 500,
            'fixed_fee_basis' => 'per_order',
        ]);
        $categoryPolicy = $this->createPricingPolicy([
            'scope' => 'category',
            'scope_key' => 'category:77',
            'category_id' => 77,
            'fixed_fee_idr' => 750,
            'fixed_fee_basis' => 'per_unit',
        ]);
        $storePolicy = $this->createPricingPolicy([
            'scope' => 'store',
            'scope_key' => 'store:'.$storeOverride->id,
            'store_id' => $storeOverride->id,
            'fixed_fee_idr' => 1250,
            'fixed_fee_basis' => null,
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated();
        $orders = Order::query()->with('items')->get()->keyBy('store_id');
        $storeItem = $orders->get($storeOverride->id)->items->first();
        $categoryItem = $orders->get($categoryOnlyStore->id)->items->first();
        $platformItem = $orders->get($platformOnlyStore->id)->items->first();

        $this->assertSame(250000, $storeItem->pricing_snapshot['fixed_fee_minor']);
        $this->assertSame(150000, $categoryItem->pricing_snapshot['fixed_fee_minor']);
        $this->assertSame(0, $platformItem->pricing_snapshot['fixed_fee_minor']);
        $this->assertSame(
            $storePolicy->id,
            $storeItem->pricing_snapshot['fixed_fee_policy_source']['amount']['policy_id']
        );
        $this->assertSame(
            $categoryPolicy->id,
            $storeItem->pricing_snapshot['fixed_fee_policy_source']['basis']['policy_id']
        );
        $this->assertSame(
            $platformPolicy->id,
            $platformItem->order->pricing_snapshot['seller']['fixed_fee_policy_sources'][0]['policy_id']
        );
        $this->assertSame($response->json('data.id'), $storeItem->order->order_group_id);
    }

    public function test_per_order_fixed_fee_conflict_within_one_store_rejects_checkout_atomically(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $firstProduct = $this->createProduct($store, [
            'category_id' => 81,
            'price' => '10000.00',
        ]);
        $secondProduct = $this->createProduct($store, [
            'category_id' => 82,
            'price' => '10000.00',
        ]);
        foreach ([$firstProduct, $secondProduct] as $product) {
            $this->createInventory($product, 10);
            $this->createCartItem($cart, $product, 1);
        }
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'fixed_fee_idr' => 500,
            'fixed_fee_basis' => 'per_order',
        ]);
        $categoryPolicies = [];
        foreach ([81 => 750, 82 => 1250] as $categoryId => $fee) {
            $categoryPolicies[$categoryId] = $this->createPricingPolicy([
                'scope' => 'category',
                'scope_key' => 'category:'.$categoryId,
                'category_id' => $categoryId,
                'fixed_fee_idr' => $fee,
                'fixed_fee_basis' => 'per_order',
            ]);
        }
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');

        $categoryPolicies[82]->update([
            'fixed_fee_idr' => 750,
            'fixed_fee_basis' => 'per_unit',
        ]);
        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');

        $categoryPolicies[82]->update(['fixed_fee_idr' => 1250]);
        $categoryPolicies[81]->update(['fixed_fee_basis' => 'per_unit']);
        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');

        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 2);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_store_discounts_and_platform_subsidy_are_separate_from_seller_fees(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $product = $this->createProduct($store, ['price' => '100.00']);
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 200,
            'platform_voucher_rate_bps' => 500,
        ]);
        $this->createPricingPolicy([
            'scope' => 'store',
            'scope_key' => 'store:'.$store->id,
            'store_id' => $store->id,
            'seller_discount_rate_bps' => 1000,
            'store_voucher_rate_bps' => 500,
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated()
            ->assertJsonPath('data.discount_amount', '19.25')
            ->assertJsonPath('data.buyer_pricing.product_subtotal_minor', 8075)
            ->assertJsonPath('data.orders.0.seller_settlement_amount', '74.80');
        $order = Order::query()->with('items')->findOrFail($response->json('data.orders.0.id'));
        $pricing = $order->items->first()->pricing_snapshot;

        $this->assertSame(1000, $pricing['seller_discount_minor']);
        $this->assertSame(500, $pricing['store_voucher_minor']);
        $this->assertSame(425, $pricing['platform_voucher_minor']);
        $this->assertSame(850, $pricing['commission_minor']);
        $this->assertSame(170, $pricing['service_fee_minor']);
        $this->assertSame(7480, $pricing['seller_settlement_minor']);
    }

    public function test_pricing_policy_scope_precedence_is_store_then_category_then_platform(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeSpecific = $this->createStore('Store specific');
        $categorySpecific = $this->createStore('Category specific');
        $platformOnly = $this->createStore('Platform only');
        $storeProduct = $this->createProduct($storeSpecific, [
            'sku' => 'STORE-OVERRIDE',
            'category_id' => 42,
            'price' => '100.00',
        ]);
        $categoryProduct = $this->createProduct($categorySpecific, [
            'sku' => 'CATEGORY-OVERRIDE',
            'category_id' => 42,
            'price' => '100.00',
        ]);
        $platformProduct = $this->createProduct($platformOnly, [
            'sku' => 'PLATFORM-ONLY',
            'price' => '100.00',
        ]);

        foreach ([$storeProduct, $categoryProduct, $platformProduct] as $product) {
            $this->createInventory($product, 5);
            $this->createCartItem($cart, $product, 1);
        }

        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'commission_rate_bps' => 1000,
            'service_fee_rate_bps' => 0,
        ]);
        $this->createPricingPolicy([
            'scope' => 'category',
            'scope_key' => 'category:42',
            'category_id' => 42,
            'commission_rate_bps' => 500,
        ]);
        $this->createPricingPolicy([
            'scope' => 'store',
            'scope_key' => 'store:'.$storeSpecific->id,
            'store_id' => $storeSpecific->id,
            'commission_rate_bps' => 800,
        ]);
        Sanctum::actingAs($customer);

        $this->complete()->assertCreated();

        $this->assertSame(
            800,
            OrderItem::query()->where('product_id', $storeProduct->id)->firstOrFail()
                ->pricing_snapshot['commission_minor']
        );
        $this->assertSame(
            500,
            OrderItem::query()->where('product_id', $categoryProduct->id)->firstOrFail()
                ->pricing_snapshot['commission_minor']
        );
        $this->assertSame(
            1000,
            OrderItem::query()->where('product_id', $platformProduct->id)->firstOrFail()
                ->pricing_snapshot['commission_minor']
        );
    }

    public function test_tax_and_buyer_fees_are_snapshotted_separately(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['price' => '100.00']);
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 2);
        $this->createPaymentMethod();
        $this->createPlatformPolicy([
            'buyer_service_fee_rate_bps' => 100,
            'buyer_fixed_fee_per_unit_idr' => 25,
            'fixed_fee_idr' => 5,
            'tax_rate_bps' => 1100,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated()
            ->assertJsonPath('data.tax_amount', '22.00')
            ->assertJsonPath('data.orders.0.seller_settlement_amount', '171.00')
            ->assertJsonPath('data.buyer_pricing.service_fee_minor', 200)
            ->assertJsonPath('data.buyer_pricing.fixed_fee_minor', 5000)
            ->assertJsonPath('data.buyer_pricing.tax_minor', 2200)
            ->assertJsonPath('data.buyer_pricing.grand_total_minor', 27400);

        $this->assertSame('finalized', $response->json('data.pricing_status'));
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_pricing_rejects_amounts_that_exceed_order_decimal_precision(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), [
            'price' => '9999999999999.99',
        ]);
        $inventory = $this->createInventory($product, 2);
        $this->createCartItem($cart, $product, 2);
        $this->createPaymentMethod();
        $this->createPlatformPolicy();
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');

        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_variable_product_order_item_uses_active_variant_price_and_snapshot(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), [
            'product_type' => 'variable',
            'price' => '90.00',
        ]);
        $variant = $this->createVariant($product, ['price' => '21.75']);
        $this->createInventory($product, 5, 1, $variant);
        $this->createCartItem($cart, $product, 2, $variant);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertCreated()
            ->assertJsonPath('data.subtotal', '43.50')
            ->assertJsonPath('data.orders.0.items.0.product_variant_id', $variant->id)
            ->assertJsonPath('data.orders.0.items.0.variant_sku', $variant->sku)
            ->assertJsonPath('data.orders.0.items.0.unit_price', '21.75');
    }

    public function test_inactive_product_store_or_variant_is_rejected_without_partial_order(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['status' => 'draft']);
        $this->createInventory($product, 5);
        $cartItem = $this->createCartItem($cart, $product, 1);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()->assertJsonValidationErrors('cart_items.'.$cartItem->id);
        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('cart_items', 1);

        $product->update(['status' => 'active']);
        $store = $product->store;
        $store->update(['status' => 'inactive']);
        $this->complete()->assertUnprocessable();
        $this->assertDatabaseCount('order_groups', 0);

        $store->update(['status' => 'active']);
        $variantProduct = $this->createProduct($store, [
            'product_type' => 'variable',
            'sku' => 'SKU-INACTIVE-VARIANT',
        ]);
        $variant = $this->createVariant($variantProduct, ['is_active' => false]);
        $this->createInventory($variantProduct, 5, 0, $variant);
        $variantCartItem = $this->createCartItem($cart, $variantProduct, 1, $variant);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('cart_items.'.$variantCartItem->id);
        $this->assertDatabaseCount('order_groups', 0);
    }

    public function test_insufficient_or_missing_inventory_rejects_all_items_and_keeps_cart_intact(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $availableProduct = $this->createProduct($store);
        $shortProduct = $this->createProduct($store, ['sku' => 'SKU-SHORT']);
        $missingProduct = $this->createProduct($store, ['sku' => 'SKU-MISSING']);
        $availableInventory = $this->createInventory($availableProduct, 10);
        $shortInventory = $this->createInventory($shortProduct, 5, 3);
        $this->createCartItem($cart, $availableProduct, 2);
        $shortCartItem = $this->createCartItem($cart, $shortProduct, 3);
        $missingCartItem = $this->createCartItem($cart, $missingProduct, 1);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('cart_items.'.$shortCartItem->id);

        $shortCartItem->delete();
        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('cart_items.'.$missingCartItem->id);

        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(0, $availableInventory->fresh()->reserved_quantity);
        $this->assertSame(3, $shortInventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('cart_items', 2);
    }

    public function test_stock_tracking_disabled_does_not_reserve_inventory(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 0, 0, null, false);
        $this->createCartItem($cart, $product, 50);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertCreated()
            ->assertJsonPath('data.orders.0.items.0.quantity', 50);

        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_amounts_that_overflow_integer_currency_calculation_are_rejected(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), [
            'price' => '9999999999999.99',
        ]);
        $this->createInventory($product, 0, 0, null, false);
        $cartItem = $this->createCartItem($cart, $product, 4294967295);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $this->complete()->assertUnprocessable()
            ->assertJsonValidationErrors('cart_items.'.$cartItem->id);
        $this->assertDatabaseCount('order_groups', 0);
    }

    public function test_inactive_payment_method_is_rejected_and_cod_does_not_create_payment(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $inactiveMethod = $this->createPaymentMethod(['is_active' => false]);
        Sanctum::actingAs($customer);

        $this->complete(['payment_method_id' => $inactiveMethod->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method_id');
        $this->assertDatabaseCount('order_groups', 0);

        $method = $this->createPaymentMethod(['code' => 'cod', 'type' => 'cod']);
        $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $this->assertSame('unpaid', OrderGroup::query()->firstOrFail()->payment_status->value);
        $this->assertSame('unpaid', Order::query()->firstOrFail()->payment_status->value);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_non_cod_method_is_stored_without_creating_payment_or_marking_paid(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $method = $this->createPaymentMethod(['code' => 'bank-transfer', 'type' => 'manual']);
        Sanctum::actingAs($customer);

        $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $group = OrderGroup::query()->firstOrFail();

        try {
            app(PaymentService::class)->createPaymentForOrderGroup($group, $method);
            $this->fail('A payment must not be created before pricing is finalized.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('order_group', $exception->errors());
        }

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('unpaid', $group->fresh()->payment_status->value);
    }

    public function test_gateway_payment_initiation_is_idempotent_and_callback_is_verified_and_idempotent(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['price' => '24.50']);
        $secondProduct = $this->createProduct($this->createStore(), ['price' => '10.25']);
        $this->createInventory($product, 5);
        $this->createInventory($secondProduct, 5);
        $this->createCartItem($cart, $product, 2);
        $this->createCartItem($cart, $secondProduct, 1);
        $method = $this->createPaymentMethod([
            'code' => 'test-online',
            'type' => 'online',
            'provider' => 'test-gateway',
        ]);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $creation = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $creation->assertJsonCount(2, 'data.orders');
        $group = OrderGroup::query()->findOrFail($creation->json('data.id'));
        app(PaymentGatewayRegistry::class)->register(new FakePaymentGatewayAdapter);

        $initiation = $this->postJson(
            '/api/v1/order-groups/'.$group->id.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'initiate-test-001']
        )->assertCreated()
            ->assertJsonPath('data.payment.status', 'processing')
            ->assertJsonPath('data.payment.amount', $group->grand_total)
            ->assertJsonPath('data.transaction.status', 'processing')
            ->assertJsonPath('data.provider_data.redirect_url', 'https://gateway.test/pay');
        $payment = Payment::query()->findOrFail($initiation->json('data.payment.id'));
        $transaction = PaymentTransaction::query()->firstOrFail();
        $reconciliation = app(PaymentLifecycleService::class)
            ->recordReconciliation($payment, [
                'provider_transaction_id' => $transaction->provider_transaction_id,
                'status' => 'processing',
                'amount' => $payment->amount,
                'currency' => 'IDR',
            ]);
        $this->assertSame('matched', $reconciliation->outcome);

        $this->postJson(
            '/api/v1/order-groups/'.$group->id.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'initiate-test-001']
        )->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_transactions', 1);

        $payload = [
            'event_id' => 'evt-invalid-signature',
            'event_type' => 'payment.updated',
            'payment_number' => $payment->payment_number,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'status' => 'paid',
            'amount' => $payment->amount,
            'currency' => 'IDR',
            'occurred_at' => now()->toISOString(),
        ];
        $this->postJson('/api/v1/webhooks/payments/test-gateway', $payload)
            ->assertUnauthorized();
        $this->assertSame('processing', $payment->fresh()->status->value);

        $payload['event_id'] = 'evt-mismatch';
        $payload['amount'] = '999.00';
        $this->sendSignedPaymentWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'rejected');
        $this->assertSame('processing', $payment->fresh()->status->value);

        $payload['event_id'] = 'evt-currency-mismatch';
        $payload['amount'] = $payment->amount;
        $payload['currency'] = 'USD';
        $this->sendSignedPaymentWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'rejected');
        $this->assertSame('processing', $payment->fresh()->status->value);

        $this->postJson('/api/v1/payments/'.$payment->id.'/cancel')
            ->assertAccepted()
            ->assertJsonPath('data.status', 'processing');
        $this->assertSame('processing', $payment->fresh()->status->value);

        $payload['event_id'] = 'evt-paid';
        $payload['amount'] = $payment->amount;
        $payload['currency'] = 'IDR';
        $this->sendSignedPaymentWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'processed');
        $this->sendSignedPaymentWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $this->assertSame('paid', $payment->fresh()->status->value);
        $this->assertSame('paid', $group->fresh()->payment_status->value);
        $this->assertSame(0, $group->orders()->where('payment_status', '!=', 'paid')->count());
        $this->assertDatabaseCount('payment_events', 5);
    }

    public function test_expired_payment_releases_inventory_once_and_cancels_the_unpaid_group(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 2);
        $method = $this->createPaymentMethod([
            'code' => 'expiring-online',
            'type' => 'online',
            'provider' => 'test-gateway',
        ]);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $creation = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $group = OrderGroup::query()->findOrFail($creation->json('data.id'));
        app(PaymentGatewayRegistry::class)->register(new FakePaymentGatewayAdapter);
        $initiation = $this->postJson(
            '/api/v1/order-groups/'.$group->id.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'expire-initiation-1']
        )->assertCreated();
        $payment = Payment::query()->findOrFail($initiation->json('data.payment.id'));
        $transaction = PaymentTransaction::query()->firstOrFail();
        $payment->update(['expires_at' => now()->subMinute()]);

        app(PaymentService::class)->processExpiredPayment($payment, $transaction);
        app(PaymentService::class)->processExpiredPayment($payment, $transaction);

        $this->assertSame('expired', $payment->fresh()->status->value);
        $this->assertSame('cancelled', $group->fresh()->status);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('type', 'release')->count());
    }

    public function test_refund_idempotency_partial_and_full_refunds_update_payment_and_order_status(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['price' => '20.00']);
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $method = $this->createPaymentMethod(['provider' => 'test-gateway']);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $created = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $group = OrderGroup::query()->with('orders')->findOrFail($created->json('data.id'));
        $payment = Payment::query()->create([
            'order_group_id' => $group->id,
            'payment_method_id' => $method->id,
            'payment_number' => 'PAY-REFUND-TEST',
            'amount' => $group->grand_total,
            'currency' => 'IDR',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'transaction_number' => 'TRX-REFUND-TEST',
            'idempotency_key' => 'refund-payment-success',
            'type' => 'payment',
            'status' => 'success',
            'amount' => $payment->amount,
            'processed_at' => now(),
        ]);
        $group->update(['payment_status' => 'paid']);
        $group->orders()->update(['payment_status' => 'paid']);
        $settlementBefore = $group->orders()->firstOrFail()->seller_settlement_amount;

        $refundService = app(PaymentRefundService::class);
        $partial = $refundService->createRefund($payment, '5.00', 'partial', 'refund-key-1');
        $replay = $refundService->createRefund($payment, '5.00', 'partial', 'refund-key-1');
        $this->assertSame($partial->id, $replay->id);
        $this->assertSame('pending', $partial->status->value);
        app(SettlementService::class)->recordRefundAllocations(
            $partial,
            [[
                'order_id' => $group->orders->firstOrFail()->id,
                'refund_amount_minor' => 500,
                'seller_debit_minor' => 300,
                'platform_funded_minor' => 0,
            ]],
            (int) $customer->id
        );

        app(PaymentGatewayRegistry::class)->register(new FakePaymentGatewayAdapter);
        $refundInitiation = app(PaymentLifecycleService::class)
            ->initiateRefund((int) $partial->id, 'provider-refund-init-1');
        $this->assertSame('processing', $refundInitiation['refund']->status->value);
        $refundEvent = [
            'event_id' => 'refund-event-success-1',
            'event_type' => 'refund.succeeded',
            'refund_number' => $partial->refund_number,
            'provider_refund_id' => 'refund-'.$partial->refund_number,
            'status' => 'succeeded',
            'amount' => '5.00',
            'currency' => 'IDR',
            'occurred_at' => now()->toISOString(),
        ];
        $this->sendSignedPaymentWebhook($refundEvent)
            ->assertOk()
            ->assertJsonPath('status', 'processed');
        $this->assertSame(
            true,
            app(PaymentLifecycleService::class)
                ->initiateRefund((int) $partial->id, 'provider-refund-init-1')['replayed']
        );
        $this->assertSame('partially_refunded', $payment->fresh()->status->value);
        $this->assertSame('partially_refunded', $group->fresh()->payment_status->value);
        $this->assertSame($settlementBefore, $group->orders()->firstOrFail()->seller_settlement_amount);

        $remaining = ((int) round((float) $payment->amount * 100)) - 500;
        $full = $refundService->createRefund(
            $payment->fresh(),
            number_format($remaining / 100, 2, '.', ''),
            'remaining balance',
            'refund-key-2'
        );
        app(SettlementService::class)->recordRefundAllocations(
            $full,
            [[
                'order_id' => $group->orders->firstOrFail()->id,
                'refund_amount_minor' => $remaining,
                'seller_debit_minor' => 0,
                'platform_funded_minor' => $remaining,
            ]],
            (int) $customer->id
        );
        $refundService->processSuccessfulRefund($full);
        $this->assertSame('refunded', $payment->fresh()->status->value);
        $this->assertSame('refunded', $group->fresh()->payment_status->value);
        $this->assertSame(2, PaymentRefund::query()->count());
    }

    public function test_gateway_payment_cannot_start_without_an_adapter(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 3);
        $this->createCartItem($cart, $product, 1);
        $method = $this->createPaymentMethod([
            'code' => 'unconfigured-online',
            'type' => 'online',
            'provider' => 'not-configured',
        ]);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $creation = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $groupId = $creation->json('data.id');

        $this->postJson(
            '/api/v1/order-groups/'.$groupId.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'no-adapter-key']
        )->assertServiceUnavailable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_payment_method_public_configuration_never_exposes_credentials(): void
    {
        $admin = $this->createUser('payment-admin@example.test');
        $this->assignRole($admin, 'admin', ['payments.manage', 'payments.view']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/admin/payment-methods', [
            'code' => 'secure-gateway',
            'name' => 'Secure Gateway',
            'type' => 'online',
            'provider' => 'test-gateway',
            'configuration' => [
                'publishable_key' => 'public-value',
                'api_key' => 'must-not-be-plain',
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('configuration.api_key');

        $response = $this->postJson('/api/v1/admin/payment-methods', [
            'code' => 'secure-gateway',
            'name' => 'Secure Gateway',
            'type' => 'online',
            'provider' => 'test-gateway',
            'configuration' => ['publishable_key' => 'public-value'],
            'secret_configuration' => ['api_secret' => 'stored-encrypted'],
        ])->assertCreated()
            ->assertJsonPath('data.configuration.publishable_key', 'public-value')
            ->assertJsonMissingPath('data.secret_configuration');

        $this->assertStringNotContainsString(
            'stored-encrypted',
            (string) DB::table('payment_methods')->where('code', 'secure-gateway')->value('secret_configuration')
        );
        $this->getJson('/api/v1/payment-methods')
            ->assertOk()
            ->assertJsonMissing(['api_secret' => 'stored-encrypted'])
            ->assertJsonMissing(['secret_configuration' => ['api_secret' => 'stored-encrypted']]);
        $this->assertSame(
            'stored-encrypted',
            PaymentMethod::query()->where('code', 'secure-gateway')->firstOrFail()->secret_configuration['api_secret']
        );
    }

    public function test_ambiguous_gateway_initiation_failure_stays_processing_for_reconciliation(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 3);
        $this->createCartItem($cart, $product, 1);
        $method = $this->createPaymentMethod([
            'code' => 'unstable-online',
            'type' => 'online',
            'provider' => 'test-gateway',
        ]);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $creation = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $groupId = $creation->json('data.id');
        app(PaymentGatewayRegistry::class)->register(new FakePaymentGatewayAdapter(true));

        $this->postJson(
            '/api/v1/order-groups/'.$groupId.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'ambiguous-gateway-failure']
        )->assertServiceUnavailable();

        $payment = Payment::query()->firstOrFail();
        $transaction = PaymentTransaction::query()->firstOrFail();
        $this->assertSame('processing', $payment->status->value);
        $this->assertSame('processing', $transaction->status->value);
        $this->assertDatabaseHas('payment_events', [
            'event_type' => 'payment_initiation_uncertain',
            'processing_status' => 'requires_reconciliation',
        ]);
    }

    public function test_failed_payment_callback_is_not_paid_and_a_late_success_is_rejected(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 3);
        $this->createCartItem($cart, $product, 1);
        $method = $this->createPaymentMethod([
            'code' => 'failed-online',
            'type' => 'online',
            'provider' => 'test-gateway',
        ]);
        $this->createPlatformPolicy([
            'tax_rate_bps' => 0,
            'tax_basis' => 'after_all_discounts',
        ]);
        Sanctum::actingAs($customer);
        $creation = $this->complete(['payment_method_id' => $method->id])->assertCreated();
        $group = OrderGroup::query()->findOrFail($creation->json('data.id'));
        app(PaymentGatewayRegistry::class)->register(new FakePaymentGatewayAdapter);
        $initiation = $this->postJson(
            '/api/v1/order-groups/'.$group->id.'/payment',
            ['payment_method_id' => $method->id],
            ['Idempotency-Key' => 'failed-payment-init']
        )->assertCreated();
        $payment = Payment::query()->findOrFail($initiation->json('data.payment.id'));
        $transaction = PaymentTransaction::query()->firstOrFail();
        $payload = [
            'event_id' => 'event-payment-failed',
            'event_type' => 'payment.updated',
            'payment_number' => $payment->payment_number,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'status' => 'failed',
            'amount' => $payment->amount,
            'currency' => 'IDR',
            'occurred_at' => now()->toISOString(),
        ];

        $this->sendSignedPaymentWebhook($payload)->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame('failed', $payment->fresh()->status->value);
        $this->assertSame('failed', $group->fresh()->payment_status->value);
        $this->assertSame('pending', $group->orders()->firstOrFail()->status->value);

        $payload['event_id'] = 'event-payment-late-success';
        $payload['status'] = 'paid';
        $this->sendSignedPaymentWebhook($payload)->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame('failed', $payment->fresh()->status->value);
        $this->assertSame('failed', $group->fresh()->payment_status->value);
    }

    public function test_idempotent_replay_returns_existing_order_and_does_not_reserve_twice(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 10);
        $this->createCartItem($cart, $product, 2);
        $method = $this->createPaymentMethod();
        Sanctum::actingAs($customer);
        $payload = ['payment_method_id' => $method->id];

        $first = $this->complete($payload, 'same-request-0001')->assertCreated();
        $second = $this->complete($payload, 'same-request-0001')
            ->assertOk()
            ->assertJsonPath('idempotent_replay', true);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, OrderGroup::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, InventoryMovement::query()->where('type', 'reservation')->count());
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);

        $this->complete([
            'payment_method_id' => $method->id,
            'address_id' => $this->createAddress($customer)->id,
        ], 'same-request-0001')->assertConflict();
        $this->assertSame(1, OrderGroup::query()->count());
    }

    public function test_order_item_failure_rolls_back_order_inventory_and_cart_changes(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 9);
        $cartItem = $this->createCartItem($cart, $product, 2);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);
        DB::statement("
            CREATE TRIGGER reject_order_item BEFORE INSERT ON order_items
            BEGIN SELECT RAISE(ABORT, 'simulated order item failure'); END
        ");

        $this->complete()->assertServerError();

        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->assertSame(2, $cartItem->fresh()->quantity);
    }

    public function test_customer_cancellation_releases_the_order_stock_reservation(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 8, 1);
        $this->createCartItem($cart, $product, 3);
        $this->createPaymentMethod(['code' => 'cod', 'type' => 'cod']);
        Sanctum::actingAs($customer);

        $creation = $this->complete()->assertCreated();
        $orderId = $creation->json('data.orders.0.id');
        $this->assertSame(4, $inventory->fresh()->reserved_quantity);

        $this->postJson('/api/v1/orders/'.$orderId.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(1, $inventory->fresh()->reserved_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('type', 'release')->count());
        $this->assertSame('cancelled', Order::query()->findOrFail($orderId)->status->value);
    }

    private function complete(array $overrides = [], string $key = 'order-create-0001')
    {
        if (! PricingPolicy::query()->where('scope_key', 'platform')->exists()) {
            $this->createPlatformPolicy();
        }

        $methodId = $overrides['payment_method_id'] ?? PaymentMethod::query()->value('id');
        $shippingMethod = ShippingMethod::query()->firstOrCreate(
            ['code' => 'test-flat'],
            [
                'name' => 'Test Flat Rate',
                'is_active' => true,
                'calculation_type' => 'flat',
            ]
        );
        $address = isset($overrides['address_id'])
            ? Address::query()->find($overrides['address_id'])
            : Address::query()
                ->where('user_id', auth()->id())
                ->where('is_default', true)
                ->first();
        if ($address) {
            $zone = ShippingZone::query()->firstOrCreate(
                [
                    'country_code' => strtoupper((string) $address->country_code),
                    'province' => $address->province,
                    'city' => $address->city,
                    'postal_code' => $address->postal_code,
                ],
                ['name' => 'Test destination']
            );
            ShippingRate::query()->firstOrCreate(
                [
                    'shipping_method_id' => $shippingMethod->id,
                    'shipping_zone_id' => $zone->id,
                ],
                ['base_amount' => '0.00', 'is_active' => true]
            );
        }
        $storeIds = Cart::query()
            ->where('user_id', auth()->id())
            ->first()
            ?->items()
            ->join('products', 'products.id', '=', 'cart_items.product_id')
            ->select('products.store_id')
            ->distinct()
            ->pluck('products.store_id')
            ->mapWithKeys(fn (int $storeId): array => [$storeId => $shippingMethod->id])
            ->all();
        $storeIds ??= [];
        if ($storeIds === []) {
            $existingGroup = OrderGroup::query()
                ->where('user_id', auth()->id())
                ->where('idempotency_key', $overrides['idempotency_key'] ?? $key)
                ->with('orders:id,order_group_id,store_id')
                ->first();
            $storeIds = $existingGroup?->orders
                ->mapWithKeys(fn (Order $order): array => [(int) $order->store_id => $shippingMethod->id])
                ->all() ?? [];
        }
        $payload = array_merge([
            'payment_method_id' => $methodId,
            'shipping_method_ids' => $storeIds === [] ? [0 => $shippingMethod->id] : $storeIds,
        ], $overrides);
        unset($payload['idempotency_key']);

        return $this->postJson('/api/v1/checkout/complete', $payload, [
            'Idempotency-Key' => $overrides['idempotency_key'] ?? $key,
        ]);
    }

    private function sendSignedPaymentWebhook(array $payload)
    {
        $content = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call(
            'POST',
            '/api/v1/webhooks/payments/test-gateway',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_TEST_SIGNATURE' => hash_hmac('sha256', $content, 'test-secret'),
            ],
            $content
        );
    }

    private function completeFixedFeeCheckout(array $policyOverrides): array
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeA = $this->createStore('Store A');
        $storeB = $this->createStore('Store B');
        $products = [
            'a1' => $this->createProduct($storeA, [
                'sku' => 'FIXED-A1',
                'price' => '10000.00',
            ]),
            'a2' => $this->createProduct($storeA, [
                'sku' => 'FIXED-A2',
                'price' => '10000.00',
            ]),
            'b1' => $this->createProduct($storeB, [
                'sku' => 'FIXED-B1',
                'price' => '10000.00',
            ]),
        ];
        foreach ($products as $product) {
            $this->createInventory($product, 20);
        }
        $this->createCartItem($cart, $products['a1'], 2);
        $this->createCartItem($cart, $products['a2'], 4);
        $this->createCartItem($cart, $products['b1'], 3);
        $this->createPaymentMethod();
        $policy = $this->createPlatformPolicy([
            'commission_rate_bps' => 0,
            'service_fee_rate_bps' => 0,
            'fixed_fee_idr' => 0,
            'fixed_fee_basis' => 'per_order',
            ...$policyOverrides,
        ]);
        Sanctum::actingAs($customer);

        $response = $this->complete()->assertCreated();

        return [
            $response,
            ['a' => $storeA, 'b' => $storeB],
            $products,
            $policy,
        ];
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
            $table->string('name');
            $table->string('display_name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->string('module')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->primary(['role_id', 'user_id']);
        });

        Schema::create('permission_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('store_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role')->default('staff');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->unique(['store_id', 'user_id']);
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('name');
            $table->string('sku');
            $table->string('product_type')->default('simple');
            $table->decimal('price', 15, 2);
            $table->decimal('weight', 12, 3)->nullable();
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->decimal('price', 15, 2);
            $table->decimal('weight', 12, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_options', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('product_option_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_option_id');
            $table->string('value');
            $table->timestamps();
        });

        Schema::create('product_variant_option_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_option_value_id');
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('image_path');
            $table->string('alt_text')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('inventories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->integer('reserved_quantity')->default(0);
            $table->integer('low_stock_threshold')->default(5);
            $table->boolean('track_inventory')->default(true);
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

        Schema::create('carts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cart_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });

        Schema::create('addresses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('recipient_name');
            $table->string('phone');
            $table->string('label');
            $table->string('country_code', 2)->nullable();
            $table->string('province');
            $table->string('city');
            $table->string('district');
            $table->string('village');
            $table->string('postal_code');
            $table->text('address_detail');
            $table->text('notes')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('order_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('order_group_number')->unique();
            $table->string('idempotency_key', 100)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->string('pricing_status', 30)->default('finalized');
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('grand_total', 15, 2)->nullable();
            $table->string('payment_status')->default('unpaid');
            $table->string('status')->default('pending');
            $table->string('payment_method')->nullable();
            $table->string('payment_reference')->nullable();
            $table->json('billing_address')->nullable();
            $table->json('shipping_address')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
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
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('grand_total', 15, 2)->nullable();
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
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->string('variant_name')->nullable();
            $table->string('variant_sku')->nullable();
            $table->json('variant_attributes')->nullable();
            $table->string('product_image')->nullable();
            $table->decimal('unit_price', 15, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('subtotal', 15, 2);
            $table->decimal('total', 15, 2)->nullable();
            $table->decimal('unit_weight', 12, 3)->nullable();
            $table->decimal('total_weight', 12, 3)->nullable();
            $table->json('pricing_snapshot')->nullable();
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

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('provider')->nullable();
            $table->text('instructions')->nullable();
            $table->json('configuration')->nullable();
            $table->text('secret_configuration')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_number')->unique();
            $table->decimal('amount', 15, 2);
            $table->string('currency');
            $table->string('status');
            $table->string('payment_reference')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->string('transaction_number')->unique();
            $table->string('provider_transaction_id')->nullable();
            $table->string('idempotency_key')->unique();
            $table->string('request_hash', 64)->nullable();
            $table->string('type');
            $table->string('status');
            $table->decimal('amount', 15, 2);
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('payment_transaction_id')->nullable();
            $table->string('refund_number')->unique();
            $table->string('provider_refund_id')->nullable()->unique();
            $table->string('idempotency_key')->nullable()->unique();
            $table->string('request_hash', 64)->nullable();
            $table->string('provider_idempotency_key')->nullable()->unique();
            $table->string('provider_request_hash', 64)->nullable();
            $table->decimal('amount', 15, 2);
            $table->text('reason')->nullable();
            $table->json('response_payload')->nullable();
            $table->string('status');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->string('event_id')->nullable();
            $table->string('event_type');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('payment_transaction_id')->nullable();
            $table->string('previous_status')->nullable();
            $table->string('new_status')->nullable();
            $table->string('payload_hash')->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->string('processing_status');
            $table->string('error_code')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });

        Schema::create('payment_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->string('provider_transaction_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->decimal('internal_amount', 15, 2)->nullable();
            $table->decimal('provider_amount', 15, 2)->nullable();
            $table->string('currency')->nullable();
            $table->string('outcome');
            $table->string('source');
            $table->json('details')->nullable();
            $table->timestamp('checked_at');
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
            $table->string('status')->default('ready_to_ship');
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

        Schema::create('vouchers', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('sponsor', 20);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('discount_type', 20);
            $table->unsignedSmallInteger('discount_value_bps')->nullable();
            $table->unsignedBigInteger('discount_value_minor')->nullable();
            $table->unsignedBigInteger('maximum_discount_minor')->nullable();
            $table->unsignedBigInteger('minimum_purchase_minor')->default(0);
            $table->unsignedInteger('min_eligible_items')->default(1);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_user_usage_limit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('voucher_stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('store_id');
            $table->unique(['voucher_id', 'store_id']);
        });

        Schema::create('voucher_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('product_id');
            $table->unique(['voucher_id', 'product_id']);
        });

        Schema::create('voucher_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('category_id');
            $table->unique(['voucher_id', 'category_id']);
        });

        Schema::create('voucher_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('max_seller_percentage_bps');
            $table->unsignedBigInteger('max_seller_fixed_discount_minor');
            $table->unsignedBigInteger('max_seller_maximum_discount_minor');
            $table->unsignedSmallInteger('max_seller_duration_days');
            $table->unsignedSmallInteger('max_active_seller_vouchers_per_store');
            $table->unsignedInteger('max_seller_usage_limit');
            $table->unsignedInteger('max_seller_per_user_usage_limit');
            $table->timestamps();
        });

        Schema::create('voucher_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('order_group_id')->unique();
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('seller_funded_minor')->default(0);
            $table->unsignedBigInteger('platform_funded_minor')->default(0);
            $table->timestamp('redeemed_at');
            $table->timestamps();
            $table->index(['voucher_id', 'user_id']);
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

        Schema::create('settlement_policies', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('eligible_order_statuses');
            $table->boolean('require_shipment_delivered')->default(true);
            $table->unsignedSmallInteger('release_delay_days')->default(0);
            $table->boolean('block_pending_refunds')->default(true);
            $table->timestamps();
        });

        Schema::create('seller_payouts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->string('idempotency_key');
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status');
            $table->string('bank_code');
            $table->string('bank_name')->nullable();
            $table->text('account_holder_name');
            $table->text('account_number');
            $table->text('rejection_reason')->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('transfer_reference')->nullable()->unique();
            $table->string('completion_evidence')->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'idempotency_key']);
        });

        Schema::create('seller_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('payment_refund_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->string('entry_type');
            $table->string('balance_bucket');
            $table->string('direction');
            $table->unsignedBigInteger('amount_minor');
            $table->string('reference');
            $table->string('idempotency_reference')->unique();
            $table->string('description');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('seller_payout_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payout_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->string('transfer_reference')->nullable();
            $table->string('evidence_reference')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_refund_order_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_refund_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('refund_amount_minor');
            $table->unsignedBigInteger('seller_debit_minor');
            $table->unsignedBigInteger('platform_funded_minor')->default(0);
            $table->unsignedBigInteger('other_refund_minor')->default(0);
            $table->unsignedBigInteger('allocated_by');
            $table->timestamps();
            $table->unique(['payment_refund_id', 'order_id']);
        });
    }

    private function createUser(string $email = 'customer@example.test'): User
    {
        return User::create([
            'name' => 'Test Customer',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createStore(string $name = 'Test Store', array $overrides = []): Store
    {
        static $storeNumber = 0;

        return Store::create(array_merge([
            'owner_id' => $this->createUser('owner'.++$storeNumber.'@example.test')->id,
            'name' => $name,
            'status' => 'active',
        ], $overrides));
    }

    private function createProduct(Store $store, array $overrides = []): Product
    {
        static $productNumber = 0;

        return Product::create(array_merge([
            'store_id' => $store->id,
            'name' => 'Test Product',
            'sku' => 'SKU-'.++$productNumber,
            'product_type' => 'simple',
            'price' => '10.00',
            'status' => 'active',
        ], $overrides));
    }

    private function createVariant(Product $product, array $overrides = []): ProductVariant
    {
        static $variantNumber = 0;

        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'sku' => 'VARIANT-'.++$variantNumber,
            'price' => '12.00',
            'is_active' => true,
        ], $overrides));
    }

    private function createInventory(
        Product $product,
        int $quantity,
        int $reserved = 0,
        ?ProductVariant $variant = null,
        bool $tracking = true
    ): Inventory {
        return Inventory::create([
            'store_id' => $product->store_id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'track_inventory' => $tracking,
        ]);
    }

    private function createCart(User $user): Cart
    {
        return Cart::create(['user_id' => $user->id]);
    }

    private function createCartItem(
        Cart $cart,
        Product $product,
        int $quantity,
        ?ProductVariant $variant = null
    ): CartItem {
        return CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => $quantity,
        ]);
    }

    private function createAddress(User $user, array $overrides = []): Address
    {
        static $addressNumber = 0;

        return Address::create(array_merge([
            'user_id' => $user->id,
            'recipient_name' => 'Recipient '.++$addressNumber,
            'phone' => '08123456789',
            'label' => 'Home',
            'country_code' => 'ID',
            'province' => 'DKI Jakarta',
            'city' => 'Jakarta Selatan',
            'district' => 'Kebayoran Baru',
            'village' => 'Senayan',
            'postal_code' => '12190',
            'address_detail' => 'Test street',
            'notes' => null,
            'is_default' => false,
        ], $overrides));
    }

    private function createPaymentMethod(array $overrides = []): PaymentMethod
    {
        static $methodNumber = 0;

        return PaymentMethod::create(array_merge([
            'code' => 'method-'.++$methodNumber,
            'name' => 'Test Payment Method',
            'type' => 'manual',
            'is_active' => true,
        ], $overrides));
    }

    private function createPlatformPolicy(array $overrides = []): PricingPolicy
    {
        return $this->createPricingPolicy([
            'scope' => 'platform',
            'scope_key' => 'platform',
            ...$overrides,
        ]);
    }

    private function createPricingPolicy(array $overrides): PricingPolicy
    {
        static $policyNumber = 0;
        $defaults = [
            'scope' => 'platform',
            'scope_key' => 'platform-'.++$policyNumber,
            'is_active' => true,
            'commission_rate_bps' => null,
            'service_fee_rate_bps' => null,
            'fixed_fee_idr' => null,
            'fixed_fee_basis' => null,
            'seller_discount_rate_bps' => null,
            'store_voucher_rate_bps' => null,
            'platform_voucher_rate_bps' => null,
            'buyer_service_fee_rate_bps' => null,
            'buyer_fixed_fee_per_unit_idr' => null,
            'tax_rate_bps' => null,
            'tax_basis' => null,
        ];
        if (($overrides['scope'] ?? 'platform') === 'platform') {
            $defaults = array_merge($defaults, [
                'commission_rate_bps' => 1000,
                'service_fee_rate_bps' => 200,
                'fixed_fee_idr' => 0,
                'fixed_fee_basis' => 'per_order',
                'seller_discount_rate_bps' => 0,
                'store_voucher_rate_bps' => 0,
                'platform_voucher_rate_bps' => 0,
                'buyer_service_fee_rate_bps' => 0,
                'buyer_fixed_fee_per_unit_idr' => 0,
            ]);
        }
        $attributes = array_merge($defaults, $overrides);

        return PricingPolicy::create($attributes);
    }

    private function createVoucher(array $overrides = [], array $scopes = []): Voucher
    {
        $creator = $this->createUser('voucher-creator-'.uniqid().'@example.test');
        $voucher = Voucher::query()->create(array_merge([
            'code' => 'TEST-'.uniqid(),
            'name' => 'Test Voucher',
            'description' => null,
            'sponsor' => 'platform',
            'store_id' => null,
            'created_by' => $creator->id,
            'discount_type' => 'fixed_amount',
            'discount_value_bps' => null,
            'discount_value_minor' => 1000,
            'maximum_discount_minor' => null,
            'minimum_purchase_minor' => 0,
            'min_eligible_items' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(5),
            'usage_limit' => 10,
            'per_user_usage_limit' => 2,
            'is_active' => true,
        ], $overrides));

        if (isset($scopes['store_ids'])) {
            $voucher->stores()->sync($scopes['store_ids']);
        }
        if (isset($scopes['product_ids'])) {
            $voucher->products()->sync($scopes['product_ids']);
        }
        if (isset($scopes['category_ids'])) {
            $voucher->categories()->sync($scopes['category_ids']);
        }

        return $voucher;
    }

    private function prepareSimpleCart(User $customer, Store $store): Cart
    {
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($store, ['price' => '100.00']);
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);

        return $cart;
    }

    private function assignRole(User $user, string $roleName, array $permissions): void
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['display_name' => ucfirst($roleName)]
        );
        $user->roles()->attach($role);

        foreach ($permissions as $permissionName) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $permissionName],
                ['display_name' => $permissionName, 'module' => 'Vouchers']
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }

    private function voucherPayload(string $code): array
    {
        return [
            'code' => $code,
            'name' => 'Voucher '.$code,
            'description' => 'Test promotion',
            'minimum_purchase_minor' => 0,
            'min_eligible_items' => 1,
            'starts_at' => now()->subDay()->toIso8601String(),
            'ends_at' => now()->addDays(5)->toIso8601String(),
            'usage_limit' => 10,
            'per_user_usage_limit' => 1,
            'is_active' => true,
        ];
    }
}
