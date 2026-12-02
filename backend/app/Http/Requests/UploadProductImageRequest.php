<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadProductImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'images' => [
                'required',
                'array',
                'min:1',
                'max:10',
            ],

            'images.*' => [
                'required',
                'image',
                'mimes:jpeg,jpg,png,webp',
                'max:5120',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'images.required' => 'At least one product image is required.',
            'images.max' => 'You can upload a maximum of 10 images at once.',
            'images.*.image' => 'Each uploaded file must be an image.',
            'images.*.mimes' => 'Images must use JPEG, JPG, PNG, or WEBP format.',
            'images.*.max' => 'Each image must not exceed 5 MB.',
        ];
    }
}
