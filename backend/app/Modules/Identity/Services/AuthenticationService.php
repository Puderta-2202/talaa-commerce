<?php

namespace App\Modules\Identity\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthenticationService
{
    /**
     * Register a new customer.
     */
    public function register(array $data): array
    {
        $customerRole = Role::where('name', 'customer')->first();

        if (! $customerRole) {
            throw new \RuntimeException(
                'Customer role not found. Please run database seeders.'
            );
        }

        return DB::transaction(function () use ($data, $customerRole) {
            $user = User::create([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'password' => $data['password'],
            ]);

            $user->roles()->attach($customerRole->id);

            $token = $user->createToken('talaa-web')->plainTextToken;

            return [
                'user' => $user->load('roles'),
                'token' => $token,
            ];
        });
    }

    /**
     * Authenticate an existing user.
     */
    public function login(array $data): array
    {
        $user = User::where(
            'email',
            strtolower($data['email'])
        )->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $deviceName = $data['device_name'] ?? 'talaa-web';

        $token = $user->createToken($deviceName)->plainTextToken;

        return [
            'user' => $user->load('roles'),
            'token' => $token,
        ];
    }

    /**
     * Revoke the current access token.
     */
    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }
}
