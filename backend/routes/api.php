<?php

use App\Http\Controllers\Api\V1\Admin\BrandController;
use App\Http\Controllers\Api\V1\Admin\CategoryController;
use App\Http\Controllers\Api\V1\Admin\CategorySpecificationController;
use App\Http\Controllers\Api\V1\Admin\DisputeController as AdminDisputeController;
use App\Http\Controllers\Api\V1\Admin\InventoryDashboardController as AdminInventoryDashboardController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Api\V1\Admin\PaymentMethodController as AdminPaymentMethodController;
use App\Http\Controllers\Api\V1\Admin\PricingPolicyController;
use App\Http\Controllers\Api\V1\Admin\RefundController as AdminRefundController;
use App\Http\Controllers\Api\V1\Admin\ReturnController as AdminReturnController;
use App\Http\Controllers\Api\V1\Admin\SellerApplicationController as AdminSellerApplicationController;
use App\Http\Controllers\Api\V1\Admin\SettlementController as AdminSettlementController;
use App\Http\Controllers\Api\V1\Admin\ShippingConfigurationController;
use App\Http\Controllers\Api\V1\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Api\V1\Admin\VoucherController as AdminVoucherController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Customer\AddressController as CustomerAddressController;
use App\Http\Controllers\Api\V1\Customer\CartController as CustomerCartController;
use App\Http\Controllers\Api\V1\Customer\CheckoutController as CustomerCheckoutController;
use App\Http\Controllers\Api\V1\Customer\DisputeController as CustomerDisputeController;
use App\Http\Controllers\Api\V1\Customer\OrderController as CustomerOrderController;
use App\Http\Controllers\Api\V1\Customer\OrderCreationController as CustomerOrderCreationController;
use App\Http\Controllers\Api\V1\Customer\ReturnController as CustomerReturnController;
use App\Http\Controllers\Api\V1\Customer\ShipmentTrackingController;
use App\Http\Controllers\Api\V1\EvidenceController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductImageController;
use App\Http\Controllers\Api\V1\ProductOptionController;
use App\Http\Controllers\Api\V1\ProductOptionValueController;
use App\Http\Controllers\Api\V1\ProductSpecificationController;
use App\Http\Controllers\Api\V1\ProductVariantController;
use App\Http\Controllers\Api\V1\RefundController;
use App\Http\Controllers\Api\V1\SellerApplicationController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\Vendor\DisputeController as VendorDisputeController;
use App\Http\Controllers\Api\V1\Vendor\InventoryDashboardController as VendorInventoryDashboardController;
use App\Http\Controllers\Api\V1\Vendor\OrderController as VendorOrderController;
use App\Http\Controllers\Api\V1\Vendor\ProfitAnalyticsController;
use App\Http\Controllers\Api\V1\Vendor\ReturnController as VendorReturnController;
use App\Http\Controllers\Api\V1\Vendor\SettlementController as VendorSettlementController;
use App\Http\Controllers\Api\V1\Vendor\ShipmentController as VendorShipmentController;
use App\Http\Controllers\Api\V1\Vendor\VoucherController as VendorVoucherController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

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

    Route::post('/webhooks/payments/{provider}', PaymentWebhookController::class)
        ->middleware('throttle:120,1');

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

        // Customer addresses
        Route::get('/addresses', [CustomerAddressController::class, 'index']);
        Route::post('/addresses', [CustomerAddressController::class, 'store']);
        Route::get('/addresses/{address}', [CustomerAddressController::class, 'show']);
        Route::put('/addresses/{address}', [CustomerAddressController::class, 'update']);
        Route::patch('/addresses/{address}', [CustomerAddressController::class, 'update']);
        Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy']);
        Route::patch('/addresses/{address}/default', [CustomerAddressController::class, 'makeDefault']);

        // Checkout preview
        Route::post('/checkout/preview', [CustomerCheckoutController::class, 'preview']);
        Route::post('/checkout/complete', [CustomerOrderCreationController::class, 'complete']);

        // Customer cart
        Route::get('/cart', [CustomerCartController::class, 'show']);
        Route::post('/cart/items', [CustomerCartController::class, 'addItem']);
        Route::patch('/cart/items/{cartItem}', [CustomerCartController::class, 'updateItem']);
        Route::delete('/cart/items/{cartItem}', [CustomerCartController::class, 'removeItem']);
        Route::delete('/cart', [CustomerCartController::class, 'clear']);

        // Customer orders
        Route::get('/orders', [CustomerOrderController::class, 'index']);
        Route::get('/orders/{order}', [CustomerOrderController::class, 'show']);
        Route::post('/orders/{order}/cancel', [CustomerOrderController::class, 'cancel']);
        Route::get('/orders/{order}/shipment', [ShipmentTrackingController::class, 'show']);
        Route::get('/returns', [CustomerReturnController::class, 'index']);
        Route::post('/orders/{order}/returns', [CustomerReturnController::class, 'store']);
        Route::get('/returns/{return}', [CustomerReturnController::class, 'show']);
        Route::post('/returns/{return}/cancel', [CustomerReturnController::class, 'cancel']);
        Route::post('/returns/{return}/shipment', [CustomerReturnController::class, 'shipment']);
        Route::post('/returns/{return}/disputes', [CustomerReturnController::class, 'openDispute']);
        Route::post('/orders/{order}/disputes', [CustomerReturnController::class, 'createOrderDispute']);
        Route::get('/disputes', [CustomerDisputeController::class, 'index']);
        Route::get('/disputes/{dispute}', [CustomerDisputeController::class, 'show']);
        Route::get('/returns/evidence/{evidence}', [EvidenceController::class, 'returnEvidence']);
        Route::get('/disputes/evidence/{evidence}', [EvidenceController::class, 'disputeEvidence']);

        // Vendor orders
        Route::get('/vendor/orders', [VendorOrderController::class, 'index']);
        Route::get('/vendor/orders/{order}', [VendorOrderController::class, 'show']);
        Route::patch('/vendor/orders/{order}/status', [VendorOrderController::class, 'updateStatus']);
        Route::get('/vendor/shipments', [VendorShipmentController::class, 'index']);
        Route::post('/vendor/orders/{order}/shipment', [VendorShipmentController::class, 'store']);
        Route::patch('/vendor/shipments/{shipment}', [VendorShipmentController::class, 'update']);
        Route::middleware('permission:returns.view')->group(function () {
            Route::get('/vendor/returns', [VendorReturnController::class, 'index']);
            Route::get('/vendor/returns/{return}', [VendorReturnController::class, 'show']);
        });
        Route::middleware('permission:returns.review')->group(function () {
            Route::patch('/vendor/returns/{return}/review', [VendorReturnController::class, 'review']);
            Route::patch('/vendor/returns/{return}/receive', [VendorReturnController::class, 'receive']);
            Route::patch('/vendor/returns/{return}/inspection', [VendorReturnController::class, 'inspect']);
        });
        Route::middleware('permission:disputes.view')->group(function () {
            Route::get('/vendor/disputes', [VendorDisputeController::class, 'index']);
            Route::get('/vendor/disputes/{dispute}', [VendorDisputeController::class, 'show']);
        });
        Route::middleware('permission:disputes.manage')->group(function () {
            Route::post('/vendor/orders/{order}/disputes', [VendorDisputeController::class, 'store']);
            Route::post('/vendor/disputes/{dispute}/responses', [VendorDisputeController::class, 'respond']);
        });
        Route::middleware('permission:vouchers.view')->group(function () {
            Route::get('/vendor/stores/{store}/vouchers', [VendorVoucherController::class, 'index']);
            Route::get('/vendor/stores/{store}/vouchers/{voucher}', [VendorVoucherController::class, 'show']);
            Route::get('/vendor/stores/{store}/vouchers/{voucher}/redemptions', [
                VendorVoucherController::class,
                'redemptions',
            ]);
        });
        Route::middleware('permission:vouchers.manage')->group(function () {
            Route::post('/vendor/stores/{store}/vouchers', [VendorVoucherController::class, 'store']);
            Route::put('/vendor/stores/{store}/vouchers/{voucher}', [
                VendorVoucherController::class,
                'update',
            ]);
            Route::delete('/vendor/stores/{store}/vouchers/{voucher}', [
                VendorVoucherController::class,
                'destroy',
            ]);
        });
        Route::get('/vendor/profit-analytics', [ProfitAnalyticsController::class, 'index']);
        Route::get('/vendor/settlement-estimates', [ProfitAnalyticsController::class, 'settlements']);
        Route::middleware('permission:settlements.view')->group(function () {
            Route::get('/vendor/settlements', [VendorSettlementController::class, 'settlements']);
            Route::get('/vendor/ledger', [VendorSettlementController::class, 'ledger']);
            Route::get('/vendor/balance', [VendorSettlementController::class, 'balance']);
            Route::get('/vendor/payouts', [VendorSettlementController::class, 'payouts']);
            Route::get('/vendor/payouts/{payout}', [VendorSettlementController::class, 'showPayout']);
        });
        Route::middleware('permission:payouts.request')->group(function () {
            Route::post('/vendor/payouts', [VendorSettlementController::class, 'requestPayout']);
            Route::post('/vendor/payouts/{payout}/cancel', [VendorSettlementController::class, 'cancelPayout']);
        });
        Route::put('/vendor/orders/{order}/profit-costs', [
            ProfitAnalyticsController::class,
            'updateCosts',
        ]);

        // Admin order management is restricted by role and granular permission.
        Route::prefix('admin')
            ->middleware('admin.order.role')
            ->group(function () {
                Route::middleware('permission:orders.view')->group(function () {
                    Route::get('/orders', [AdminOrderController::class, 'index']);
                    Route::get('/orders/{order}', [AdminOrderController::class, 'show']);
                    Route::get('/order-groups', [AdminOrderController::class, 'orderGroups']);
                    Route::get('/order-groups/{orderGroup}', [AdminOrderController::class, 'showOrderGroup']);
                });

                Route::middleware('permission:pricing.view')->get(
                    '/pricing-policies',
                    [PricingPolicyController::class, 'index']
                );
                Route::middleware('permission:pricing.manage')->group(function () {
                    Route::post('/pricing-policies', [PricingPolicyController::class, 'store']);
                    Route::put('/pricing-policies/{pricingPolicy}', [
                        PricingPolicyController::class,
                        'update',
                    ]);
                    Route::delete('/pricing-policies/{pricingPolicy}', [
                        PricingPolicyController::class,
                        'destroy',
                    ]);
                });

                Route::middleware('permission:vouchers.view')->group(function () {
                    Route::get('/vouchers', [AdminVoucherController::class, 'index']);
                    Route::get('/vouchers/{voucher}', [AdminVoucherController::class, 'show']);
                    Route::get('/vouchers/{voucher}/redemptions', [AdminVoucherController::class, 'redemptions']);
                    Route::get('/voucher-analytics', [AdminVoucherController::class, 'analytics']);
                    Route::get('/voucher-settings', [AdminVoucherController::class, 'settings']);
                });
                Route::middleware('permission:vouchers.manage')->group(function () {
                    Route::post('/vouchers', [AdminVoucherController::class, 'store']);
                    Route::put('/vouchers/{voucher}', [AdminVoucherController::class, 'update']);
                    Route::delete('/vouchers/{voucher}', [AdminVoucherController::class, 'destroy']);
                    Route::put('/voucher-settings', [AdminVoucherController::class, 'updateSettings']);
                });

                Route::patch('/orders/{order}/status', [AdminOrderController::class, 'updateStatus'])
                    ->middleware('permission:orders.manage');

                Route::middleware('permission:returns.view')->group(function () {
                    Route::get('/returns', [AdminReturnController::class, 'index']);
                    Route::get('/returns/{return}', [AdminReturnController::class, 'show']);
                    Route::get('/return-policy', [AdminReturnController::class, 'policy']);
                    Route::get('/return-policy/overrides', [AdminReturnController::class, 'overrides']);
                });
                Route::middleware('permission:returns.manage')->group(function () {
                    Route::patch('/returns/{return}/decision', [AdminReturnController::class, 'decision']);
                });
                Route::middleware('permission:returns.manage')
                    ->post('/returns/{return}/refund', [AdminReturnController::class, 'startRefund'])
                    ->middleware('permission:payments.manage');
                Route::middleware('permission:returns.policy.manage')->group(function () {
                    Route::patch('/return-policy', [AdminReturnController::class, 'updatePolicy']);
                    Route::post('/return-policy/overrides', [AdminReturnController::class, 'storeOverride']);
                    Route::delete('/return-policy/overrides/{override}', [AdminReturnController::class, 'deleteOverride']);
                });
                Route::middleware('permission:disputes.view')->group(function () {
                    Route::get('/disputes', [AdminDisputeController::class, 'index']);
                    Route::get('/disputes/{dispute}', [AdminDisputeController::class, 'show']);
                });
                Route::middleware('permission:disputes.manage')->group(function () {
                    Route::patch('/disputes/{dispute}/assign', [AdminDisputeController::class, 'assign']);
                    Route::post('/disputes/{dispute}/responses', [AdminDisputeController::class, 'respond']);
                });
                Route::middleware('permission:disputes.resolve')->group(function () {
                    Route::patch('/disputes/{dispute}/resolve', [AdminDisputeController::class, 'resolve']);
                    Route::patch('/disputes/{dispute}/close', [AdminDisputeController::class, 'close']);
                });
                Route::middleware('permission:disputes.resolve')
                    ->post('/disputes/{dispute}/refund', [AdminDisputeController::class, 'startRefund'])
                    ->middleware('permission:payments.manage');

                Route::middleware('permission:shipping.view')->group(function () {
                    Route::get('/shipping-methods', [ShippingConfigurationController::class, 'methods']);
                    Route::get('/shipping-zones', [ShippingConfigurationController::class, 'zones']);
                    Route::get('/shipping-rates', [ShippingConfigurationController::class, 'rates']);
                    Route::get('/shipments', [ShippingConfigurationController::class, 'shipments']);
                });
                Route::middleware('permission:shipping.manage')->group(function () {
                    Route::post('/shipping-methods', [ShippingConfigurationController::class, 'storeMethod']);
                    Route::put('/shipping-methods/{shippingMethod}', [
                        ShippingConfigurationController::class,
                        'updateMethod',
                    ]);
                    Route::delete('/shipping-methods/{shippingMethod}', [
                        ShippingConfigurationController::class,
                        'deleteMethod',
                    ]);
                    Route::post('/shipping-zones', [ShippingConfigurationController::class, 'storeZone']);
                    Route::put('/shipping-zones/{shippingZone}', [
                        ShippingConfigurationController::class,
                        'updateZone',
                    ]);
                    Route::delete('/shipping-zones/{shippingZone}', [
                        ShippingConfigurationController::class,
                        'deleteZone',
                    ]);
                    Route::post('/shipping-rates', [ShippingConfigurationController::class, 'storeRate']);
                    Route::put('/shipping-rates/{shippingRate}', [
                        ShippingConfigurationController::class,
                        'updateRate',
                    ]);
                    Route::delete('/shipping-rates/{shippingRate}', [
                        ShippingConfigurationController::class,
                        'deleteRate',
                    ]);
                });

                Route::middleware('permission:settlements.view')->group(function () {
                    Route::get('/settlements', [AdminSettlementController::class, 'settlements']);
                    Route::get('/ledger', [AdminSettlementController::class, 'ledger']);
                    Route::get('/settlement-holds', [AdminSettlementController::class, 'holds']);
                    Route::get('/settlement-policy', [AdminSettlementController::class, 'policy']);
                });
                Route::middleware('permission:settlements.manage')->patch(
                    '/settlement-policy',
                    [AdminSettlementController::class, 'updatePolicy']
                );
                Route::middleware('permission:ledger.adjust')->post(
                    '/ledger/adjustments',
                    [AdminSettlementController::class, 'adjustLedger']
                );
                Route::middleware('permission:payouts.view')->group(function () {
                    Route::get('/payouts', [AdminSettlementController::class, 'payouts']);
                    Route::get('/payouts/{payout}', [AdminSettlementController::class, 'showPayout']);
                });
                Route::middleware('permission:payouts.manage')->group(function () {
                    Route::patch('/payouts/{payout}/approve', [AdminSettlementController::class, 'approvePayout']);
                    Route::patch('/payouts/{payout}/reject', [AdminSettlementController::class, 'rejectPayout']);
                    Route::post('/payouts/{payout}/process', [AdminSettlementController::class, 'processPayout']);
                    Route::post('/payouts/{payout}/complete', [AdminSettlementController::class, 'completePayout']);
                    Route::post('/payouts/{payout}/fail', [AdminSettlementController::class, 'failPayout']);
                });
            });

        // Seller applications
        Route::prefix('seller-applications')->group(function () {

            Route::post('/', [SellerApplicationController::class, 'store']);

            // Keep /me before /{sellerApplication}
            Route::get('/me', [SellerApplicationController::class, 'me']);

            Route::get('/{sellerApplication}', [
                SellerApplicationController::class,
                'show',
            ]);
        });

        // Admin seller management - View
        Route::prefix('admin')
            ->middleware('permission:sellers.view')
            ->group(function () {

                Route::get('/seller-applications', [
                    AdminSellerApplicationController::class,
                    'index',
                ]);

                Route::get('/seller-applications/{sellerApplication}', [
                    AdminSellerApplicationController::class,
                    'show',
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
                    'index',
                ]);

                Route::get('/stores/{store}', [
                    AdminStoreController::class,
                    'show',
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
                    'index',
                ]);

                Route::get('/categories/{category}', [
                    CategoryController::class,
                    'show',
                ]);
            });

        // Admin category management - Create, Update and Delete
        Route::prefix('admin')
            ->middleware('permission:categories.manage')
            ->group(function () {

                Route::post('/categories', [
                    CategoryController::class,
                    'store',
                ]);

                Route::put('/categories/{category}', [
                    CategoryController::class,
                    'update',
                ]);

                Route::delete('/categories/{category}', [
                    CategoryController::class,
                    'destroy',
                ]);
            });

        // Admin Inventory Dashboard
        Route::prefix('admin/inventory')
            ->middleware('permission:inventory.dashboard.global.view')
            ->group(function () {
                Route::get('/summary', [
                    AdminInventoryDashboardController::class,
                    'summary',
                ]);

                Route::get('/low-stock', [
                    AdminInventoryDashboardController::class,
                    'lowStock',
                ]);
            });

        // Vendor Inventory Dashboard
        Route::prefix('vendor/inventory')
            ->middleware('permission:inventory.dashboard.store.view')
            ->group(function () {
                Route::get('/summary', [
                    VendorInventoryDashboardController::class,
                    'summary',
                ]);

                Route::get('/low-stock', [
                    VendorInventoryDashboardController::class,
                    'lowStock',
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
                Route::get('/payments', [AdminPaymentController::class, 'index']);
                Route::get('/payments/{payment}', [AdminPaymentController::class, 'show']);
                Route::get('/payment-events', [AdminPaymentController::class, 'events']);
                Route::get('/payment-reconciliations', [AdminPaymentController::class, 'reconciliations']);
                Route::get('/payment-reconciliation-candidates', [AdminPaymentController::class, 'reconciliationCandidates']);
            });

            Route::middleware('permission:payments.manage')->group(function () {
                Route::post('/payments/{payment}/reconcile', [AdminPaymentController::class, 'reconcile']);
            });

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

            // Initiate provider-side refunds; final status is webhook-owned.
            Route::middleware('permission:payments.manage')->group(function () {
                Route::post('/refunds/{refund}/initiate', [
                    AdminRefundController::class,
                    'initiate',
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

        Route::post('/payments/{payment}/cancel', [
            PaymentController::class,
            'cancel',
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
                    'setPrimary',
                ]);

                Route::delete('/{image}', [
                    ProductImageController::class,
                    'destroy',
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
                'index',
            ]);

            Route::get('/inventories/{inventory}', [
                InventoryController::class,
                'show',
            ]);

            Route::get('/inventories/{inventory}/movements', [
                InventoryController::class,
                'movements',
            ]);
        });

        // Create Inventory
        Route::middleware('permission:inventory.manage')->group(function () {

            Route::post('/products/{product}/inventory', [
                InventoryController::class,
                'storeProduct',
            ]);

            Route::post('/product-variants/{variant}/inventory', [
                InventoryController::class,
                'storeVariant',
            ]);
        });

        // Stock Management
        Route::middleware('permission:inventory.manage')->group(function () {

            Route::post('/inventories/{inventory}/stock-in', [
                InventoryController::class,
                'stockIn',
            ]);

            Route::post('/inventories/{inventory}/stock-out', [
                InventoryController::class,
                'stockOut',
            ]);

            Route::post('/inventories/{inventory}/adjust', [
                InventoryController::class,
                'adjust',
            ]);

            Route::post('/inventories/{inventory}/reserve', [
                InventoryController::class,
                'reserve',
            ]);

            Route::post('/inventories/{inventory}/release', [
                InventoryController::class,
                'release',
            ]);
        });
    });
});
