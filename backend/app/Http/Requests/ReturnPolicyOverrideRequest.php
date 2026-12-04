<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReturnPolicyOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['nullable', 'integer', 'exists:products,id', 'required_without:category_id', 'prohibits:category_id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id', 'required_without:product_id', 'prohibits:product_id'],
            'is_returnable' => ['required', 'boolean'],
            'return_window_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }
}
