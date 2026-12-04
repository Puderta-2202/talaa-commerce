<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'outcome' => ['required', Rule::in(['resolved', 'rejected'])],
            'reason' => ['required', 'string', 'max:5000'],
            'refund_recommended' => ['required', 'boolean'],
        ];
    }
}
