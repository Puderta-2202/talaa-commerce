<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSettlementPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'eligible_order_statuses' => ['required', 'array', 'min:1'],
            'eligible_order_statuses.*' => [
                'required',
                'string',
                'distinct',
                Rule::in(['delivered', 'completed']),
            ],
            'require_shipment_delivered' => ['required', 'boolean'],
            'release_delay_days' => ['required', 'integer', 'min:0', 'max:365'],
            'block_pending_refunds' => ['required', 'boolean'],
        ];
    }
}
