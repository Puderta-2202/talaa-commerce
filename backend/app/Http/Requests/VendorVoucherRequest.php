<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\VoucherRequestRules;
use Illuminate\Foundation\Http\FormRequest;

class VendorVoucherRequest extends FormRequest
{
    use VoucherRequestRules;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            ...$this->voucherRules(),
            'store_ids' => ['prohibited'],
            'usage_limit' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'per_user_usage_limit' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
    }
}
