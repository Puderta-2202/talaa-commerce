<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StartReturnRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'seller_debit_minor' => ['required', 'integer', 'min:0'],
            'platform_funded_minor' => ['required', 'integer', 'min:0'],
        ];
    }
}
