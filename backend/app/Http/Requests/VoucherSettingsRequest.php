<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VoucherSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'max_seller_percentage_bps' => ['required', 'integer', 'between:1,10000'],
            'max_seller_fixed_discount_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'max_seller_maximum_discount_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'max_seller_duration_days' => ['required', 'integer', 'between:1,3650'],
            'max_active_seller_vouchers_per_store' => ['required', 'integer', 'between:1,10000'],
            'max_seller_usage_limit' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'max_seller_per_user_usage_limit' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
    }
}
