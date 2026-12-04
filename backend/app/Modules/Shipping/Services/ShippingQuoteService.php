<?php

namespace App\Modules\Shipping\Services;

use App\Models\Address;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ShippingQuoteService
{
    private const MAX_AMOUNT_MINOR = 999_999_999_999_999;

    /**
     * @param  array<int, array{store_id: int, items: iterable<array{quantity: int, weight: ?string}>}>  $storeGroups
     * @return array<int, array{store_id: int, status: string, reason: ?string, methods: array}>
     */
    public function quoteForStores(Address $address, array $storeGroups, bool $lock = false): array
    {
        $methodsQuery = ShippingMethod::query()
            ->where('is_active', true)
            ->orderBy('id');

        if ($lock) {
            $methodsQuery->lockForUpdate();
        }

        $methods = $methodsQuery->get();
        $zone = $this->matchingZone($address, $lock);

        if (! $zone) {
            return array_map(fn (array $group): array => [
                'store_id' => $group['store_id'],
                'status' => 'unavailable',
                'reason' => 'No shipping zone matches this address.',
                'methods' => [],
            ], $storeGroups);
        }

        $quotes = [];

        foreach ($storeGroups as $group) {
            $available = [];
            $unavailableWeightMethod = false;

            foreach ($methods as $method) {
                $ratesQuery = ShippingRate::query()
                    ->where('shipping_method_id', $method->id)
                    ->where('shipping_zone_id', $zone->id)
                    ->where('is_active', true)
                    ->orderBy('id');

                if ($lock) {
                    $ratesQuery->lockForUpdate();
                }

                $rates = $ratesQuery->get();
                if ($rates->isEmpty()) {
                    continue;
                }

                $weight = $method->calculation_type === 'per_weight_unit'
                    ? $this->totalWeight($group['items'], $this->rateWeightUnit($rates))
                    : 0;

                if ($method->calculation_type === 'per_weight_unit' && $weight === null) {
                    $unavailableWeightMethod = true;

                    continue;
                }

                $matchingRates = $rates->filter(
                    fn (ShippingRate $rate): bool => $this->weightMatches($rate, $weight)
                );

                if ($matchingRates->count() > 1) {
                    throw ValidationException::withMessages([
                        'shipping_rates' => "Overlapping active rates are configured for method {$method->code} and zone {$zone->name}.",
                    ]);
                }

                $rate = $matchingRates->first();

                if (! $rate) {
                    continue;
                }

                $amountMinor = $this->calculateRate($method, $rate, (int) $weight);
                $available[] = [
                    'shipping_method_id' => $method->id,
                    'code' => $method->code,
                    'name' => $method->name,
                    'description' => $method->description,
                    'calculation_type' => $method->calculation_type,
                    'rate_id' => $rate->id,
                    'amount' => $this->minorToDecimal($amountMinor),
                    'amount_minor' => $amountMinor,
                    'estimate_min_days' => $method->estimate_min_days,
                    'estimate_max_days' => $method->estimate_max_days,
                    'zone_id' => $zone->id,
                ];
            }

            $quotes[] = [
                'store_id' => $group['store_id'],
                'status' => $available === [] ? 'unavailable' : 'available',
                'reason' => $available !== []
                    ? null
                    : ($unavailableWeightMethod
                        ? 'Weight-based shipping is unavailable because product weight data is incomplete.'
                        : 'No active shipping method or rate is configured for this destination.'),
                'methods' => $available,
            ];
        }

        return $quotes;
    }

    /**
     * @param  array<int, array{store_id: int, items: iterable<array{quantity: int, weight: ?string}>}>  $storeGroups
     * @return array<int, array{shipping_method_id: int, shipping_method_name: string, rate_id: int, amount_minor: int, estimate_min_days: ?int, estimate_max_days: ?int, calculation_type: string, zone_id: int}>
     */
    public function validateSelections(Address $address, array $storeGroups, array $selections): array
    {
        $quotes = collect($this->quoteForStores($address, $storeGroups, lock: true))
            ->keyBy('store_id');
        $selected = [];

        foreach ($storeGroups as $group) {
            $storeId = (int) $group['store_id'];
            $methodId = $selections[$storeId] ?? null;
            $quote = $quotes->get($storeId);
            $methodQuote = collect($quote['methods'] ?? [])
                ->first(fn (array $method): bool => (int) $method['shipping_method_id'] === (int) $methodId);

            if (! $methodQuote) {
                throw ValidationException::withMessages([
                    "shipping_method_ids.{$storeId}" => $quote['reason']
                        ?? 'Select an active shipping method available for this store and address.',
                ]);
            }

            $selected[$storeId] = [
                'shipping_method_id' => (int) $methodQuote['shipping_method_id'],
                'shipping_method_name' => $methodQuote['name'],
                'rate_id' => (int) $methodQuote['rate_id'],
                'amount_minor' => (int) $methodQuote['amount_minor'],
                'estimate_min_days' => $methodQuote['estimate_min_days'],
                'estimate_max_days' => $methodQuote['estimate_max_days'],
                'calculation_type' => $methodQuote['calculation_type'],
                'zone_id' => (int) $methodQuote['zone_id'],
            ];
        }

        if (count($selections) !== count($storeGroups)) {
            throw ValidationException::withMessages([
                'shipping_method_ids' => 'Provide exactly one available shipping method for each store in the checkout.',
            ]);
        }

        return $selected;
    }

    /**
     * @param  array<int, array{amount_minor: int}>  $quotes
     */
    public function sumQuoteAmounts(array $quotes): int
    {
        $total = 0;

        foreach ($quotes as $quote) {
            $amount = (int) $quote['amount_minor'];
            if ($amount < 0 || $amount > self::MAX_AMOUNT_MINOR - $total) {
                throw ValidationException::withMessages([
                    'shipping' => 'The combined shipping amount exceeds the supported order amount.',
                ]);
            }

            $total += $amount;
        }

        return $total;
    }

    private function matchingZone(Address $address, bool $lock): ?ShippingZone
    {
        if (! $address->country_code) {
            return null;
        }

        $baseQuery = ShippingZone::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(country_code) = ?', [strtolower($address->country_code)])
            ->whereRaw('LOWER(province) = ?', [mb_strtolower($address->province)])
            ->whereRaw('LOWER(city) = ?', [mb_strtolower($address->city)]);

        $postalZoneQuery = (clone $baseQuery)
            ->where('postal_code', $address->postal_code)
            ->orderBy('id');

        if ($lock) {
            $postalZoneQuery->lockForUpdate();
        }

        $zone = $postalZoneQuery->first();

        if ($zone) {
            return $zone;
        }

        $wildcardZoneQuery = (clone $baseQuery)
            ->whereNull('postal_code')
            ->orderBy('id');

        if ($lock) {
            $wildcardZoneQuery->lockForUpdate();
        }

        return $wildcardZoneQuery->first();
    }

    private function rateWeightUnit(Collection $rates): ?string
    {
        $units = $rates->pluck('product_weight_unit')->filter()->unique();

        return $units->count() === 1 && $units->count() === $rates->count()
            ? $units->first()
            : null;
    }

    /**
     * Returns weight in hundredths of the rate's configured product weight unit.
     */
    private function totalWeight(iterable $items, ?string $unit): ?int
    {
        if (! in_array($unit, ['g', 'kg'], true)) {
            return null;
        }

        $total = 0;

        foreach ($items as $item) {
            if ($item['weight'] === null) {
                return null;
            }

            $weight = $this->decimalToHundredths((string) $item['weight']);
            $quantity = (int) $item['quantity'];

            if ($weight < 0 || ($quantity > 0 && $weight > intdiv(PHP_INT_MAX - $total, $quantity))) {
                throw ValidationException::withMessages([
                    'shipping' => 'The total shipment weight exceeds the supported range.',
                ]);
            }

            $total += $weight * $quantity;
        }

        return $total;
    }

    private function weightMatches(ShippingRate $rate, ?int $weightHundredths): bool
    {
        if ($rate->minimum_weight !== null
            && ($weightHundredths === null || $weightHundredths < $this->decimalToHundredths($rate->minimum_weight))) {
            return false;
        }

        return $rate->maximum_weight === null
            || ($weightHundredths !== null
                && $weightHundredths <= $this->decimalToHundredths($rate->maximum_weight));
    }

    private function calculateRate(ShippingMethod $method, ShippingRate $rate, int $weightHundredths): int
    {
        $amount = $this->moneyToMinor((string) $rate->base_amount);

        if ($method->calculation_type !== 'per_weight_unit') {
            return $amount;
        }

        if ($rate->amount_per_weight_unit === null || $rate->product_weight_unit === null) {
            throw ValidationException::withMessages([
                'shipping_rates' => "The weight-based rate {$rate->id} is missing its amount or product weight unit.",
            ]);
        }

        $perUnit = $this->moneyToMinor((string) $rate->amount_per_weight_unit);

        if ($perUnit > 0 && $weightHundredths > intdiv(PHP_INT_MAX - $amount, $perUnit)) {
            throw ValidationException::withMessages([
                'shipping' => 'The calculated shipping amount exceeds the supported range.',
            ]);
        }

        $weightedProduct = $perUnit * $weightHundredths;
        $weightedMinor = intdiv($weightedProduct, 100)
            + ($weightedProduct % 100 > 0 ? 1 : 0);

        $total = $amount + $weightedMinor;
        if ($total > self::MAX_AMOUNT_MINOR) {
            throw ValidationException::withMessages([
                'shipping' => 'The calculated shipping amount exceeds the supported order amount.',
            ]);
        }

        return $total;
    }

    private function moneyToMinor(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '00');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function decimalToHundredths(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '00');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function minorToDecimal(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
