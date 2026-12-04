<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $paymentMethod = $this->route('paymentMethod');

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                'alpha_dash',
                Rule::unique('payment_methods', 'code')
                    ->ignore($paymentMethod?->id),
            ],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
            ],
            'type' => [
                'sometimes',
                'required',
                'string',
                'max:30',
            ],
            'provider' => [
                'nullable',
                'string',
                'max:50',
            ],
            'instructions' => [
                'nullable',
                'string',
            ],
            'configuration' => [
                'nullable',
                'array',
            ],
            'secret_configuration' => [
                'nullable',
                'array',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
            'sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $configuration = $this->input('configuration', []);
                if (is_array($configuration)) {
                    $this->rejectSecretsInPublicConfiguration(
                        $configuration,
                        'configuration',
                        $validator
                    );
                }
            },
        ];
    }

    private function rejectSecretsInPublicConfiguration(
        array $configuration,
        string $path,
        Validator $validator
    ): void {
        foreach ($configuration as $key => $value) {
            if (preg_match('/secret|password|credential|private|api[_-]?key|access[_-]?token|refresh[_-]?token|(^|[_-])token([_-]|$)/i', (string) $key)) {
                $validator->errors()->add($path.'.'.$key, 'Store credentials under secret_configuration.');
            } elseif (is_array($value)) {
                $this->rejectSecretsInPublicConfiguration($value, $path.'.'.$key, $validator);
            }
        }
    }
}
