<?php

namespace App\Modules\Checkout\Services;

use App\Models\PricingPolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PricingPolicyService
{
    public function list(): Collection
    {
        return PricingPolicy::query()
            ->with(['store:id,name', 'category:id,name'])
            ->orderBy('scope')
            ->orderBy('scope_key')
            ->get();
    }

    public function create(array $data): PricingPolicy
    {
        $scopeKey = $this->scopeKey($data);

        if (PricingPolicy::query()->where('scope_key', $scopeKey)->exists()) {
            throw ValidationException::withMessages([
                'scope' => 'A pricing policy already exists for this scope.',
            ]);
        }

        if ($data['scope'] === 'platform') {
            $data += [
                'fixed_fee_idr' => 0,
                'fixed_fee_basis' => 'per_order',
                'seller_discount_rate_bps' => 0,
                'store_voucher_rate_bps' => 0,
                'platform_voucher_rate_bps' => 0,
                'buyer_service_fee_rate_bps' => 0,
                'buyer_fixed_fee_per_unit_idr' => 0,
            ];
            $data['fixed_fee_idr'] ??= 0;
            $data['fixed_fee_basis'] ??= 'per_order';
        } else {
            $data['fixed_fee_basis'] ??= null;
        }
        $this->validateConfiguration($data);

        return PricingPolicy::create([
            ...$data,
            'scope_key' => $scopeKey,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    public function update(PricingPolicy $policy, array $data): PricingPolicy
    {
        return DB::transaction(function () use ($policy, $data): PricingPolicy {
            $this->lockPlatformPolicies();
            $lockedPolicy = PricingPolicy::query()
                ->lockForUpdate()
                ->findOrFail($policy->id);

            if (
                $lockedPolicy->scope === 'platform'
                && array_key_exists('fixed_fee_basis', $data)
                && $data['fixed_fee_basis'] === null
            ) {
                $data['fixed_fee_basis'] = 'per_order';
            }

            if (
                array_key_exists('is_active', $data)
                && ! filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN)
            ) {
                $this->ensurePlatformPolicyRemainsActive($lockedPolicy);
            }
            $this->validateConfiguration(array_merge($lockedPolicy->getAttributes(), $data));

            $lockedPolicy->update($data);

            return $lockedPolicy->fresh(['store:id,name', 'category:id,name']);
        });
    }

    public function deactivate(PricingPolicy $policy): PricingPolicy
    {
        return DB::transaction(function () use ($policy): PricingPolicy {
            $this->lockPlatformPolicies();
            $lockedPolicy = PricingPolicy::query()
                ->lockForUpdate()
                ->findOrFail($policy->id);

            $this->ensurePlatformPolicyRemainsActive($lockedPolicy);

            $lockedPolicy->update(['is_active' => false]);

            return $lockedPolicy->fresh(['store:id,name', 'category:id,name']);
        });
    }

    private function ensurePlatformPolicyRemainsActive(PricingPolicy $policy): void
    {
        if ($policy->scope !== 'platform' || ! $policy->is_active) {
            return;
        }

        $hasOtherPlatformPolicy = PricingPolicy::query()
            ->where('scope', 'platform')
            ->where('is_active', true)
            ->where('id', '!=', $policy->id)
            ->exists();

        if (! $hasOtherPlatformPolicy) {
            throw ValidationException::withMessages([
                'pricing_policy' => 'The last active platform pricing policy cannot be deactivated.',
            ]);
        }
    }

    private function lockPlatformPolicies(): void
    {
        PricingPolicy::query()
            ->where('scope', 'platform')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    private function validateConfiguration(array $data): void
    {
        if (
            ($data['fixed_fee_basis'] ?? null) === 'per_checkout'
            && ($data['scope'] ?? null) !== 'platform'
        ) {
            throw ValidationException::withMessages([
                'fixed_fee_basis' => 'The per_checkout fixed fee basis can only be configured at platform scope.',
            ]);
        }

        if (
            ($data['scope'] ?? null) === 'platform'
            && ($data['fixed_fee_basis'] ?? null) !== null
            && ! in_array($data['fixed_fee_basis'] ?? null, ['per_unit', 'per_order', 'per_checkout'], true)
        ) {
            throw ValidationException::withMessages([
                'fixed_fee_basis' => 'The fixed fee basis is invalid.',
            ]);
        }

        if (
            ($data['scope'] ?? null) === 'platform'
            && (
                ($data['commission_rate_bps'] ?? null) === null
                || ($data['service_fee_rate_bps'] ?? null) === null
            )
        ) {
            throw ValidationException::withMessages([
                'commission_rate_bps' => 'Platform commission and service fee rates must be explicitly configured.',
            ]);
        }

        if (
            ($data['tax_rate_bps'] ?? null) !== null
            && empty($data['tax_basis'])
        ) {
            throw ValidationException::withMessages([
                'tax_basis' => 'Select the taxable base whenever a tax rate is configured.',
            ]);
        }
    }

    private function scopeKey(array $data): string
    {
        return match ($data['scope']) {
            'platform' => 'platform',
            'store' => 'store:'.(int) $data['store_id'],
            'category' => 'category:'.(int) $data['category_id'],
        };
    }
}
