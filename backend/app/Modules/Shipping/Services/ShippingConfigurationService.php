<?php

namespace App\Modules\Shipping\Services;

use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShippingConfigurationService
{
    public function methods(int $perPage = 20): LengthAwarePaginator
    {
        return ShippingMethod::query()->withCount('rates')->orderBy('id')->paginate($perPage);
    }

    public function zones(int $perPage = 20): LengthAwarePaginator
    {
        return ShippingZone::query()->withCount('rates')->orderBy('id')->paginate($perPage);
    }

    public function rates(int $perPage = 20): LengthAwarePaginator
    {
        return ShippingRate::query()
            ->with(['method:id,name,code,calculation_type', 'zone:id,name,country_code,province,city,postal_code'])
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function createMethod(array $data): ShippingMethod
    {
        $this->validateMethodEstimates($data);

        return ShippingMethod::query()->create($data);
    }

    public function updateMethod(ShippingMethod $method, array $data): ShippingMethod
    {
        $this->validateMethodEstimates($data);

        return DB::transaction(function () use ($method, $data): ShippingMethod {
            $method = ShippingMethod::query()->lockForUpdate()->findOrFail($method->id);
            if (
                $method->calculation_type !== $data['calculation_type']
                && $method->rates()->where('is_active', true)->exists()
            ) {
                throw ValidationException::withMessages([
                    'calculation_type' => 'Deactivate existing rates before changing a shipping method calculation type.',
                ]);
            }
            $method->update($data);

            return $method->refresh();
        });
    }

    public function createZone(array $data): ShippingZone
    {
        $this->assertUniqueZone($data);

        return ShippingZone::query()->create($data);
    }

    public function updateZone(ShippingZone $zone, array $data): ShippingZone
    {
        return DB::transaction(function () use ($zone, $data): ShippingZone {
            $zone = ShippingZone::query()->lockForUpdate()->findOrFail($zone->id);
            $this->assertUniqueZone($data, $zone->id);
            $zone->update($data);

            return $zone->refresh();
        });
    }

    public function createRate(array $data): ShippingRate
    {
        return DB::transaction(function () use ($data): ShippingRate {
            $method = ShippingMethod::query()
                ->whereKey($data['shipping_method_id'])
                ->lockForUpdate()
                ->firstOrFail();
            ShippingZone::query()
                ->whereKey($data['shipping_zone_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->validateRateConfiguration($method, $data, null);
            if ($data['is_active'] ?? true) {
                $this->assertNoOverlap(null, $data);
            }

            return ShippingRate::query()->create($data);
        });
    }

    public function updateRate(ShippingRate $rate, array $data): ShippingRate
    {
        return DB::transaction(function () use ($rate, $data): ShippingRate {
            $metadata = ShippingRate::query()->findOrFail($rate->id);
            $methodId = (int) ($data['shipping_method_id'] ?? $metadata->shipping_method_id);
            $zoneId = (int) ($data['shipping_zone_id'] ?? $metadata->shipping_zone_id);
            $method = ShippingMethod::query()->whereKey($methodId)->lockForUpdate()->firstOrFail();
            ShippingZone::query()->whereKey($zoneId)->lockForUpdate()->firstOrFail();
            $rate = ShippingRate::query()->lockForUpdate()->findOrFail($rate->id);
            if (
                (int) $rate->shipping_method_id !== (int) $metadata->shipping_method_id
                || (int) $rate->shipping_zone_id !== (int) $metadata->shipping_zone_id
            ) {
                throw ValidationException::withMessages([
                    'shipping_rate' => 'The rate configuration changed concurrently. Reload it and retry.',
                ]);
            }
            $configuration = [
                ...$rate->only([
                    'base_amount',
                    'amount_per_weight_unit',
                    'product_weight_unit',
                    'minimum_weight',
                    'maximum_weight',
                ]),
                ...$data,
                'shipping_method_id' => $methodId,
                'shipping_zone_id' => $zoneId,
            ];
            $this->validateRateConfiguration($method, $configuration, $rate->id);
            if ($configuration['is_active'] ?? $rate->is_active) {
                $this->assertNoOverlap($rate->id, $configuration);
            }
            $rate->update($data);

            return $rate->refresh();
        });
    }

    public function deactivateRate(ShippingRate $rate): ShippingRate
    {
        $rate->update(['is_active' => false]);

        return $rate->refresh();
    }

    public function deactivateMethod(ShippingMethod $method): ShippingMethod
    {
        $method->update(['is_active' => false]);

        return $method->refresh();
    }

    public function deactivateZone(ShippingZone $zone): ShippingZone
    {
        $zone->update(['is_active' => false]);

        return $zone->refresh();
    }

    private function validateMethodEstimates(array $data): void
    {
        if (
            isset($data['estimate_min_days'], $data['estimate_max_days'])
            && $data['estimate_min_days'] !== null
            && $data['estimate_max_days'] !== null
            && $data['estimate_min_days'] > $data['estimate_max_days']
        ) {
            throw ValidationException::withMessages([
                'estimate_max_days' => 'The maximum delivery estimate must be at least the minimum estimate.',
            ]);
        }
    }

    private function validateRateConfiguration(
        ShippingMethod $method,
        array $data,
        ?int $exceptRateId
    ): void {
        if ($method->calculation_type === 'per_weight_unit'
            && (
                ($data['amount_per_weight_unit'] ?? null) === null
                || ! in_array($data['product_weight_unit'] ?? null, ['g', 'kg'], true)
            )) {
            throw ValidationException::withMessages([
                'amount_per_weight_unit' => 'Weight-based rates require a per-unit amount and the unit used by product weights (g or kg).',
            ]);
        }

        if (
            $method->calculation_type === 'flat'
            && (
                ($data['amount_per_weight_unit'] ?? null) !== null
                || ($data['product_weight_unit'] ?? null) !== null
                || ($data['minimum_weight'] ?? null) !== null
                || ($data['maximum_weight'] ?? null) !== null
            )
        ) {
            throw ValidationException::withMessages([
                'amount_per_weight_unit' => 'Flat rates cannot include weight-based amounts or weight limits.',
            ]);
        }

        if (
            isset($data['minimum_weight'], $data['maximum_weight'])
            && (float) $data['minimum_weight'] > (float) $data['maximum_weight']
        ) {
            throw ValidationException::withMessages([
                'maximum_weight' => 'Maximum weight must be greater than or equal to minimum weight.',
            ]);
        }

        if (($data['is_active'] ?? true) && $method->calculation_type === 'per_weight_unit') {
            $existingUnits = ShippingRate::query()
                ->where('shipping_method_id', $method->id)
                ->where('is_active', true)
                ->when($exceptRateId !== null, fn ($query) => $query->whereKeyNot($exceptRateId))
                ->pluck('product_weight_unit')
                ->filter()
                ->unique();

            if ($existingUnits->isNotEmpty()
                && ($existingUnits->count() !== 1 || $existingUnits->first() !== $data['product_weight_unit'])) {
                throw ValidationException::withMessages([
                    'product_weight_unit' => 'All active rates for a weight-based method must use the same product weight unit.',
                ]);
            }
        }
    }

    private function assertNoOverlap(?int $exceptRateId, array $data): void
    {
        $rates = ShippingRate::query()
            ->where('shipping_method_id', $data['shipping_method_id'])
            ->where('shipping_zone_id', $data['shipping_zone_id'])
            ->where('is_active', true)
            ->when($exceptRateId !== null, fn ($query) => $query->whereKeyNot($exceptRateId))
            ->lockForUpdate()
            ->get();
        $minimum = $data['minimum_weight'] ?? null;
        $maximum = $data['maximum_weight'] ?? null;

        foreach ($rates as $rate) {
            if ($this->rangesOverlap(
                $minimum,
                $maximum,
                $rate->minimum_weight,
                $rate->maximum_weight
            )) {
                throw ValidationException::withMessages([
                    'minimum_weight' => 'This active rate overlaps another rate for the same method and zone.',
                ]);
            }
        }
    }

    private function rangesOverlap(
        mixed $minimumA,
        mixed $maximumA,
        mixed $minimumB,
        mixed $maximumB
    ): bool {
        return ($maximumA === null || $minimumB === null || $this->weightToHundredths($maximumA) >= $this->weightToHundredths($minimumB))
            && ($maximumB === null || $minimumA === null || $this->weightToHundredths($maximumB) >= $this->weightToHundredths($minimumA));
    }

    private function assertUniqueZone(array $data, ?int $exceptZoneId = null): void
    {
        $query = ShippingZone::query()
            ->where('country_code', $data['country_code'])
            ->where('province', $data['province'])
            ->where('city', $data['city'])
            ->when(
                ($data['postal_code'] ?? null) === null,
                fn ($zoneQuery) => $zoneQuery->whereNull('postal_code'),
                fn ($zoneQuery) => $zoneQuery->where('postal_code', $data['postal_code'])
            )
            ->when($exceptZoneId !== null, fn ($zoneQuery) => $zoneQuery->whereKeyNot($exceptZoneId));

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'postal_code' => 'A shipping zone already exists for this destination.',
            ]);
        }
    }

    private function weightToHundredths(mixed $weight): int
    {
        [$whole, $fraction] = array_pad(explode('.', (string) $weight, 2), 2, '00');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
