<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function validationData(): array
    {
        return [
            ...parent::validationData(),
            'idempotency_key' => $this->header('Idempotency-Key'),
        ];
    }

    public function rules(): array
    {
        return [
            'address_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'payment_method_id' => ['required', 'integer', 'min:1'],
            'shipping_method_ids' => ['required', 'array', 'min:1'],
            'shipping_method_ids.*' => ['required', 'integer', 'min:1'],
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'idempotency_key' => [
                'required',
                'string',
                'min:8',
                'max:100',
                'regex:/^[A-Za-z0-9._:-]+$/',
            ],
        ];
    }
}
