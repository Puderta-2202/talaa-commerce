<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            [
                'name' => 'super_admin',
                'display_name' => 'Super Administrator',
                'description' => 'Memiliki seluruh akses untuk mengelola platform.',
            ],
            [
                'name' => 'admin',
                'display_name' => 'Administrator',
                'description' => 'Mengelola operasional platform sesuai permission.',
            ],
            [
                'name' => 'staff',
                'display_name' => 'Staff',
                'description' => 'Menjalankan tugas operasional terbatas.',
            ],
            [
                'name' => 'vendor',
                'display_name' => 'Vendor',
                'description' => 'Mengelola toko dan aktivitas penjualan.',
            ],
            [
                'name' => 'customer',
                'display_name' => 'Customer',
                'description' => 'Melakukan aktivitas belanja.',
            ],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(
                ['name' => $role['name']],
                $role
            );
        }
    }
}