<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ManualLedgerAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'direction' => ['required', 'in:credit,debit'],
            'balance_bucket' => ['required', 'in:pending,available'],
            'reference' => ['required', 'string', 'max:150'],
            'idempotency_reference' => ['required', 'string', 'max:190'],
            'description' => ['required', 'string', 'max:500'],
        ];
    }
}
