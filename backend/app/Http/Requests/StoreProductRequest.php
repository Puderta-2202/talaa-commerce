<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'store_id' => [
                'required',
                'integer',
                'exists:stores,id',
            ],

            'category_id' => [
                'nullable',
                'integer',
                'exists:categories,id',
            ],

            'brand_id' => [
                'nullable',
                'integer',
                'exists:brands,id',
            ],

            'name' => [
                'required',
                'string',
                'min:2',
                'max:200',
            ],

            'sku' => [
                'required',
                'string',
                'max:100',
                Rule::unique('products', 'sku')
                    ->where('store_id', $this->input('store_id')),
            ],

            'description' => [
                'nullable',
                'string',
            ],

            'product_type' => [
                'sometimes',
                Rule::in(['simple', 'variable']),
            ],

            'price' => [
                'required',
                'numeric',
                'min:0',
                'max:9999999999999.99',
            ],

            'compare_at_price' => [
                'nullable',
                'numeric',
                'min:0',
                'max:9999999999999.99',
                'gt:price',
            ],

            'status' => [
                'sometimes',
                Rule::in(['draft', 'active', 'inactive']),
            ],

            'is_featured' => [
                'sometimes',
                'boolean',
            ],

            'weight' => [
                'nullable',
                'numeric',
                'min:0',
                'max:99999999.99',
            ],
        ];
    }
}
