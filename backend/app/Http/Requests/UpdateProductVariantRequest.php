<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sku' => [
                'sometimes',
                'required',
                'string',
                'max:100',
            ],

            'price' => [
                'sometimes',
                'required',
                'numeric',
                'min:0',
            ],

            'compare_at_price' => [
                'sometimes',
                'nullable',
                'numeric',
                'min:0',
            ],

            'weight' => [
                'sometimes',
                'nullable',
                'numeric',
                'min:0',
            ],

            'image_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:product_images,id',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'option_value_ids' => [
                'sometimes',
                'required',
                'array',
                'min:1',
            ],

            'option_value_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:product_option_values,id',
            ],
        ];
    }
}
