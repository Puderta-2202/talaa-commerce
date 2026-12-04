<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReturnPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'return_window_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'vendor_response_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'dispute_resolution_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'eligible_order_statuses' => ['sometimes', 'array', 'min:1'],
            'eligible_order_statuses.*' => [Rule::in(['delivered', 'completed'])],
            'reason_categories' => ['sometimes', 'array', 'max:50'],
            'reason_categories.*' => ['required', 'string', 'max:80', 'distinct'],
            'hold_settlement_on_return' => ['sometimes', 'boolean'],
            'hold_settlement_on_dispute' => ['sometimes', 'boolean'],
        ];
    }
}
