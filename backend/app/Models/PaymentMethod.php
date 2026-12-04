<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentMethod extends Model
{
    protected $hidden = [
        'secret_configuration',
    ];

    protected $fillable = [
        'code',
        'name',
        'type',
        'provider',
        'instructions',
        'configuration',
        'secret_configuration',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'secret_configuration' => 'encrypted:array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function safePublicConfiguration(): array
    {
        return $this->removeSensitiveConfiguration($this->configuration ?? []);
    }

    private function removeSensitiveConfiguration(array $configuration): array
    {
        foreach ($configuration as $key => $value) {
            if (preg_match('/secret|password|credential|private|api[_-]?key|access[_-]?token|refresh[_-]?token|(^|[_-])token([_-]|$)/i', (string) $key)) {
                unset($configuration[$key]);

                continue;
            }

            if (is_array($value)) {
                $configuration[$key] = $this->removeSensitiveConfiguration($value);
            }
        }

        return $configuration;
    }
}
