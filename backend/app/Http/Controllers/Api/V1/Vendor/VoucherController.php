<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\VendorVoucherRequest;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Voucher\Services\VoucherService;
use Illuminate\Http\JsonResponse;

class VoucherController extends Controller
{
    public function __construct(
        private readonly VoucherService $voucherService,
        private readonly OrderAccessService $orderAccessService
    ) {}

    public function index(int $store): JsonResponse
    {
        abort_unless(
            $this->orderAccessService->canAccessStore(request()->user(), $store),
            404
        );

        return response()->json([
            'success' => true,
            'data' => $this->voucherService->sellerVouchers($store)
                ->through(fn (Voucher $voucher): array => $this->presentVoucher($voucher)),
        ]);
    }

    public function show(int $store, int $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher(
                $this->voucherService->sellerVoucher(
                    request()->user(),
                    $store,
                    $voucher,
                    $this->orderAccessService
                )
            ),
        ]);
    }

    public function store(VendorVoucherRequest $request, int $store): JsonResponse
    {
        $voucher = $this->voucherService->createSellerVoucher(
            $request->user(),
            $store,
            $request->validated(),
            $this->orderAccessService
        );

        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher($voucher),
        ], 201);
    }

    public function update(
        VendorVoucherRequest $request,
        int $store,
        int $voucher
    ): JsonResponse {
        $updated = $this->voucherService->updateSellerVoucher(
            $request->user(),
            $store,
            $voucher,
            $request->validated(),
            $this->orderAccessService
        );

        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher($updated),
        ]);
    }

    public function destroy(int $store, int $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher(
                $this->voucherService->deactivateSellerVoucher(
                    request()->user(),
                    $store,
                    $voucher,
                    $this->orderAccessService
                )
            ),
        ]);
    }

    public function redemptions(int $store, int $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->sellerRedemptions(
                $store,
                $voucher,
                request()->user(),
                $this->orderAccessService
            )->through(fn (VoucherRedemption $redemption): array => [
                'id' => $redemption->id,
                'user' => $redemption->user ? [
                    'id' => $redemption->user->id,
                    'name' => $redemption->user->name,
                ] : null,
                'order_group' => $redemption->orderGroup ? [
                    'id' => $redemption->orderGroup->id,
                    'number' => $redemption->orderGroup->order_group_number,
                ] : null,
                'discount_minor' => $redemption->discount_minor,
                'seller_funded_minor' => $redemption->seller_funded_minor,
                'platform_funded_minor' => $redemption->platform_funded_minor,
                'redeemed_at' => $redemption->redeemed_at,
            ]),
        ]);
    }

    private function presentVoucher(Voucher $voucher): array
    {
        return [
            'id' => $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'description' => $voucher->description,
            'sponsor' => $voucher->sponsor,
            'store_id' => $voucher->store_id,
            'discount_type' => $voucher->discount_type,
            'discount_value_bps' => $voucher->discount_value_bps,
            'discount_value_minor' => $voucher->discount_value_minor,
            'maximum_discount_minor' => $voucher->maximum_discount_minor,
            'minimum_purchase_minor' => $voucher->minimum_purchase_minor,
            'min_eligible_items' => $voucher->min_eligible_items,
            'starts_at' => $voucher->starts_at,
            'ends_at' => $voucher->ends_at,
            'usage_limit' => $voucher->usage_limit,
            'per_user_usage_limit' => $voucher->per_user_usage_limit,
            'is_active' => $voucher->is_active,
            'products' => $voucher->products?->map(fn ($product): array => [
                'id' => $product->id,
                'name' => $product->name,
            ])->values(),
            'categories' => $voucher->categories?->map(fn ($category): array => [
                'id' => $category->id,
                'name' => $category->name,
            ])->values(),
            'redemptions_count' => $voucher->redemptions_count ?? null,
            'created_at' => $voucher->created_at,
            'updated_at' => $voucher->updated_at,
        ];
    }
}
