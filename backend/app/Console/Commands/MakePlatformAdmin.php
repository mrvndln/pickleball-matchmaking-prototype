<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class MakePlatformAdmin extends Command
{
    protected $signature = 'platform:make-admin';

    protected $description = 'Create or promote an account as a Court Flow platform administrator';

    public function handle(): int
    {
        $name = $this->ask('Administrator name');
        $email = Str::lower((string) $this->ask('Administrator email'));
        if (! $name || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Enter a name and a valid email address.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();
        if ($user) {
            if (! $this->confirm("Promote the existing account {$email} to platform administrator?")) {
                return self::FAILURE;
            }
            $user->update(['is_platform_admin' => true]);
        } else {
            $password = $this->secret('Administrator password (minimum 12 characters)');
            if (! is_string($password) || strlen($password) < 12) {
                $this->error('The administrator password must contain at least 12 characters.');

                return self::FAILURE;
            }

            User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'is_platform_admin' => true,
            ]);
        }

        $this->info("Platform administrator ready: {$email}");

        return self::SUCCESS;
    }
}
