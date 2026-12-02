<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'decimal:0,2',
            ],
            'reason' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Nominal refund wajib diisi.',
            'amount.numeric' => 'Nominal refund harus berupa angka.',
            'amount.gt' => 'Nominal refund harus lebih besar dari nol.',
            'amount.decimal' => 'Nominal refund maksimal memiliki dua angka desimal.',
            'reason.max' => 'Alasan refund maksimal 1000 karakter.',
        ];
    }
}