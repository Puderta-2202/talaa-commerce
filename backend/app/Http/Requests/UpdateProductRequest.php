<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $product = $this->route('product');

        return [
            'category_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:categories,id',
            ],

            'brand_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:brands,id',
            ],

            'name' => [
                'sometimes',
                'required',
                'string',
                'min:2',
                'max:200',
            ],

            'sku' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('products', 'sku')
                    ->where('store_id', $product?->store_id)
                    ->ignore($product?->id),
            ],

            'description' => [
                'sometimes',
                'nullable',
                'string',
            ],

            'product_type' => [
                'sometimes',
                Rule::in(['simple', 'variable']),
            ],

            'price' => [
                'sometimes',
                'required',
                'numeric',
                'min:0',
                'max:9999999999999.99',
            ],

            'compare_at_price' => [
                'sometimes',
                'nullable',
                'numeric',
                'min:0',
                'max:9999999999999.99',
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
                'sometimes',
                'nullable',
                'numeric',
                'min:0',
                'max:99999999.99',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $product = $this->route('product');

                if (! $product) {
                    return;
                }

                $price = $this->input('price', $product->price);
                $compareAtPrice = $this->input(
                    'compare_at_price',
                    $product->compare_at_price
                );

                if (
                    $compareAtPrice !== null &&
                    (float) $compareAtPrice <= (float) $price
                ) {
                    $validator->errors()->add(
                        'compare_at_price',
                        'Compare at price must be greater than the selling price.'
                    );
                }
            },
        ];
    }
}
