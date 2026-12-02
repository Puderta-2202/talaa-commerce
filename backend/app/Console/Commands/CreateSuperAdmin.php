<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateSuperAdmin extends Command
{
    protected $signature = 'app:create-super-admin';

    protected $description = 'Create the initial Talaa Commerce Super Admin';

    public function handle(): int
    {
        // Prevent duplicate initial Super Admin creation.
        $alreadyExists = User::whereHas('roles', function ($query) {
            $query->where('name', 'super_admin');
        })->exists();

        if ($alreadyExists) {
            $this->error('A Super Admin account already exists.');

            return self::FAILURE;
        }

        $name = trim($this->ask('Enter Super Admin name'));
        $email = strtolower(trim($this->ask('Enter Super Admin email')));
        $password = $this->secret('Enter password (minimum 12 characters)');
        $passwordConfirmation = $this->secret('Confirm password');

        if ($password !== $passwordConfirmation) {
            $this->error('Password confirmation does not match.');

            return self::FAILURE;
        }

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $role = Role::where('name', 'super_admin')->first();

        if (! $role) {
            $this->error('Super Admin role was not found. Run the database seeders first.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password, $role) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
            ]);

            $user->roles()->attach($role->id);
        });

        $this->newLine();
        $this->info('Super Admin account created successfully!');
        $this->line("Name: {$name}");
        $this->line("Email: {$email}");
        $this->newLine();

        return self::SUCCESS;
    }
}
