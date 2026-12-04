<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'amount' => ['prohibited'],
            'bank_code' => ['required', 'string', 'max:40'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_holder_name' => ['required', 'string', 'max:180'],
            'account_number' => ['required', 'string', 'max:80', 'regex:/^[0-9A-Za-z-]+$/'],
        ];
    }
}
