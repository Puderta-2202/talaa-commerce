<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $methods = [
            [
                'code' => 'bank_transfer',
                'name' => 'Bank Transfer',
                'type' => 'bank_transfer',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 1,
            ],
            [
                'code' => 'virtual_account',
                'name' => 'Virtual Account',
                'type' => 'virtual_account',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 2,
            ],
            [
                'code' => 'qris',
                'name' => 'QRIS',
                'type' => 'qris',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 3,
            ],
            [
                'code' => 'e_wallet',
                'name' => 'E-Wallet',
                'type' => 'e_wallet',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 4,
            ],
            [
                'code' => 'card',
                'name' => 'Credit/Debit Card',
                'type' => 'card',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 5,
            ],
            [
                'code' => 'retail',
                'name' => 'Retail Payment',
                'type' => 'retail',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 6,
            ],
            [
                'code' => 'cod',
                'name' => 'Cash on Delivery',
                'type' => 'cod',
                'provider' => null,
                'is_active' => false,
                'sort_order' => 7,
            ],
        ];

        foreach ($methods as $method) {
            PaymentMethod::updateOrCreate(
                ['code' => $method['code']],
                $method
            );
        }
    }
}
