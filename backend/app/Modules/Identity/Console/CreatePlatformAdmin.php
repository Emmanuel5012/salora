<?php

namespace App\Modules\Identity\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\Rules\Password;

class CreatePlatformAdmin extends Command
{
    protected $signature = 'salora:create-platform-admin {email} {name} {--role=super_admin}';

    protected $description = 'Create a platform staff user (password is read from a hidden prompt, never from arguments)';

    public function handle(): int
    {
        $role = $this->option('role');
        if (! array_key_exists($role, config('salora.platform_roles'))) {
            $this->error('Unknown platform role. Valid: '.implode(', ', array_keys(config('salora.platform_roles'))));

            return self::FAILURE;
        }

        $password = $this->secret('Password (min 12 chars, mixed case, numbers)');
        $validator = validator(['password' => $password], ['password' => [Password::min(12)->letters()->mixedCase()->numbers()]]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $user = new User(['name' => $this->argument('name'), 'email' => $this->argument('email'), 'password' => $password]);
        $user->is_platform_staff = true;
        $user->platform_role = $role;
        $user->email_verified_at = now();
        $user->save();

        $this->info("Platform user {$user->email} created with role {$role}.");

        return self::SUCCESS;
    }
}
