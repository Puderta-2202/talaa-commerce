<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutPreviewApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_guest_cannot_preview_checkout(): void
    {
        $this->postJson('/api/v1/checkout/preview')->assertUnauthorized();
    }

    public function test_empty_or_missing_cart_is_rejected_without_creating_a_cart(): void
    {
        $customer = $this->createUser();
        $otherCustomer = $this->createUser('other@example.test');
        $this->createAddress($customer);
        $this->createCart($otherCustomer);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('carts', 1);
        $this->assertDatabaseMissing('carts', ['user_id' => $customer->id]);

        $this->createCart($customer);
        $this->postJson('/api/v1/checkout/preview')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
    }

    public function test_preview_uses_default_address_and_latest_database_prices(): void
    {
        $customer = $this->createUser();
        $defaultAddress = $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), ['price' => '12.50']);
        $this->createInventory($product, 10, 2);
        $this->createCartItem($cart, $product, 2);
        $product->update(['price' => '15.75']);
        $this->createPaymentMethod(['code' => 'cod', 'type' => 'cod', 'name' => 'Cash on Delivery']);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.shipping_address.id', $defaultAddress->id)
            ->assertJsonPath('data.stores.0.items.0.unit_price', '15.75')
            ->assertJsonPath('data.stores.0.items.0.quantity', 2)
            ->assertJsonPath('data.stores.0.items.0.subtotal', '31.50')
            ->assertJsonPath('data.stores.0.subtotal', '31.50')
            ->assertJsonPath('data.totals.subtotal', '31.50')
            ->assertJsonPath('data.totals.discount.status', 'not_configured')
            ->assertJsonPath('data.totals.tax.status', 'not_calculated')
            ->assertJsonPath('data.totals.shipping.status', 'unavailable')
            ->assertJsonPath('data.totals.grand_total', null)
            ->assertJsonPath('data.totals.is_final', false)
            ->assertJsonPath('data.payment_methods.0.code', 'cod')
            ->assertJsonMissingPath('data.payment_methods.0.configuration')
            ->assertJsonMissingPath('data.payment_methods.0.provider_payload');
    }

    public function test_customer_can_select_owned_address_and_cannot_use_another_users_address(): void
    {
        $customer = $this->createUser();
        $otherCustomer = $this->createUser('other@example.test');
        $selectedAddress = $this->createAddress($customer, [
            'label' => 'Kantor',
            'is_default' => false,
        ]);
        $foreignAddress = $this->createAddress($otherCustomer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $selectedAddress->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.shipping_address.id', $selectedAddress->id);

        $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $foreignAddress->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address_id');
    }

    public function test_checkout_requires_a_valid_default_or_selected_address(): void
    {
        $customer = $this->createUser();
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address_id');

        $this->createAddress($customer, ['is_default' => false]);
        $this->postJson('/api/v1/checkout/preview')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address_id');
    }

    public function test_preview_groups_items_by_store_and_calculates_store_and_overall_subtotals(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $storeA = $this->createStore('Store A');
        $storeB = $this->createStore('Store B');
        $productA1 = $this->createProduct($storeA, ['sku' => 'A-1', 'price' => '10.10']);
        $productA2 = $this->createProduct($storeA, ['sku' => 'A-2', 'price' => '5.25']);
        $productB = $this->createProduct($storeB, ['sku' => 'B-1', 'price' => '3.50']);
        foreach ([$productA1, $productA2, $productB] as $product) {
            $this->createInventory($product, 20);
        }
        $this->createCartItem($cart, $productA1, 2);
        $this->createCartItem($cart, $productA2, 1);
        $this->createCartItem($cart, $productB, 3);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonCount(2, 'data.stores')
            ->assertJsonPath('data.stores.0.store.id', $storeA->id)
            ->assertJsonPath('data.stores.0.subtotal', '25.45')
            ->assertJsonCount(2, 'data.stores.0.items')
            ->assertJsonPath('data.stores.1.store.id', $storeB->id)
            ->assertJsonPath('data.stores.1.subtotal', '10.50')
            ->assertJsonPath('data.totals.subtotal', '35.95')
            ->assertJsonPath('data.items_count', 3)
            ->assertJsonPath('data.quantity_count', 6);
    }

    public function test_preview_quotes_weighted_shipping_from_the_matching_zone_and_selected_method(): void
    {
        $customer = $this->createUser();
        $address = $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $product = $this->createProduct($store);
        $product->update(['weight' => '1.50']);
        $this->createInventory($product, 10);
        $this->createCartItem($cart, $product, 2);
        $method = ShippingMethod::query()->create([
            'name' => 'Weight Carrier',
            'code' => 'weight-carrier',
            'calculation_type' => 'per_weight_unit',
            'estimate_min_days' => 2,
            'estimate_max_days' => 4,
            'is_active' => true,
        ]);
        $zone = ShippingZone::query()->create([
            'name' => 'Destination',
            'country_code' => 'ID',
            'province' => $address->province,
            'city' => $address->city,
            'postal_code' => $address->postal_code,
            'is_active' => true,
        ]);
        ShippingRate::query()->create([
            'shipping_method_id' => $method->id,
            'shipping_zone_id' => $zone->id,
            'base_amount' => '1.00',
            'amount_per_weight_unit' => '2.00',
            'product_weight_unit' => 'kg',
            'minimum_weight' => '0.00',
            'maximum_weight' => '5.00',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview', [
            'shipping_method_ids' => [$store->id => $method->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.stores.0.shipping.status', 'selected')
            ->assertJsonPath('data.stores.0.shipping.amount', '7.00')
            ->assertJsonPath('data.stores.0.shipping.selected_method.estimate_max_days', 4)
            ->assertJsonPath('data.totals.shipping.amount', '7.00')
            ->assertJsonPath('data.can_proceed', true);
    }

    public function test_weighted_shipping_is_unavailable_without_weight_data(): void
    {
        $customer = $this->createUser();
        $address = $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $product = $this->createProduct($store);
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $method = ShippingMethod::query()->create([
            'name' => 'Weight Carrier',
            'code' => 'weight-carrier',
            'calculation_type' => 'per_weight_unit',
            'is_active' => true,
        ]);
        $zone = ShippingZone::query()->create([
            'name' => 'Destination',
            'country_code' => 'ID',
            'province' => $address->province,
            'city' => $address->city,
            'is_active' => true,
        ]);
        ShippingRate::query()->create([
            'shipping_method_id' => $method->id,
            'shipping_zone_id' => $zone->id,
            'base_amount' => '1.00',
            'amount_per_weight_unit' => '2.00',
            'product_weight_unit' => 'kg',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.stores.0.shipping.status', 'unavailable')
            ->assertJsonPath('data.stores.0.shipping.reason', 'Weight-based shipping is unavailable because product weight data is incomplete.')
            ->assertJsonPath('data.can_proceed', false);
    }

    public function test_unavailable_cart_items_are_reported_but_excluded_from_totals(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $availableProduct = $this->createProduct($store, ['sku' => 'OK', 'price' => '10.00']);
        $inactiveProduct = $this->createProduct($store, [
            'sku' => 'INACTIVE',
            'status' => 'draft',
            'price' => '100.00',
        ]);
        $this->createInventory($availableProduct, 5);
        $this->createInventory($inactiveProduct, 5);
        $this->createCartItem($cart, $availableProduct, 1);
        $this->createCartItem($cart, $inactiveProduct, 1);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.can_proceed', false)
            ->assertJsonPath('data.checkout_status', 'shipping_unavailable')
            ->assertJsonPath('data.stores.0.subtotal', '10.00')
            ->assertJsonPath('data.totals.subtotal', '10.00')
            ->assertJsonCount(1, 'data.unavailable_items')
            ->assertJsonPath('data.unavailable_items.0.product.sku', 'INACTIVE')
            ->assertJsonPath('data.unavailable_items.0.is_available', false)
            ->assertJsonPath('data.unavailable_items.0.unavailable_reason', 'The product or store is inactive.');
    }

    public function test_preview_revalidates_variant_status_and_variant_price(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore(), [
            'product_type' => 'variable',
            'price' => '99.00',
        ]);
        $variant = $this->createVariant($product, ['price' => '12.25']);
        $this->createInventory($product, 8, 1, $variant);
        $this->createCartItem($cart, $product, 2, $variant);
        $variant->update(['price' => '14.00']);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.unit_price', '14.00')
            ->assertJsonPath('data.stores.0.items.0.subtotal', '28.00');

        $variant->update(['is_active' => false]);
        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.can_proceed', false)
            ->assertJsonPath('data.unavailable_items.0.unavailable_reason', 'The selected product variant is unavailable.');
    }

    public function test_deleted_product_and_inactive_store_are_unavailable(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $deletedProduct = $this->createProduct($this->createStore(), ['sku' => 'DELETED']);
        $deletedInventory = $this->createInventory($deletedProduct, 5);
        $this->createCartItem($cart, $deletedProduct, 1);
        $deletedProduct->delete();

        $inactiveStore = $this->createStore('Inactive Store', ['status' => 'inactive']);
        $storeProduct = $this->createProduct($inactiveStore, ['sku' => 'STORE-OFF']);
        $this->createInventory($storeProduct, 5);
        $this->createCartItem($cart, $storeProduct, 1);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.can_proceed', false)
            ->assertJsonCount(2, 'data.unavailable_items')
            ->assertJsonPath('data.unavailable_items.0.unavailable_reason', 'The product is no longer available.')
            ->assertJsonPath('data.unavailable_items.1.unavailable_reason', 'The product or store is inactive.');
        $this->assertSame(5, $deletedInventory->fresh()->quantity);
    }

    public function test_stock_shortage_missing_inventory_and_untracked_stock_are_reported_correctly(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $store = $this->createStore();
        $shortProduct = $this->createProduct($store, ['sku' => 'SHORT']);
        $noInventoryProduct = $this->createProduct($store, ['sku' => 'NO-INVENTORY']);
        $untrackedProduct = $this->createProduct($store, ['sku' => 'UNTRACKED']);
        $this->createInventory($shortProduct, 3, 2);
        $untrackedInventory = $this->createInventory($untrackedProduct, 0);
        $untrackedInventory->update(['track_inventory' => false]);
        $this->createCartItem($cart, $shortProduct, 2);
        $this->createCartItem($cart, $noInventoryProduct, 1);
        $this->createCartItem($cart, $untrackedProduct, 100);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.can_proceed', false)
            ->assertJsonPath('data.checkout_status', 'shipping_unavailable')
            ->assertJsonPath('data.stores.0.items.0.stock_status', 'not_tracked')
            ->assertJsonPath('data.stores.0.items.0.available_quantity', null)
            ->assertJsonPath('data.stores.0.items.0.quantity', 100)
            ->assertJsonCount(2, 'data.unavailable_items')
            ->assertJsonPath('data.unavailable_items.0.unavailable_reason', 'The requested quantity exceeds available stock.')
            ->assertJsonPath('data.unavailable_items.1.unavailable_reason', 'Inventory is not configured for this item.');
    }

    public function test_invalid_quantity_is_reported_as_unavailable(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 0);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonPath('data.can_proceed', false)
            ->assertJsonPath('data.unavailable_items.0.unavailable_reason', 'The cart item quantity is invalid.')
            ->assertJsonPath('data.totals.subtotal', '0.00');
    }

    public function test_only_active_payment_methods_are_returned_without_internal_configuration(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);
        $this->createCartItem($cart, $product, 1);
        $activeCod = $this->createPaymentMethod([
            'code' => 'cod',
            'name' => 'Cash on Delivery',
            'type' => 'cod',
            'configuration' => ['private_key' => 'do-not-return'],
        ]);
        $this->createPaymentMethod([
            'code' => 'inactive-bank',
            'name' => 'Disabled bank',
            'is_active' => false,
        ]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout/preview')
            ->assertOk()
            ->assertJsonCount(1, 'data.payment_methods')
            ->assertJsonPath('data.payment_methods.0.id', $activeCod->id)
            ->assertJsonPath('data.payment_methods.0.type', 'cod')
            ->assertJsonMissing(['private_key' => 'do-not-return'])
            ->assertJsonMissingPath('data.payment_methods.0.configuration');
    }

    public function test_preview_does_not_change_cart_inventory_or_create_order_or_payment_records(): void
    {
        $customer = $this->createUser();
        $this->createAddress($customer, ['is_default' => true]);
        $cart = $this->createCart($customer);
        $product = $this->createProduct($this->createStore());
        $inventory = $this->createInventory($product, 7, 2);
        $cartItem = $this->createCartItem($cart, $product, 3);
        $this->createPaymentMethod();
        Sanctum::actingAs($customer);

        $firstPreview = $this->postJson('/api/v1/checkout/preview')->assertOk();
        $secondPreview = $this->postJson('/api/v1/checkout/preview')->assertOk();

        $this->assertSame($firstPreview->json('data'), $secondPreview->json('data'));
        $this->assertSame(7, $inventory->fresh()->quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame(3, $cartItem->fresh()->quantity);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_groups', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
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

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('name');
            $table->string('sku');
            $table->string('product_type')->default('simple');
            $table->decimal('price', 15, 2);
            $table->decimal('weight', 10, 2)->nullable();
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->decimal('price', 15, 2);
            $table->decimal('weight', 10, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('inventories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->integer('reserved_quantity')->default(0);
            $table->boolean('track_inventory')->default(true);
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

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('provider')->nullable();
            $table->text('instructions')->nullable();
            $table->json('configuration')->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        foreach (['orders', 'order_groups', 'payments', 'payment_transactions'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
            });
        }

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
    }

    private function createUser(string $email = 'customer@example.test'): User
    {
        return User::create([
            'name' => 'Test Customer',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createStore(
        string $name = 'Test Store',
        array $overrides = []
    ): Store {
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
        ?ProductVariant $variant = null
    ): Inventory {
        return Inventory::create([
            'store_id' => $product->store_id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'track_inventory' => true,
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
        return Address::create(array_merge([
            'user_id' => $user->id,
            'recipient_name' => 'Test Recipient',
            'phone' => '+6281234567890',
            'label' => 'Rumah',
            'country_code' => 'ID',
            'province' => 'DKI Jakarta',
            'city' => 'Jakarta Selatan',
            'district' => 'Kebayoran Baru',
            'village' => 'Melawai',
            'postal_code' => '12345',
            'address_detail' => 'Jl. Contoh No. 1',
            'notes' => null,
            'is_default' => false,
        ], $overrides));
    }

    private function createPaymentMethod(array $overrides = []): PaymentMethod
    {
        static $methodNumber = 0;

        return PaymentMethod::create(array_merge([
            'code' => 'method-'.++$methodNumber,
            'name' => 'Payment Method',
            'type' => 'bank_transfer',
            'provider' => 'internal',
            'instructions' => 'Pay using bank transfer.',
            'configuration' => ['private_key' => 'not-for-api'],
            'is_active' => true,
            'sort_order' => $methodNumber,
        ], $overrides));
    }
}
