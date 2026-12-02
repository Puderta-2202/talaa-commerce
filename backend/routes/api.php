<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\V1\SellerApplicationController;
use App\Http\Controllers\Api\V1\Admin\SellerApplicationController as AdminSellerApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Api\V1\Admin\CategoryController;
use App\Http\Controllers\Api\V1\Admin\BrandController;
use App\Http\Controllers\Api\V1\Admin\CategorySpecificationController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductImageController;
use App\Http\Controllers\Api\V1\ProductOptionController;
use App\Http\Controllers\Api\V1\ProductOptionValueController;
use App\Http\Controllers\Api\V1\ProductVariantController;
use App\Http\Controllers\Api\V1\ProductSpecificationController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\Admin\InventoryDashboardController as AdminInventoryDashboardController;
use App\Http\Controllers\Api\V1\Vendor\InventoryDashboardController as VendorInventoryDashboardController;
use App\Http\Controllers\Api\V1\Admin\RefundController as AdminRefundController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\Admin\PaymentMethodController as AdminPaymentMethodController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\RefundController;

Route::prefix('v1')->group(function () {

    // Public health check
    Route::get('/health', function () {
        return response()->json([
            'success' => true,
            'message' => 'Talaa Commerce API is running.',
            'data' => [
                'application' => 'Talaa Commerce',
                'version' => '1.0.0',
                'environment' => app()->environment(),
            ],
        ]);
    });

    // Authentication endpoints
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1');

    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');

    // Authenticated customer endpoints
    Route::middleware('auth:sanctum')->group(function () {

        Route::get('/user', function (Request $request) {
            return response()->json([
                'success' => true,
                'data' => $request->user(),
            ]);
        });

        Route::post('/logout', [AuthController::class, 'logout']);

        Route::get('/me', [AuthController::class, 'me']);

        // Seller applications
        Route::prefix('seller-applications')->group(function () {

            Route::post('/', [SellerApplicationController::class, 'store']);

            // Keep /me before /{sellerApplication}
            Route::get('/me', [SellerApplicationController::class, 'me']);

            Route::get('/{sellerApplication}', [
                SellerApplicationController::class,
                'show'
            ]);
        });

        // Admin seller management - View
        Route::prefix('admin')
            ->middleware('permission:sellers.view')
            ->group(function () {

                Route::get('/seller-applications', [
                    AdminSellerApplicationController::class,
                    'index'
                ]);

                Route::get('/seller-applications/{sellerApplication}', [
                    AdminSellerApplicationController::class,
                    'show'
                ]);
            });

        // Admin seller management - Approve and Reject
        Route::prefix('admin')->group(function () {

            Route::post(
                '/seller-applications/{sellerApplication}/approve',
                [AdminSellerApplicationController::class, 'approve']
            )->middleware('permission:sellers.approve');

            Route::post(
                '/seller-applications/{sellerApplication}/reject',
                [AdminSellerApplicationController::class, 'reject']
            )->middleware('permission:sellers.reject');

        });

        // Admin store management - View
        Route::prefix('admin')
            ->middleware('permission:stores.view')
            ->group(function () {

                Route::get('/stores', [
                    AdminStoreController::class,
                    'index'
                ]);

                Route::get('/stores/{store}', [
                    AdminStoreController::class,
                    'show'
                ]);
            });

        // Admin store management - Activate and Reject
        Route::prefix('admin')->group(function () {

            Route::post(
                '/stores/{store}/activate',
                [AdminStoreController::class, 'activate']
            )->middleware('permission:stores.approve');

            Route::post(
                '/stores/{store}/reject',
                [AdminStoreController::class, 'reject']
            )->middleware('permission:stores.reject');

        });

        // Admin category management - View
        Route::prefix('admin')
            ->middleware('permission:categories.view')
            ->group(function () {

                Route::get('/categories', [
                    CategoryController::class,
                    'index'
                ]);

                Route::get('/categories/{category}', [
                    CategoryController::class,
                    'show'
                ]);
            });

        // Admin category management - Create, Update and Delete
        Route::prefix('admin')
            ->middleware('permission:categories.manage')
            ->group(function () {

                Route::post('/categories', [
                    CategoryController::class,
                    'store'
                ]);

                Route::put('/categories/{category}', [
                    CategoryController::class,
                    'update'
                ]);

                Route::delete('/categories/{category}', [
                    CategoryController::class,
                    'destroy'
                ]);
            });
        
        // Admin Inventory Dashboard
        Route::prefix('admin/inventory')
            ->middleware('permission:inventory.dashboard.global.view')
            ->group(function () {
                Route::get('/summary', [
                    AdminInventoryDashboardController::class,
                    'summary'
                ]);

                Route::get('/low-stock', [
                    AdminInventoryDashboardController::class,
                    'lowStock'
                ]);
            });

        // Vendor Inventory Dashboard
        Route::prefix('vendor/inventory')
            ->middleware('permission:inventory.dashboard.store.view')
            ->group(function () {
                Route::get('/summary', [
                    VendorInventoryDashboardController::class,
                    'summary'
                ]);

                Route::get('/low-stock', [
                    VendorInventoryDashboardController::class,
                    'lowStock'
                ]);
            });
                
        // ==========================================
        // CATEGORY SPECIFICATIONS
        // ==========================================

        Route::prefix('admin')
            ->group(function () {
                Route::middleware('permission:categories.view')
                    ->get(
                        '/category-specifications',
                        [CategorySpecificationController::class, 'index']
                    );

                Route::middleware('permission:categories.view')
                    ->get(
                        '/category-specifications/{categorySpecification}',
                        [CategorySpecificationController::class, 'show']
                    );

                Route::middleware('permission:categories.manage')
                    ->post(
                        '/category-specifications',
                        [CategorySpecificationController::class, 'store']
                    );

                Route::middleware('permission:categories.manage')
                    ->put(
                        '/category-specifications/{categorySpecification}',
                        [CategorySpecificationController::class, 'update']
                    );

                Route::middleware('permission:categories.manage')
                    ->delete(
                        '/category-specifications/{categorySpecification}',
                        [CategorySpecificationController::class, 'destroy']
                    );
            });
        
        // Admin Payment Method Management
        Route::prefix('admin')->group(function () {

            Route::middleware('permission:payments.view')->group(function () {
                Route::get('/payment-methods', [
                    AdminPaymentMethodController::class,
                    'index',
                ]);

                Route::get('/payment-methods/{paymentMethod}', [
                    AdminPaymentMethodController::class,
                    'show',
                ]);
            });

            Route::middleware('permission:payments.manage')->group(function () {
                Route::post('/payment-methods', [
                    AdminPaymentMethodController::class,
                    'store',
                ]);

                Route::put('/payment-methods/{paymentMethod}', [
                    AdminPaymentMethodController::class,
                    'update',
                ]);

                Route::delete('/payment-methods/{paymentMethod}', [
                    AdminPaymentMethodController::class,
                    'destroy',
                ]);
            });
        });

        // ==========================================
        // ADMIN REFUND MANAGEMENT
        // ==========================================

        Route::prefix('admin')->group(function () {

            // View refunds
            Route::middleware('permission:payments.view')->group(function () {
                Route::get('/refunds', [
                    AdminRefundController::class,
                    'index',
                ]);

                Route::get('/refunds/{refund}', [
                    AdminRefundController::class,
                    'show',
                ]);
            });

            // Manage refunds
            Route::middleware('permission:payments.manage')->group(function () {
                Route::patch('/refunds/{refund}/processing', [
                    AdminRefundController::class,
                    'processing',
                ]);

                Route::patch('/refunds/{refund}/success', [
                    AdminRefundController::class,
                    'success',
                ]);

                Route::patch('/refunds/{refund}/failed', [
                    AdminRefundController::class,
                    'failed',
                ]);

                Route::patch('/refunds/{refund}/cancel', [
                    AdminRefundController::class,
                    'cancel',
                ]);
            });
        });
        
        // Payment Methods - Customer
        Route::get('/payment-methods', [
            PaymentMethodController::class,
            'index',
        ]);

        Route::get('/payment-methods/{paymentMethod}', [
            PaymentMethodController::class,
            'show',
        ]);

        // ==========================================
        // PAYMENT - CUSTOMER
        // ==========================================

        Route::get('/payments', [
            PaymentController::class,
            'index',
        ]);

        Route::post('/order-groups/{orderGroup}/payment', [
            PaymentController::class,
            'store',
        ]);

        Route::post('/orders/{order}/cod-payment', [
            PaymentController::class,
            'storeCod',
        ]);

        Route::get('/payments/{payment}', [
            PaymentController::class,
            'show',
        ]);

        // ==========================================
        // REFUND - CUSTOMER
        // ==========================================

        Route::get('/refunds', [
            RefundController::class,
            'index',
        ]);

        Route::post('/payments/{payment}/refunds', [
            RefundController::class,
            'store',
        ]);

        Route::get('/refunds/{refund}', [
            RefundController::class,
            'show',
        ]);

        // Product Management
        Route::middleware('permission:products.view')->group(function () {
            Route::get('/products', [ProductController::class, 'index']);
            Route::get('/products/{product}', [ProductController::class, 'show']);
        });

        Route::middleware('permission:products.create')->group(function () {
            Route::post('/products', [ProductController::class, 'store']);
        });

        Route::middleware('permission:products.update')->group(function () {
            Route::put('/products/{product}', [ProductController::class, 'update']);
        });

        Route::middleware('permission:products.delete')->group(function () {
            Route::delete('/products/{product}', [ProductController::class, 'destroy']);
        });

        // ==========================================
        // PRODUCT OPTIONS
        // ==========================================

        Route::middleware('permission:products.view')
            ->get('/products/{product}/options', [ProductOptionController::class, 'index']);

        Route::middleware('permission:products.update')
            ->post('/products/{product}/options', [ProductOptionController::class, 'store']);

        Route::middleware('permission:products.update')
            ->put('/product-options/{option}', [ProductOptionController::class, 'update']);

        Route::middleware('permission:products.update')
            ->delete('/product-options/{option}', [ProductOptionController::class, 'destroy']);

        // ==========================================
        // PRODUCT OPTION VALUES
        // ==========================================

        Route::middleware('permission:products.view')
            ->get('/product-options/{option}/values', [ProductOptionValueController::class, 'index']);

        Route::middleware('permission:products.update')
            ->post('/product-options/{option}/values', [ProductOptionValueController::class, 'store']);

        Route::middleware('permission:products.update')
            ->put('/product-option-values/{optionValue}', [ProductOptionValueController::class, 'update']);

        Route::middleware('permission:products.update')
            ->delete('/product-option-values/{optionValue}', [ProductOptionValueController::class, 'destroy']);

        // ==========================================
        // PRODUCT VARIANTS
        // ==========================================

        Route::middleware('permission:products.view')
            ->get('/products/{product}/variants', [ProductVariantController::class, 'index']);

        Route::middleware('permission:products.update')
            ->post('/products/{product}/variants', [ProductVariantController::class, 'store']);

        Route::middleware('permission:products.view')
            ->get('/products/{product}/variants/{variant}', [ProductVariantController::class, 'show']);

        Route::middleware('permission:products.update')
            ->put('/products/{product}/variants/{variant}', [ProductVariantController::class, 'update']);

        Route::middleware('permission:products.update')
            ->delete('/products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy']);

        // Brand Management
        Route::prefix('admin')->group(function () {
            Route::middleware('permission:brands.view')->group(function () {
                Route::get('/brands', [BrandController::class, 'index']);
                Route::get('/brands/{brand}', [BrandController::class, 'show']);
            });

            Route::middleware('permission:brands.manage')->group(function () {
                Route::post('/brands', [BrandController::class, 'store']);
                Route::put('/brands/{brand}', [BrandController::class, 'update']);
                Route::delete('/brands/{brand}', [BrandController::class, 'destroy']);
            });
        });

        // Product Specifications
        Route::prefix('products/{product}/specifications')->group(function () {
            Route::get('/templates', [ProductSpecificationController::class, 'templates'])
                ->middleware('permission:products.view');

            Route::get('/', [ProductSpecificationController::class, 'index'])
                ->middleware('permission:products.view');

            Route::post('/', [ProductSpecificationController::class, 'store'])
                ->middleware('permission:products.update');

            Route::put('/{specification}', [ProductSpecificationController::class, 'update'])
                ->middleware('permission:products.update');

            Route::delete('/{specification}', [ProductSpecificationController::class, 'destroy'])
                ->middleware('permission:products.update');
        });
               
        // Product Image Management
        Route::prefix('products/{product}/images')->group(function () {

            // View product images
            Route::middleware('permission:products.view')->group(function () {
                Route::get('/', [ProductImageController::class, 'index']);
            });

            // Manage product images
            Route::middleware('permission:products.update')->group(function () {
                Route::post('/', [ProductImageController::class, 'store']);

                Route::put('/reorder', [ProductImageController::class, 'reorder']);

                Route::put('/{image}/primary', [
                    ProductImageController::class,
                    'setPrimary'
                ]);

                Route::delete('/{image}', [
                    ProductImageController::class,
                    'destroy'
                ]);
            });
        });

        // Store management
        Route::prefix('stores')->group(function () {
            Route::post('/', [StoreController::class, 'store']);
            Route::get('/', [StoreController::class, 'index']);
            Route::get('/{store}', [StoreController::class, 'show']);
            Route::put('/{store}', [StoreController::class, 'update']);
        });

        // ==========================================
        // INVENTORY MANAGEMENT
        // ==========================================

        // View Inventory
        Route::middleware('permission:inventory.view')->group(function () {

            Route::get('/inventories', [
                InventoryController::class,
                'index'
            ]);

            Route::get('/inventories/{inventory}', [
                InventoryController::class,
                'show'
            ]);

            Route::get('/inventories/{inventory}/movements', [
                InventoryController::class,
                'movements'
            ]);
        });

        // Create Inventory
        Route::middleware('permission:inventory.manage')->group(function () {

            Route::post('/products/{product}/inventory', [
                InventoryController::class,
                'storeProduct'
            ]);

            Route::post('/product-variants/{variant}/inventory', [
                InventoryController::class,
                'storeVariant'
            ]);
        });

        // Stock Management
        Route::middleware('permission:inventory.manage')->group(function () {

            Route::post('/inventories/{inventory}/stock-in', [
                InventoryController::class,
                'stockIn'
            ]);

            Route::post('/inventories/{inventory}/stock-out', [
                InventoryController::class,
                'stockOut'
            ]);

            Route::post('/inventories/{inventory}/adjust', [
                InventoryController::class,
                'adjust'
            ]);

            Route::post('/inventories/{inventory}/reserve', [
                InventoryController::class,
                'reserve'
            ]);

            Route::post('/inventories/{inventory}/release', [
                InventoryController::class,
                'release'
            ]);
        });
    });
});
