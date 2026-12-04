<?php

namespace App\Modules\Checkout\Services;

use App\Models\PricingPolicy;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PricingEngine
{
    private const MAX_ORDER_AMOUNT_MINOR = 999_999_999_999_999;

    private const RATE_FIELDS = [
        'commission_rate_bps',
        'service_fee_rate_bps',
        'fixed_fee_idr',
        'fixed_fee_basis',
        'seller_discount_rate_bps',
        'store_voucher_rate_bps',
        'platform_voucher_rate_bps',
        'buyer_service_fee_rate_bps',
        'buyer_fixed_fee_per_unit_idr',
        'tax_rate_bps',
        'tax_basis',
    ];

    /**
     * @return array{items: Collection, totals: array<string, int|null>, policies: array}
     */
    public function priceItems(Collection $items, ?array $voucher = null): array
    {
        $policies = PricingPolicy::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('scope_key');
        $platformPolicy = $policies->get('platform');

        if (! $platformPolicy) {
            throw ValidationException::withMessages([
                'pricing' => 'An active platform pricing policy must be configured before orders can be created.',
            ]);
        }

        $pricedItems = collect();
        $totals = [
            'gross_subtotal_minor' => 0,
            'seller_discount_minor' => 0,
            'store_voucher_minor' => 0,
            'platform_voucher_minor' => 0,
            'seller_promotion_minor' => 0,
            'platform_promotion_minor' => 0,
            'total_discount_minor' => 0,
            'buyer_product_amount_minor' => 0,
            'buyer_service_fee_minor' => 0,
            'buyer_fixed_fee_minor' => 0,
            'buyer_subtotal_minor' => 0,
            'commission_minor' => 0,
            'service_fee_minor' => 0,
            'fixed_fee_minor' => 0,
            'seller_settlement_minor' => 0,
            'tax_minor' => 0,
            'tax_configured' => true,
        ];
        $policySnapshots = [];
        $orderFixedFeeConfigs = [];
        $platformCheckoutFee = $platformPolicy->fixed_fee_basis === 'per_checkout'
            ? [
                'amount_minor' => $this->idrToMinor((int) ($platformPolicy->fixed_fee_idr ?? 0)),
                'basis' => 'per_checkout',
                'policy_source' => [
                    'scope' => 'platform',
                    'scope_key' => 'platform',
                    'policy_id' => $platformPolicy->id,
                ],
            ]
            : null;
        $voucherAllocationResult = $this->voucherAllocations($items, $policies, $voucher);
        $voucherAllocations = $voucherAllocationResult['allocations'];
        if ($voucher !== null) {
            $voucher['discount_basis_subtotal_minor'] = $voucherAllocationResult['basis_minor'];
        }

        foreach ($items as $item) {
            $product = $item['product'];
            $effective = $this->effectivePolicy(
                $policies,
                (int) $item['store_id'],
                $product->category_id === null ? null : (int) $product->category_id
            );
            $gross = $item['subtotal_cents'];
            $sellerDiscount = $this->percentage($gross, $effective['seller_discount_rate_bps']);
            $storeVoucher = $this->percentage($gross, $effective['store_voucher_rate_bps']);
            if ($sellerDiscount > $gross - $storeVoucher) {
                throw ValidationException::withMessages([
                    'pricing' => 'Configured seller-funded discounts exceed the item price.',
                ]);
            }

            $voucherDiscount = $voucherAllocations[(int) ($item['cart_item_id'] ?? 0)] ?? 0;
            $sellerPromotion = ($voucher['sponsor'] ?? null) === 'seller'
                ? $voucherDiscount
                : 0;
            $platformPromotion = ($voucher['sponsor'] ?? null) === 'platform'
                ? $voucherDiscount
                : 0;
            $sellerNet = $gross - $sellerDiscount - $storeVoucher - $sellerPromotion;
            $platformVoucher = $this->percentage(
                $sellerNet,
                $effective['platform_voucher_rate_bps']
            );
            $buyerProductAmount = $sellerNet - $platformVoucher - $platformPromotion;
            $commission = $this->percentage($sellerNet, $effective['commission_rate_bps']);
            $serviceFee = $this->percentage($sellerNet, $effective['service_fee_rate_bps']);
            $fixedFeeBasis = $platformCheckoutFee !== null
                ? null
                : ($effective['fixed_fee_basis'] ?? 'per_order');
            if ($fixedFeeBasis === 'per_checkout') {
                throw ValidationException::withMessages([
                    'pricing' => 'The per_checkout fixed fee must be configured by the platform policy.',
                ]);
            }
            $fixedFeeIdr = $platformCheckoutFee !== null
                ? 0
                : (int) ($effective['fixed_fee_idr'] ?? 0);
            $fixedFee = $fixedFeeBasis === 'per_unit'
                ? $this->multiplyIdrByQuantity($fixedFeeIdr, (int) $item['quantity'])
                : 0;
            if ($fixedFeeBasis !== null) {
                $orderFixedFeeConfigs[$item['store_id']][] = [
                    'amount_idr' => $fixedFeeIdr,
                    'basis' => $fixedFeeBasis,
                    'policy_source' => $effective['fixed_fee_policy_source'],
                ];
            }
            $buyerServiceFee = $this->percentage(
                $buyerProductAmount,
                $effective['buyer_service_fee_rate_bps']
            );
            $buyerFixedFee = $this->multiplyIdrByQuantity(
                $effective['buyer_fixed_fee_per_unit_idr'],
                (int) $item['quantity']
            );
            $sellerRemainder = $sellerNet - $commission;
            if ($sellerRemainder < 0) {
                throw ValidationException::withMessages([
                    'pricing' => 'Configured seller fees exceed the seller net amount.',
                ]);
            }
            $sellerRemainder -= $serviceFee;
            if ($sellerRemainder < 0) {
                throw ValidationException::withMessages([
                    'pricing' => 'Configured seller fees exceed the seller net amount.',
                ]);
            }
            $settlement = $sellerRemainder - $fixedFee;
            if ($settlement < 0) {
                throw ValidationException::withMessages([
                    'pricing' => 'Configured seller fees exceed the seller net amount.',
                ]);
            }

            $taxBase = match ($effective['tax_basis']) {
                'gross' => $gross,
                'after_seller_discounts' => $sellerNet,
                'after_all_discounts' => $buyerProductAmount,
                default => null,
            };
            $tax = $effective['tax_rate_bps'] === null || $taxBase === null
                ? null
                : $this->percentage($taxBase, $effective['tax_rate_bps']);

            $buyerSubtotal = $this->safeAdd(
                $this->safeAdd($buyerProductAmount, $buyerServiceFee),
                $buyerFixedFee
            );
            $lineTotal = $tax === null ? null : $this->safeAdd($buyerSubtotal, $tax);
            $discount = $this->safeAdd(
                $this->safeAdd(
                    $this->safeAdd($sellerDiscount, $storeVoucher),
                    $platformVoucher
                ),
                $voucherDiscount
            );
            $item['discount_amount'] = $this->minorToDecimal($discount);
            $item['tax_amount'] = $tax === null ? null : $this->minorToDecimal($tax);
            $item['total'] = $lineTotal === null ? null : $this->minorToDecimal($lineTotal);
            $item['seller_settlement_amount'] = $this->minorToDecimal($settlement);
            $item['pricing_snapshot'] = [
                'currency' => 'IDR',
                'arithmetic_unit' => 'one_hundredth_idr',
                'gross_subtotal_minor' => $gross,
                'seller_discount_minor' => $sellerDiscount,
                'store_voucher_minor' => $storeVoucher,
                'platform_voucher_minor' => $platformVoucher,
                'seller_promotion_minor' => $sellerPromotion,
                'platform_promotion_minor' => $platformPromotion,
                'voucher_discount_minor' => $voucherDiscount,
                'total_discount_minor' => $discount,
                'seller_net_minor' => $sellerNet,
                'buyer_product_amount_minor' => $buyerProductAmount,
                'buyer_service_fee_minor' => $buyerServiceFee,
                'buyer_fixed_fee_minor' => $buyerFixedFee,
                'buyer_subtotal_minor' => $buyerSubtotal,
                'commission_minor' => $commission,
                'service_fee_minor' => $serviceFee,
                'fixed_fee_minor' => $fixedFee,
                'fixed_fee_amount_idr' => $fixedFeeIdr,
                'fixed_fee_basis' => $fixedFeeBasis,
                'fixed_fee_policy_source' => $platformCheckoutFee !== null
                    ? null
                    : $effective['fixed_fee_policy_source'],
                'seller_settlement_minor' => $settlement,
                'tax_minor' => $tax,
                'tax_status' => $tax === null ? 'not_configured' : 'calculated',
                'tax_basis' => $effective['tax_basis'],
                'policy' => $effective['snapshot'],
                'voucher' => $voucherDiscount > 0
                    ? [
                        'voucher_id' => $voucher['voucher_id'],
                        'code' => $voucher['code'],
                        'sponsor' => $voucher['sponsor'],
                        'discount_minor' => $voucherDiscount,
                    ]
                    : null,
            ];
            $pricedItems->push($item);

            foreach ([
                'gross_subtotal_minor' => $gross,
                'seller_discount_minor' => $sellerDiscount,
                'store_voucher_minor' => $storeVoucher,
                'platform_voucher_minor' => $platformVoucher,
                'seller_promotion_minor' => $sellerPromotion,
                'platform_promotion_minor' => $platformPromotion,
                'total_discount_minor' => $discount,
                'buyer_product_amount_minor' => $buyerProductAmount,
                'buyer_service_fee_minor' => $buyerServiceFee,
                'buyer_fixed_fee_minor' => $buyerFixedFee,
                'buyer_subtotal_minor' => $buyerSubtotal,
                'commission_minor' => $commission,
                'service_fee_minor' => $serviceFee,
                'fixed_fee_minor' => $fixedFee,
                'seller_settlement_minor' => $settlement,
            ] as $key => $amount) {
                $totals[$key] = $this->safeAdd($totals[$key], $amount);
            }

            if ($tax === null) {
                $totals['tax_configured'] = false;
            } else {
                $totals['tax_minor'] = $this->safeAdd($totals['tax_minor'], $tax);
            }

            $snapshotKey = json_encode($effective['snapshot'], JSON_THROW_ON_ERROR);
            $policySnapshots[$snapshotKey] = $effective['snapshot'];
        }

        $orderFixedFees = [];
        foreach ($pricedItems->groupBy('store_id') as $storeId => $storeItems) {
            $perUnitFeeMinor = 0;
            $itemSettlementMinor = 0;
            $policySources = [];
            $basisSet = [];

            foreach ($storeItems as $item) {
                $itemSnapshot = $item['pricing_snapshot'];
                $perUnitFeeMinor = $this->safeAdd(
                    $perUnitFeeMinor,
                    $itemSnapshot['fixed_fee_minor']
                );
                $itemSettlementMinor = $this->safeAdd(
                    $itemSettlementMinor,
                    $itemSnapshot['seller_settlement_minor']
                );
                if ($itemSnapshot['fixed_fee_basis'] !== null) {
                    $basisSet[$itemSnapshot['fixed_fee_basis']] = true;
                    $policySources[] = $itemSnapshot['fixed_fee_policy_source'];
                }
            }

            $fixedFeeConfigs = $orderFixedFeeConfigs[$storeId] ?? [];
            $configSignatures = array_values(array_unique(array_map(
                fn (array $config): string => $config['basis'].':'.$config['amount_idr'],
                $fixedFeeConfigs
            )));
            if (count($configSignatures) > 1) {
                throw ValidationException::withMessages([
                    'pricing' => 'Products in the same store order resolve to different fixed fee configurations.',
                ]);
            }

            $orderFeeMinor = 0;
            $orderFeeSources = array_values(array_filter(
                $fixedFeeConfigs,
                fn (array $config): bool => $config['basis'] === 'per_order'
            ));
            if ($orderFeeSources !== []) {
                $orderFeeMinor = $this->idrToMinor((int) $orderFeeSources[0]['amount_idr']);
                $basisSet['per_order'] = true;
                foreach ($orderFeeSources as $source) {
                    $policySources[] = $source['policy_source'];
                }
            }

            if ($orderFeeMinor > $itemSettlementMinor) {
                throw ValidationException::withMessages([
                    'pricing' => 'The configured per_order fixed fee exceeds the seller settlement for this order.',
                ]);
            }

            $totalOrderFeeMinor = $this->safeAdd($perUnitFeeMinor, $orderFeeMinor);
            $orderSettlementMinor = $itemSettlementMinor - $orderFeeMinor;
            $totals['fixed_fee_minor'] = $this->safeAdd(
                $totals['fixed_fee_minor'],
                $orderFeeMinor
            );
            $totals['seller_settlement_minor'] -= $orderFeeMinor;
            $orderFixedFees[(int) $storeId] = [
                'fixed_fee_minor' => $totalOrderFeeMinor,
                'per_order_fee_minor' => $orderFeeMinor,
                'seller_settlement_minor' => $orderSettlementMinor,
                'basis' => count($basisSet) > 1 ? 'mixed' : array_key_first($basisSet),
                'policy_sources' => $this->uniquePolicySources($policySources),
            ];
        }

        $groupFixedFeeBases = [];
        $groupFixedFeeSources = [];
        foreach ($orderFixedFees as $orderFixedFee) {
            if ($orderFixedFee['basis'] !== null) {
                $groupFixedFeeBases[$orderFixedFee['basis']] = true;
            }
            array_push($groupFixedFeeSources, ...$orderFixedFee['policy_sources']);
        }

        if (! $totals['tax_configured']) {
            $totals['tax_minor'] = null;
        }

        $voucherSnapshot = $this->voucherSnapshot($voucher, $voucherAllocations);

        return [
            'items' => $pricedItems,
            'totals' => $totals,
            'policies' => array_values($policySnapshots),
            'orders' => $orderFixedFees,
            'group_fixed_fee' => [
                'basis' => count($groupFixedFeeBases) > 1
                    ? 'mixed'
                    : array_key_first($groupFixedFeeBases),
                'policy_sources' => $this->uniquePolicySources($groupFixedFeeSources),
            ],
            'checkout_fixed_fee' => $platformCheckoutFee,
            'voucher' => $voucherSnapshot,
        ];
    }

    /**
     * Allocate the voucher's rounded total proportionally in integer minor-IDR units.
     */
    private function voucherAllocations(
        Collection $items,
        Collection $policies,
        ?array $voucher
    ): array {
        if ($voucher === null) {
            return ['allocations' => [], 'basis_minor' => 0];
        }

        $eligibleIds = array_fill_keys($voucher['eligible_cart_item_ids'], true);
        $bases = [];
        $baseTotal = 0;

        foreach ($items as $item) {
            $itemId = (int) ($item['cart_item_id'] ?? 0);
            if (! isset($eligibleIds[$itemId])) {
                continue;
            }

            $product = $item['product'];
            $effective = $this->effectivePolicy(
                $policies,
                (int) $item['store_id'],
                $product->category_id === null ? null : (int) $product->category_id
            );
            $gross = (int) $item['subtotal_cents'];
            $sellerDiscount = $this->percentage($gross, $effective['seller_discount_rate_bps']);
            $storeVoucher = $this->percentage($gross, $effective['store_voucher_rate_bps']);
            $sellerNet = $gross - $sellerDiscount - $storeVoucher;

            $basis = $voucher['sponsor'] === 'seller'
                ? $sellerNet
                : $sellerNet - $this->percentage(
                    $sellerNet,
                    $effective['platform_voucher_rate_bps']
                );
            $basis = max(0, $basis);
            if ($basis === 0) {
                continue;
            }

            $bases[$itemId] = $basis;
            $baseTotal = $this->safeAdd($baseTotal, $basis);
        }

        if ($baseTotal < 1) {
            throw ValidationException::withMessages([
                'voucher_code' => 'The voucher has no remaining eligible amount after configured discounts.',
            ]);
        }

        $discountTotal = $voucher['discount_type'] === 'percentage'
            ? $this->percentage($baseTotal, (int) $voucher['discount_value_bps'])
            : min($baseTotal, (int) $voucher['discount_value_minor']);
        if (
            $voucher['maximum_discount_minor'] !== null
            && $discountTotal > (int) $voucher['maximum_discount_minor']
        ) {
            $discountTotal = (int) $voucher['maximum_discount_minor'];
        }
        $discountTotal = min($baseTotal, $discountTotal);

        if ($discountTotal < 1) {
            throw ValidationException::withMessages([
                'voucher_code' => 'The voucher discount is too small to apply to this checkout.',
            ]);
        }

        $allocations = [];
        $allocated = 0;
        $itemIds = array_keys($bases);
        $lastItemId = array_pop($itemIds);
        foreach ($itemIds as $itemId) {
            $amount = $this->multiplyDivideFloor(
                $discountTotal,
                $bases[$itemId],
                $baseTotal
            );
            $allocations[$itemId] = $amount;
            $allocated = $this->safeAdd($allocated, $amount);
        }
        $allocations[$lastItemId] = $discountTotal - $allocated;

        return [
            'allocations' => $allocations,
            'basis_minor' => $baseTotal,
        ];
    }

    private function voucherSnapshot(?array $voucher, array $allocations): ?array
    {
        if ($voucher === null) {
            return null;
        }

        $discountMinor = array_sum($allocations);
        $sellerFunded = $voucher['sponsor'] === 'seller' ? $discountMinor : 0;
        $platformFunded = $voucher['sponsor'] === 'platform' ? $discountMinor : 0;

        return [
            'voucher_id' => $voucher['voucher_id'],
            'code' => $voucher['code'],
            'name' => $voucher['name'],
            'sponsor' => $voucher['sponsor'],
            'discount_type' => $voucher['discount_type'],
            'discount_value_bps' => $voucher['discount_value_bps'],
            'discount_value_minor' => $voucher['discount_value_minor'],
            'maximum_discount_minor' => $voucher['maximum_discount_minor'],
            'minimum_purchase_minor' => $voucher['minimum_purchase_minor'],
            'eligible_subtotal_minor' => $voucher['eligible_subtotal_minor'],
            'eligible_quantity' => $voucher['eligible_quantity'],
            'discount_basis_subtotal_minor' => $voucher['discount_basis_subtotal_minor'] ?? null,
            'discount_minor' => $discountMinor,
            'seller_funded_minor' => $sellerFunded,
            'platform_funded_minor' => $platformFunded,
        ];
    }

    private function multiplyDivideFloor(int $left, int $right, int $divisor): int
    {
        $bits = [];
        while ($right > 0) {
            $bits[] = $right & 1;
            $right = intdiv($right, 2);
        }

        $quotient = 0;
        $remainder = 0;
        foreach (array_reverse($bits) as $bit) {
            $value = ($remainder * 2) + ($bit === 1 ? $left : 0);
            $quotient = ($quotient * 2) + intdiv($value, $divisor);
            $remainder = $value % $divisor;
        }

        return $quotient;
    }

    private function effectivePolicy(
        Collection $policies,
        int $storeId,
        ?int $categoryId
    ): array {
        $candidates = [
            'platform' => $policies->get('platform'),
            'category' => $categoryId === null
                ? null
                : $policies->get('category:'.$categoryId),
            'store' => $policies->get('store:'.$storeId),
        ];
        $effective = [];
        $fieldSources = [];

        foreach (self::RATE_FIELDS as $field) {
            $value = null;
            $source = null;
            foreach (['platform', 'category', 'store'] as $scope) {
                $policy = $candidates[$scope];
                if ($policy && $policy->{$field} !== null) {
                    $value = $policy->{$field};
                    $source = [
                        'scope' => $scope,
                        'scope_key' => $policy->scope_key,
                        'policy_id' => $policy->id,
                    ];
                }
            }
            $effective[$field] = $value;
            $fieldSources[$field] = $source;
        }
        $effective['fixed_fee_policy_source'] = [
            'amount' => $fieldSources['fixed_fee_idr'],
            'basis' => $fieldSources['fixed_fee_basis'],
        ];

        $key = $candidates['store'] ? 'store:'.$storeId
            : ($candidates['category'] ? 'category:'.$categoryId : 'platform');
        $effective['snapshot'] = [
            'effective_policy_key' => $key,
            'platform_policy_id' => $candidates['platform']?->id,
            'category_policy_id' => $candidates['category']?->id,
            'store_policy_id' => $candidates['store']?->id,
            'rates' => array_intersect_key($effective, array_flip(self::RATE_FIELDS)),
        ];

        return $effective;
    }

    private function percentage(int $amount, ?int $rateBps): int
    {
        $rateBps ??= 0;
        $whole = intdiv($amount, 10000) * $rateBps;
        $remainder = intdiv((($amount % 10000) * $rateBps) + 5000, 10000);

        return $this->safeAdd($whole, $remainder);
    }

    private function multiplyIdrByQuantity(int $idr, int $quantity): int
    {
        $feeMinor = $this->idrToMinor($idr);
        if ($feeMinor !== 0 && $quantity > intdiv(self::MAX_ORDER_AMOUNT_MINOR, $feeMinor)) {
            throw ValidationException::withMessages([
                'pricing' => 'Configured per-unit fee exceeds the supported order amount.',
            ]);
        }

        return $feeMinor * $quantity;
    }

    private function idrToMinor(int $idr): int
    {
        if ($idr < 0 || $idr > intdiv(self::MAX_ORDER_AMOUNT_MINOR, 100)) {
            throw ValidationException::withMessages([
                'pricing' => 'Configured fixed fee exceeds the supported order amount.',
            ]);
        }

        return $idr * 100;
    }

    private function uniquePolicySources(array $sources): array
    {
        $unique = [];
        foreach ($sources as $source) {
            $policies = isset($source['policy_id'])
                ? [$source]
                : [$source['amount'] ?? null, $source['basis'] ?? null];
            foreach ($policies as $policy) {
                if ($policy !== null) {
                    $unique[$policy['scope_key'].':'.$policy['policy_id']] = $policy;
                }
            }
        }

        return array_values($unique);
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > self::MAX_ORDER_AMOUNT_MINOR - $left) {
            throw ValidationException::withMessages([
                'pricing' => 'The calculated order amount exceeds the supported range.',
            ]);
        }

        return $left + $right;
    }

    private function minorToDecimal(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
