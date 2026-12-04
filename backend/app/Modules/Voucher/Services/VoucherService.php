<?php

namespace App\Modules\Voucher\Services;

use App\Models\Product;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Modules\Order\Services\OrderAccessService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherService
{
    private const MAX_AMOUNT_MINOR = 999_999_999_999_999;

    public function adminVouchers()
    {
        return Voucher::query()
            ->where('sponsor', 'platform')
            ->with(['stores:id,name', 'products:id,name', 'categories:id,name'])
            ->withCount('redemptions')
            ->orderByDesc('created_at')
            ->paginate(25);
    }

    public function adminVoucher(int $voucherId): Voucher
    {
        return Voucher::query()
            ->where('sponsor', 'platform')
            ->with(['stores:id,name', 'products:id,name', 'categories:id,name'])
            ->withCount('redemptions')
            ->findOrFail($voucherId);
    }

    public function sellerVouchers(int $storeId)
    {
        return Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->with(['products:id,name', 'categories:id,name'])
            ->withCount('redemptions')
            ->orderByDesc('created_at')
            ->paginate(25);
    }

    public function sellerVoucher(
        User $actor,
        int $storeId,
        int $voucherId,
        OrderAccessService $accessService
    ): Voucher {
        $this->assertSellerStoreAccess($actor, $storeId, $accessService);

        return Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->with(['products:id,name', 'categories:id,name'])
            ->withCount('redemptions')
            ->findOrFail($voucherId);
    }

    public function createPlatformVoucher(User $actor, array $data): Voucher
    {
        return $this->persistVoucher($actor, $data, 'platform', null);
    }

    public function updatePlatformVoucher(Voucher $voucher, User $actor, array $data): Voucher
    {
        abort_unless($voucher->sponsor === 'platform', 404);

        return $this->persistVoucher($actor, $data, 'platform', null, $voucher);
    }

    public function createSellerVoucher(
        User $actor,
        int $storeId,
        array $data,
        OrderAccessService $accessService
    ): Voucher {
        $this->assertSellerStoreAccess($actor, $storeId, $accessService);

        return $this->persistVoucher($actor, $data, 'seller', $storeId);
    }

    public function updateSellerVoucher(
        User $actor,
        int $storeId,
        int $voucherId,
        array $data,
        OrderAccessService $accessService
    ): Voucher {
        $this->assertSellerStoreAccess($actor, $storeId, $accessService);
        $voucher = Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->findOrFail($voucherId);

        return $this->persistVoucher($actor, $data, 'seller', $storeId, $voucher);
    }

    public function deactivatePlatformVoucher(Voucher $voucher): Voucher
    {
        abort_unless($voucher->sponsor === 'platform', 404);
        $voucher->update(['is_active' => false]);

        return $voucher->fresh(['stores:id,name', 'products:id,name', 'categories:id,name']);
    }

    public function deactivateSellerVoucher(
        User $actor,
        int $storeId,
        int $voucherId,
        OrderAccessService $accessService
    ): Voucher {
        $this->assertSellerStoreAccess($actor, $storeId, $accessService);
        $voucher = Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->findOrFail($voucherId);
        $voucher->update(['is_active' => false]);

        return $voucher->fresh(['products:id,name', 'categories:id,name']);
    }

    public function settings(): ?array
    {
        $settings = DB::table('voucher_settings')->where('id', 1)->first();

        return $settings === null ? null : (array) $settings;
    }

    public function updateSettings(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $query = DB::table('voucher_settings')->where('id', 1)->lockForUpdate();
            $existing = $query->first();

            if ($existing) {
                DB::table('voucher_settings')
                    ->where('id', 1)
                    ->update([...$data, 'updated_at' => now()]);
            } else {
                DB::table('voucher_settings')->insert([
                    'id' => 1,
                    ...$data,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $this->settings() ?? [];
        });
    }

    /**
     * Validate a voucher against database-priced cart items. Preview calls this without a lock;
     * checkout locks the voucher row so usage-limit checks and redemption serialize.
     *
     * @param  Collection<int, array>  $items
     */
    public function prepareForCheckout(
        ?string $code,
        int $userId,
        Collection $items,
        bool $lock
    ): ?array {
        $normalizedCode = strtoupper(trim((string) $code));
        if ($normalizedCode === '') {
            return null;
        }

        $query = Voucher::query()
            ->with(['stores:id', 'products:id', 'categories:id'])
            ->where('code', $normalizedCode);
        if ($lock) {
            $query->lockForUpdate();
        }
        $voucher = $query->first();

        if (! $voucher || ! $voucher->is_active) {
            $this->invalidVoucher('The voucher code is invalid or inactive.');
        }

        $now = now();
        if ($now->lt($voucher->starts_at) || $now->gt($voucher->ends_at)) {
            $this->invalidVoucher('The voucher is not currently within its valid period.');
        }

        $redemptions = VoucherRedemption::query()->where('voucher_id', $voucher->id);
        if ($voucher->usage_limit !== null && (clone $redemptions)->count() >= $voucher->usage_limit) {
            $this->invalidVoucher('The voucher usage limit has been reached.');
        }
        if (
            $voucher->per_user_usage_limit !== null
            && (clone $redemptions)->where('user_id', $userId)->count() >= $voucher->per_user_usage_limit
        ) {
            $this->invalidVoucher('You have reached the usage limit for this voucher.');
        }

        $eligibleStores = $voucher->stores->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $eligibleProducts = $voucher->products->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $eligibleCategories = $voucher->categories->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $eligibleItemIds = [];
        $eligibleSubtotalMinor = 0;
        $eligibleQuantity = 0;

        foreach ($items as $item) {
            $product = $item['product'];
            $storeId = (int) $item['store_id'];
            if (
                $voucher->sponsor === 'seller'
                && $storeId !== (int) $voucher->store_id
            ) {
                continue;
            }
            if ($eligibleStores !== [] && ! in_array($storeId, $eligibleStores, true)) {
                continue;
            }
            if ($eligibleProducts !== [] && ! in_array((int) $product->id, $eligibleProducts, true)) {
                continue;
            }
            if (
                $eligibleCategories !== []
                && ! in_array((int) $product->category_id, $eligibleCategories, true)
            ) {
                continue;
            }

            $eligibleItemIds[] = (int) $item['cart_item_id'];
            $eligibleSubtotalMinor = $this->safeAdd(
                $eligibleSubtotalMinor,
                (int) $item['subtotal_cents']
            );
            $eligibleQuantity += (int) $item['quantity'];
        }

        if ($eligibleItemIds === []) {
            $this->invalidVoucher('No cart items are eligible for this voucher.');
        }
        if ($eligibleSubtotalMinor < (int) $voucher->minimum_purchase_minor) {
            $this->invalidVoucher('The eligible purchase amount does not meet the voucher minimum.');
        }
        if ($eligibleQuantity < (int) $voucher->min_eligible_items) {
            $this->invalidVoucher('The cart does not contain enough eligible item units.');
        }

        return [
            'voucher_id' => (int) $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'sponsor' => $voucher->sponsor,
            'discount_type' => $voucher->discount_type,
            'discount_value_bps' => $voucher->discount_value_bps,
            'discount_value_minor' => $voucher->discount_value_minor,
            'maximum_discount_minor' => $voucher->maximum_discount_minor,
            'minimum_purchase_minor' => (int) $voucher->minimum_purchase_minor,
            'eligible_subtotal_minor' => $eligibleSubtotalMinor,
            'eligible_quantity' => $eligibleQuantity,
            'eligible_cart_item_ids' => $eligibleItemIds,
        ];
    }

    public function recordRedemption(
        array $voucherSnapshot,
        int $userId,
        int $orderGroupId
    ): VoucherRedemption {
        $sellerFunded = (int) $voucherSnapshot['seller_funded_minor'];
        $platformFunded = (int) $voucherSnapshot['platform_funded_minor'];

        return VoucherRedemption::query()->create([
            'voucher_id' => $voucherSnapshot['voucher_id'],
            'user_id' => $userId,
            'order_group_id' => $orderGroupId,
            'discount_minor' => $sellerFunded + $platformFunded,
            'seller_funded_minor' => $sellerFunded,
            'platform_funded_minor' => $platformFunded,
            'redeemed_at' => now(),
        ]);
    }

    public function adminRedemptions(Voucher $voucher)
    {
        abort_unless($voucher->sponsor === 'platform', 404);

        return $voucher->redemptions()
            ->with(['user:id,name,email', 'orderGroup:id,order_group_number'])
            ->orderByDesc('redeemed_at')
            ->paginate(25);
    }

    public function sellerRedemptions(
        int $storeId,
        int $voucherId,
        User $actor,
        OrderAccessService $accessService
    ) {
        $this->assertSellerStoreAccess($actor, $storeId, $accessService);
        $voucher = Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->findOrFail($voucherId);

        return $voucher->redemptions()
            ->with(['user:id,name,email', 'orderGroup:id,order_group_number'])
            ->orderByDesc('redeemed_at')
            ->paginate(25);
    }

    public function analytics()
    {
        return Voucher::query()
            ->where('sponsor', 'platform')
            ->withCount('redemptions')
            ->withSum('redemptions', 'discount_minor')
            ->withSum('redemptions', 'seller_funded_minor')
            ->withSum('redemptions', 'platform_funded_minor')
            ->orderByDesc('created_at')
            ->paginate(25);
    }

    private function persistVoucher(
        User $actor,
        array $data,
        string $sponsor,
        ?int $storeId,
        ?Voucher $voucher = null
    ): Voucher {
        $productIds = array_values(array_unique(array_map('intval', $data['product_ids'] ?? [])));
        $categoryIds = array_values(array_unique(array_map('intval', $data['category_ids'] ?? [])));
        $storeIds = array_values(array_unique(array_map('intval', $data['store_ids'] ?? [])));

        if ($sponsor === 'platform' && $storeIds === [] && $productIds === [] && $categoryIds === []) {
            throw ValidationException::withMessages([
                'store_ids' => 'A platform voucher must be restricted to at least one store, product, or category.',
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $data,
            $sponsor,
            $storeId,
            $voucher,
            $productIds,
            $categoryIds,
            $storeIds
        ): Voucher {
            if ($voucher !== null) {
                $voucher = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);
            }

            if ($sponsor === 'seller') {
                $this->validateSellerVoucherLimits($storeId, $data, $voucher?->id);
            }

            if (
                $productIds !== []
                && Product::query()
                    ->whereIn('id', $productIds)
                    ->when($sponsor === 'seller', fn (Builder $query) => $query->where('store_id', $storeId))
                    ->count() !== count($productIds)
            ) {
                throw ValidationException::withMessages([
                    'product_ids' => 'One or more products are not eligible for this voucher scope.',
                ]);
            }

            $attributes = $this->voucherAttributes($data, $sponsor, $storeId, (int) $actor->id);
            $attributes['code'] = strtoupper(trim($attributes['code']));

            try {
                if ($voucher === null) {
                    $voucher = Voucher::query()->create($attributes);
                } else {
                    $voucher->update($attributes);
                }
            } catch (QueryException $exception) {
                if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                    throw ValidationException::withMessages([
                        'code' => 'This voucher code is already in use.',
                    ]);
                }

                throw $exception;
            }

            $voucher->stores()->sync($sponsor === 'platform' ? $storeIds : []);
            $voucher->products()->sync($productIds);
            $voucher->categories()->sync($categoryIds);

            return $voucher->fresh(['stores:id,name', 'products:id,name', 'categories:id,name']);
        });
    }

    private function voucherAttributes(
        array $data,
        string $sponsor,
        ?int $storeId,
        int $actorId
    ): array {
        return [
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sponsor' => $sponsor,
            'store_id' => $storeId,
            'created_by' => $actorId,
            'discount_type' => $data['discount_type'],
            'discount_value_bps' => $data['discount_type'] === 'percentage'
                ? (int) $data['discount_value_bps']
                : null,
            'discount_value_minor' => $data['discount_type'] === 'fixed_amount'
                ? (int) $data['discount_value_minor']
                : null,
            'maximum_discount_minor' => $data['discount_type'] === 'percentage'
                ? ($data['maximum_discount_minor'] ?? null)
                : null,
            'minimum_purchase_minor' => (int) ($data['minimum_purchase_minor'] ?? 0),
            'min_eligible_items' => (int) ($data['min_eligible_items'] ?? 1),
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'usage_limit' => $data['usage_limit'] ?? null,
            'per_user_usage_limit' => $data['per_user_usage_limit'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];
    }

    private function validateSellerVoucherLimits(
        ?int $storeId,
        array $data,
        ?int $exceptVoucherId
    ): void {
        $settings = DB::table('voucher_settings')->where('id', 1)->lockForUpdate()->first();
        if (! $settings) {
            throw ValidationException::withMessages([
                'voucher_settings' => 'Seller voucher limits must be configured by an administrator first.',
            ]);
        }

        $discountType = $data['discount_type'];
        if (
            ($discountType === 'percentage'
                && (int) $data['discount_value_bps'] > (int) $settings->max_seller_percentage_bps)
            || ($discountType === 'fixed_amount'
                && (int) $data['discount_value_minor'] > (int) $settings->max_seller_fixed_discount_minor)
        ) {
            throw ValidationException::withMessages([
                'discount_value_bps' => 'The seller discount exceeds the administrator-configured limit.',
                'discount_value_minor' => 'The seller discount exceeds the administrator-configured limit.',
            ]);
        }

        if (
            $discountType === 'percentage'
            && (
                ! isset($data['maximum_discount_minor'])
                || (int) $data['maximum_discount_minor'] > (int) $settings->max_seller_maximum_discount_minor
            )
        ) {
            throw ValidationException::withMessages([
                'maximum_discount_minor' => 'A maximum discount within the administrator-configured limit is required.',
            ]);
        }

        $durationSeconds = Carbon::parse($data['starts_at'])
            ->diffInSeconds(Carbon::parse($data['ends_at']));
        if ($durationSeconds > (int) $settings->max_seller_duration_days * 86400) {
            throw ValidationException::withMessages([
                'ends_at' => 'The voucher validity period exceeds the administrator-configured limit.',
            ]);
        }

        if (
            empty($data['usage_limit'])
            || (int) $data['usage_limit'] > (int) $settings->max_seller_usage_limit
            || empty($data['per_user_usage_limit'])
            || (int) $data['per_user_usage_limit'] > (int) $settings->max_seller_per_user_usage_limit
        ) {
            throw ValidationException::withMessages([
                'usage_limit' => 'Seller vouchers require usage limits within the administrator-configured maximums.',
                'per_user_usage_limit' => 'Seller vouchers require usage limits within the administrator-configured maximums.',
            ]);
        }

        $activeCount = Voucher::query()
            ->where('sponsor', 'seller')
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>=', now())
            ->when($exceptVoucherId, fn (Builder $query) => $query->where('id', '!=', $exceptVoucherId))
            ->count();
        $isCurrentlyActive = ($data['is_active'] ?? true)
            && Carbon::parse($data['starts_at'])->lte(now())
            && Carbon::parse($data['ends_at'])->gte(now());
        if (
            $isCurrentlyActive
            && $activeCount >= (int) $settings->max_active_seller_vouchers_per_store
        ) {
            throw ValidationException::withMessages([
                'is_active' => 'The store has reached its administrator-configured active voucher limit.',
            ]);
        }
    }

    private function assertSellerStoreAccess(
        User $actor,
        int $storeId,
        OrderAccessService $accessService
    ): void {
        abort_unless($accessService->canAccessStore($actor, $storeId), 404);
    }

    private function invalidVoucher(string $message): never
    {
        throw ValidationException::withMessages([
            'voucher_code' => $message,
        ]);
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > self::MAX_AMOUNT_MINOR - $left) {
            $this->invalidVoucher('The eligible purchase amount exceeds the supported range.');
        }

        return $left + $right;
    }
}
