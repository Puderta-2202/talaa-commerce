<?php

namespace App\Http\Requests;

use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VendorOrderIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'store_id' => [
                'sometimes',
                'integer',
                'exists:stores,id',
            ],
            'status' => [
                'sometimes',
                'string',
                Rule::enum(OrderStatus::class),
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
