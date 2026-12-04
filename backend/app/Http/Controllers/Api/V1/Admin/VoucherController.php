<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminVoucherRequest;
use App\Http\Requests\VoucherSettingsRequest;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Modules\Voucher\Services\VoucherService;
use Illuminate\Http\JsonResponse;

class VoucherController extends Controller
{
    public function __construct(
        private readonly VoucherService $voucherService
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->adminVouchers()
                ->through(fn (Voucher $voucher): array => $this->presentVoucher($voucher)),
        ]);
    }

    public function show(Voucher $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher(
                $this->voucherService->adminVoucher((int) $voucher->id)
            ),
        ]);
    }

    public function store(AdminVoucherRequest $request): JsonResponse
    {
        $voucher = $this->voucherService->createPlatformVoucher(
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher($voucher),
        ], 201);
    }

    public function update(AdminVoucherRequest $request, Voucher $voucher): JsonResponse
    {
        $voucher = $this->voucherService->updatePlatformVoucher(
            $voucher,
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher($voucher),
        ]);
    }

    public function destroy(Voucher $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presentVoucher(
                $this->voucherService->deactivatePlatformVoucher($voucher)
            ),
        ]);
    }

    public function redemptions(Voucher $voucher): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->adminRedemptions($voucher)
                ->through(fn (VoucherRedemption $redemption): array => $this->presentRedemption($redemption)),
        ]);
    }

    public function analytics(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->analytics()
                ->through(fn (Voucher $voucher): array => [
                    ...$this->presentVoucher($voucher),
                    'redemptions_count' => (int) $voucher->redemptions_count,
                    'discount_minor' => (int) ($voucher->redemptions_sum_discount_minor ?? 0),
                    'seller_funded_minor' => (int) ($voucher->redemptions_sum_seller_funded_minor ?? 0),
                    'platform_funded_minor' => (int) ($voucher->redemptions_sum_platform_funded_minor ?? 0),
                ]),
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->settings(),
        ]);
    }

    public function updateSettings(VoucherSettingsRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->voucherService->updateSettings($request->validated()),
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
            'stores' => $voucher->stores?->map(fn ($store): array => [
                'id' => $store->id,
                'name' => $store->name,
            ])->values(),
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

    private function presentRedemption(VoucherRedemption $redemption): array
    {
        return [
            'id' => $redemption->id,
            'user' => $redemption->user ? [
                'id' => $redemption->user->id,
                'name' => $redemption->user->name,
                'email' => $redemption->user->email,
            ] : null,
            'order_group' => $redemption->orderGroup ? [
                'id' => $redemption->orderGroup->id,
                'number' => $redemption->orderGroup->order_group_number,
            ] : null,
            'discount_minor' => $redemption->discount_minor,
            'seller_funded_minor' => $redemption->seller_funded_minor,
            'platform_funded_minor' => $redemption->platform_funded_minor,
            'redeemed_at' => $redemption->redeemed_at,
        ];
    }
}
