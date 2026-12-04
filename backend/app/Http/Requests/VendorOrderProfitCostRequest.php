<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VendorOrderProfitCostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'cogs_idr' => ['required', 'integer', 'between:0,9000000000000000'],
            'packing_idr' => ['required', 'integer', 'between:0,9000000000000000'],
            'advertising_idr' => ['required', 'integer', 'between:0,9000000000000000'],
        ];
    }
}
