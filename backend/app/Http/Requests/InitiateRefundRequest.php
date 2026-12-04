<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitiateRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.order_id' => ['required', 'integer', 'distinct', 'exists:orders,id'],
            'allocations.*.refund_amount_minor' => ['required', 'integer', 'min:1'],
            'allocations.*.seller_debit_minor' => [
                'required',
                'integer',
                'min:0',
            ],
            'allocations.*.platform_funded_minor' => [
                'required',
                'integer',
                'min:0',
            ],
        ];
    }
}
