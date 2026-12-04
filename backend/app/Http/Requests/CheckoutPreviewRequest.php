<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'address_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'shipping_method_ids' => ['sometimes', 'array'],
            'shipping_method_ids.*' => ['integer', 'min:1'],
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
