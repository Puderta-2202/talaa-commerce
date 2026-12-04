<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePricingPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'commission_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'service_fee_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'fixed_fee_idr' => ['sometimes', 'nullable', 'integer', 'between:0,9000000000000000'],
            'fixed_fee_basis' => [
                'sometimes',
                'nullable',
                Rule::in(['per_unit', 'per_order', 'per_checkout']),
            ],
            'seller_discount_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'store_voucher_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'platform_voucher_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'buyer_service_fee_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'buyer_fixed_fee_per_unit_idr' => ['sometimes', 'nullable', 'integer', 'between:0,9000000000000000'],
            'tax_rate_bps' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'tax_basis' => [
                'sometimes',
                'required_with:tax_rate_bps',
                'nullable',
                Rule::in(['gross', 'after_seller_discounts', 'after_all_discounts']),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
