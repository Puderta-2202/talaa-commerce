<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class FailPayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:1000']];
    }
}
