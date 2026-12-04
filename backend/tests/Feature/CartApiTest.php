<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_cart_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/cart')->assertUnauthorized();
        $this->postJson('/api/v1/cart/items', ['product_id' => 1])->assertUnauthorized();
        $this->patchJson('/api/v1/cart/items/1', ['quantity' => 2])->assertUnauthorized();
        $this->deleteJson('/api/v1/cart/items/1')->assertUnauthorized();
        $this->deleteJson('/api/v1/cart')->assertUnauthorized();
    }

    public function test_customer_can_add_items_from_multiple_stores_using_database_prices(): void
    {
        $customer = $this->createUser();
        $firstStore = $this->createStore();
        $secondStore = $this->createStore('Second Store');
        $firstProduct = $this->createProduct($firstStore, ['price' => '12.50']);
        $secondProduct = $this->createProduct($secondStore, [
            'name' => 'Second product',
            'sku' => 'SKU-2',
            'price' => '7.25',
        ]);
        $firstInventory = $this->createInventory($firstProduct, 8, 2);
        $this->createInventory($secondProduct, 4);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $firstProduct->id,
            'quantity' => 2,
            'price' => '0.01',
        ])
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '25.00')
            ->assertJsonPath('data.stores.0.items.0.unit_price', '12.50')
            ->assertJsonPath('data.stores.0.items.0.available_quantity', 6);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $firstProduct->id,
            'quantity' => 1,
        ])
            ->assertCreated()
            ->assertJsonPath('data.items_count', 1)
            ->assertJsonPath('data.stores.0.items.0.quantity', 3)
            ->assertJsonPath('data.subtotal', '37.50');

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $secondProduct->id,
            'quantity' => 2,
        ])
            ->assertCreated()
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.quantity_count', 5)
            ->assertJsonPath('data.subtotal', '52.00')
            ->assertJsonCount(2, 'data.stores');

        $this->assertSame(8, $firstInventory->fresh()->quantity);
        $this->assertSame(2, $firstInventory->fresh()->reserved_quantity);
    }

    public function test_variable_product_requires_its_active_variant_and_uses_variant_price(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $product = $this->createProduct($store, [
            'product_type' => 'variable',
            'price' => '99.00',
        ]);
        $variant = $this->createVariant($product, ['price' => '15.75']);
        $this->createInventory($product, 6, 1, $variant);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
        ])
            ->assertCreated()
            ->assertJsonPath('data.stores.0.items.0.unit_price', '15.75')
            ->assertJsonPath('data.stores.0.items.0.subtotal', '31.50')
            ->assertJsonPath('data.subtotal', '31.50');
    }

    public function test_inactive_products_variants_and_stores_cannot_be_added(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $draftProduct = $this->createProduct($store, ['status' => 'draft']);
        $this->createInventory($draftProduct, 5);
        $inactiveStore = $this->createStore('Inactive Store', ['status' => 'inactive']);
        $inactiveStoreProduct = $this->createProduct($inactiveStore);
        $this->createInventory($inactiveStoreProduct, 5);
        $variableProduct = $this->createProduct($store, [
            'product_type' => 'variable',
            'sku' => 'VAR-1',
        ]);
        $inactiveVariant = $this->createVariant($variableProduct, ['is_active' => false]);
        $this->createInventory($variableProduct, 5, 0, $inactiveVariant);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', ['product_id' => $draftProduct->id])
            ->assertUnprocessable();
        $this->postJson('/api/v1/cart/items', ['product_id' => $inactiveStoreProduct->id])
            ->assertUnprocessable();
        $this->postJson('/api/v1/cart/items', [
            'product_id' => $variableProduct->id,
            'product_variant_id' => $inactiveVariant->id,
        ])->assertUnprocessable();
    }

    public function test_stock_validation_accounts_for_reserved_quantity_and_untracked_inventory(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $trackedProduct = $this->createProduct($store);
        $inventory = $this->createInventory($trackedProduct, 5, 3);
        $untrackedProduct = $this->createProduct($store, [
            'name' => 'Untracked product',
            'sku' => 'SKU-UNTRACKED',
        ]);
        $untrackedInventory = $this->createInventory($untrackedProduct, 0);
        $untrackedInventory->update(['track_inventory' => false]);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $trackedProduct->id,
            'quantity' => 3,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $untrackedProduct->id,
            'quantity' => 10,
        ])
            ->assertCreated()
            ->assertJsonPath('data.stores.0.items.0.available_quantity', null)
            ->assertJsonPath('data.stores.0.items.0.is_available', true);

        $this->assertSame(5, $inventory->fresh()->quantity);
        $this->assertSame(3, $inventory->fresh()->reserved_quantity);
    }

    public function test_missing_inventory_is_rejected(): void
    {
        $customer = $this->createUser();
        $product = $this->createProduct($this->createStore());
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');
    }

    public function test_quantity_can_be_updated_and_excess_stock_is_rejected(): void
    {
        $customer = $this->createUser();
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 4, 1);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertCreated();
        $item = CartItem::query()->firstOrFail();

        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.quantity', 3);

        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(3, $item->fresh()->quantity);
    }

    public function test_customer_cannot_modify_another_users_cart_item(): void
    {
        $owner = $this->createUser();
        $intruder = $this->createUser('intruder@example.test');
        $product = $this->createProduct($this->createStore());
        $this->createInventory($product, 5);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])
            ->assertCreated();
        $item = CartItem::query()->firstOrFail();

        Sanctum::actingAs($intruder);
        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.items_count', 0);
        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 2])
            ->assertNotFound();
        $this->deleteJson("/api/v1/cart/items/{$item->id}")->assertNotFound();

        $this->assertDatabaseHas('cart_items', ['id' => $item->id]);
    }

    public function test_unavailable_existing_items_are_visible_excluded_from_total_and_removable(): void
    {
        $customer = $this->createUser();
        $product = $this->createProduct($this->createStore(), ['price' => '10.00']);
        $inventory = $this->createInventory($product, 5);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertCreated();
        $item = CartItem::query()->firstOrFail();
        $inventory->update(['quantity' => 1]);

        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.is_available', false)
            ->assertJsonPath('data.stores.0.items.0.unavailable_reason', 'The requested quantity exceeds available stock.')
            ->assertJsonPath('data.stores.0.items.0.subtotal', '0.00')
            ->assertJsonPath('data.subtotal', '0.00');

        $inventory->update(['quantity' => 5]);
        $product->delete();

        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.is_available', false)
            ->assertJsonPath('data.stores.0.items.0.unavailable_reason', 'Product is no longer available.')
            ->assertJsonPath('data.subtotal', '0.00');

        $this->deleteJson("/api/v1/cart/items/{$item->id}")
            ->assertOk()
            ->assertJsonPath('data.items_count', 0);
    }

    public function test_customer_can_remove_items_and_clear_the_cart(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $firstProduct = $this->createProduct($store);
        $secondProduct = $this->createProduct($store, ['sku' => 'SKU-2']);
        $this->createInventory($firstProduct, 5);
        $this->createInventory($secondProduct, 5);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', ['product_id' => $firstProduct->id])->assertCreated();
        $this->postJson('/api/v1/cart/items', ['product_id' => $secondProduct->id])->assertCreated();
        $firstItem = CartItem::query()->orderBy('id')->firstOrFail();

        $this->deleteJson("/api/v1/cart/items/{$firstItem->id}")
            ->assertOk()
            ->assertJsonPath('data.items_count', 1);
        $this->deleteJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.items_count', 0)
            ->assertJsonPath('data.subtotal', '0.00');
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
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->decimal('price', 15, 2);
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
}
