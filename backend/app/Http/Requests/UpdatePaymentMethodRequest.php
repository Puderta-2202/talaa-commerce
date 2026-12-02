<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $paymentMethod = $this->route('paymentMethod');

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                'alpha_dash',
                Rule::unique('payment_methods', 'code')
                    ->ignore($paymentMethod?->id),
            ],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
            ],
            'type' => [
                'sometimes',
                'required',
                'string',
                'max:30',
            ],
            'provider' => [
                'nullable',
                'string',
                'max:50',
            ],
            'instructions' => [
                'nullable',
                'string',
            ],
            'configuration' => [
                'nullable',
                'array',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
            'sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
        ];
    }
}
