<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\VoucherRequestRules;
use Illuminate\Foundation\Http\FormRequest;

class AdminVoucherRequest extends FormRequest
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
            'store_ids' => ['required_without_all:product_ids,category_ids', 'array', 'max:1000'],
        ];
    }
}
