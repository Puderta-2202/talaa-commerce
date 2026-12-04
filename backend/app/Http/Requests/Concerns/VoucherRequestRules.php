<?php

namespace App\Http\Requests\Concerns;

use App\Models\Voucher;
use Illuminate\Validation\Rule;

trait VoucherRequestRules
{
    protected function voucherRules(): array
    {
        $routeVoucher = $this->route('voucher');
        $voucherId = $routeVoucher instanceof Voucher
            ? $routeVoucher->id
            : (is_numeric($routeVoucher) ? (int) $routeVoucher : null);

        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'discount_type' => ['required', Rule::in(['percentage', 'fixed_amount'])],
            'discount_value_bps' => [
                'required_if:discount_type,percentage',
                'prohibited_unless:discount_type,percentage',
                'integer',
                'between:1,10000',
            ],
            'discount_value_minor' => [
                'required_if:discount_type,fixed_amount',
                'prohibited_unless:discount_type,fixed_amount',
                'integer',
                'min:1',
                'max:999999999999999',
            ],
            'maximum_discount_minor' => [
                'sometimes',
                'nullable',
                'integer',
                'min:1',
                'max:999999999999999',
                'prohibited_if:discount_type,fixed_amount',
            ],
            'minimum_purchase_minor' => [
                'sometimes',
                'integer',
                'min:0',
                'max:999999999999999',
            ],
            'min_eligible_items' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'per_user_usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'is_active' => ['sometimes', 'boolean'],
            'product_ids' => ['sometimes', 'array', 'max:1000'],
            'product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'category_ids' => ['sometimes', 'array', 'max:1000'],
            'category_ids.*' => ['integer', 'distinct', 'exists:categories,id'],
            'store_ids' => ['sometimes', 'array', 'max:1000'],
            'store_ids.*' => ['integer', 'distinct', 'exists:stores,id'],
        ];
    }
}
