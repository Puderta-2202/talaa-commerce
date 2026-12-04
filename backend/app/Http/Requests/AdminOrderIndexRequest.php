<?php

namespace App\Http\Requests;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminOrderIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'status' => [
                'sometimes',
                'string',
                Rule::enum(OrderStatus::class),
            ],
            'payment_status' => [
                'sometimes',
                'string',
                Rule::enum(OrderPaymentStatus::class),
            ],
            'store_id' => [
                'sometimes',
                'integer',
                'exists:stores,id',
            ],
            'customer_id' => [
                'sometimes',
                'integer',
                'exists:users,id',
            ],
            'search' => [
                'sometimes',
                'string',
                'max:100',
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
