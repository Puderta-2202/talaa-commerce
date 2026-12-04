<?php

namespace App\Http\Requests;

use App\Enums\OrderPaymentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminOrderGroupIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'payment_status' => [
                'sometimes',
                'string',
                Rule::enum(OrderPaymentStatus::class),
            ],
            'customer_id' => [
                'sometimes',
                'integer',
                'exists:users,id',
            ],
            'from_date' => [
                'sometimes',
                'date',
            ],
            'to_date' => [
                'sometimes',
                'date',
                'after_or_equal:from_date',
            ],
            'sort' => [
                'sometimes',
                Rule::in(['newest', 'oldest']),
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ];
    }
}
