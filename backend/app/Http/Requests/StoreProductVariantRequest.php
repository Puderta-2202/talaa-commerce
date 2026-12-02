<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'sku' => [
                'required',
                'string',
                'max:100',
            ],

            'price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'compare_at_price' => [
                'nullable',
                'numeric',
                'gt:price',
            ],

            'weight' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'image_id' => [
                'nullable',
                'integer',
                'exists:product_images,id',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'option_value_ids' => [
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

    public function messages(): array
    {
        return [
            'sku.required' => 'Variant SKU is required.',
            'sku.max' => 'Variant SKU cannot exceed 100 characters.',

            'price.required' => 'Variant price is required.',
            'price.numeric' => 'Variant price must be numeric.',
            'price.min' => 'Variant price cannot be negative.',

            'compare_at_price.gt' => 'Compare-at price must be greater than selling price.',

            'weight.numeric' => 'Weight must be numeric.',
            'weight.min' => 'Weight cannot be negative.',

            'image_id.exists' => 'Selected product image does not exist.',

            'option_value_ids.required' => 'At least one option value must be selected.',
            'option_value_ids.array' => 'Option values must be provided as an array.',
            'option_value_ids.min' => 'At least one option value must be selected.',
            'option_value_ids.*.distinct' => 'Duplicate option values are not allowed.',
            'option_value_ids.*.exists' => 'Selected option value does not exist.',
        ];
    }
}
