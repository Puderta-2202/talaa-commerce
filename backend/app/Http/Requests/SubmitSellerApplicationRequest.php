<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitSellerApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'business_name' => [
                'required',
                'string',
                'max:255',
            ],

            'business_type' => [
                'required',
                'string',
                'in:individual,sole_proprietorship,partnership,company',
            ],

            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],

            'business_email' => [
                'nullable',
                'email',
                'max:255',
            ],

            'business_phone' => [
                'nullable',
                'string',
                'max:30',
            ],

            'business_website' => [
                'nullable',
                'url',
                'max:255',
            ],
        ];
    }
}
