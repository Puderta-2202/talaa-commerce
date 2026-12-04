<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ShippingRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'shipping_method_id' => ['required', 'integer', 'exists:shipping_methods,id'],
            'shipping_zone_id' => ['required', 'integer', 'exists:shipping_zones,id'],
            'base_amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'amount_per_weight_unit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'product_weight_unit' => ['sometimes', 'nullable', 'in:g,kg'],
            'minimum_weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'maximum_weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
