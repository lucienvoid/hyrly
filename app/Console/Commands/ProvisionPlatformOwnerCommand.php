<?php

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class ProvisionPlatformOwnerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * Passwords are never accepted as CLI arguments to avoid leaking secrets
     * into shell history or process listings.
     *
     * @var string
     */
    protected $signature = 'hyrly:provision-platform-owner
        {--email= : Platform owner email address (defaults to configured owner email)}
        {--username= : Platform owner username (defaults to configured owner username)}
        {--name=WebspyreTech Platform Owner : Platform owner display name}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Securely and idempotently provision the initial HYRLY Platform Super Admin.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! (bool) config('hyrly.platform.provisioning_enabled', false)) {
            $this->error('Platform owner provisioning is disabled.');
            $this->line('Set HYRLY_ENABLE_PLATFORM_PROVISIONING=true only during an authorized bootstrap window.');

            return self::FAILURE;
        }

        if (app()->isProduction() && $this->input->isInteractive()) {
            if (! $this->confirm('You are running in PRODUCTION. Confirm authorized Platform Super Admin provisioning?', false)) {
                $this->warn('Provisioning aborted.');

                return self::FAILURE;
            }
        }

        $configuredEmail = (string) config('hyrly.platform.owner_email', 'webspyretech@gmail.com');
        $configuredUsername = (string) config('hyrly.platform.owner_username', 'webspyretech');

        $email = Str::lower(trim((string) ($this->option('email') ?: $configuredEmail)));
        $username = Str::lower(trim((string) ($this->option('username') ?: $configuredUsername)));
        $name = trim((string) $this->option('name'));

        $identityValidator = Validator::make(
            ['name' => $name, 'username' => $username, 'email' => $email],
            [
                'name' => ['required', 'string', 'max:255'],
                'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9](?:[a-z0-9._-]{1,48}[a-z0-9])$/'],
                'email' => ['required', 'string', 'email', 'max:255'],
            ],
        );

        if ($identityValidator->fails()) {
            foreach ($identityValidator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        /** @var User|null $existingSuperAdmin */
        $existingSuperAdmin = User::query()
            ->where('platform_role', PlatformRole::SuperAdmin)
            ->first();

        if ($existingSuperAdmin !== null) {
            if ($existingSuperAdmin->email === $email && $existingSuperAdmin->username === $username) {
                $this->info("Platform Super Admin already provisioned for {$existingSuperAdmin->email} ({$existingSuperAdmin->username}). No changes made.");

                return self::SUCCESS;
            }

            $this->error('An initial Platform Super Admin already exists with a different account. Refusing to create a duplicate owner.');

            return self::FAILURE;
        }

        /** @var User|null $conflictingUser */
        $conflictingUser = User::query()
            ->where('email', $email)
            ->orWhere('username', $username)
            ->first();

        if ($conflictingUser !== null) {
            $this->error('An existing non-superadmin account uses that email or username.');
            $this->line('Refusing to automatically elevate privileges based on email or username alone.');

            return self::FAILURE;
        }

        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        $passwordValidator = Validator::make(
            ['password' => $password],
            [
                'password' => [
                    'required',
                    'string',
                    Password::min(12)->mixedCase()->numbers()->symbols(),
                ],
            ],
        );

        if ($passwordValidator->fails()) {
            foreach ($passwordValidator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $owner = DB::transaction(function () use ($name, $username, $email, $password): User {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'email_verified_at' => now(),
                'platform_role' => PlatformRole::SuperAdmin,
                'is_active' => true,
                'password' => $password,
            ]);
            $user->save();

            AuditLog::record(
                action: 'platform_owner.provisioned',
                actor: $user,
                subject: $user,
                metadata: [
                    'email' => $user->email,
                    'username' => $user->username,
                    'platform_role' => PlatformRole::SuperAdmin->value,
                    'source' => 'artisan_command',
                ],
            );

            return $user;
        });

        $this->info("Provisioned Platform Super Admin: {$owner->email} (username: {$owner->username}).");
        $this->warn('Two-factor authentication (TOTP) will be enforced before platform routes can be accessed.');
        $this->line('Remember to unset HYRLY_ENABLE_PLATFORM_PROVISIONING and HYRLY_PLATFORM_OWNER_PASSWORD immediately.');

        return self::SUCCESS;
    }

    /**
     * Read password securely via env var (non-interactive) or masked prompt.
     */
    private function resolvePassword(): ?string
    {
        $envPassword = getenv('HYRLY_PLATFORM_OWNER_PASSWORD');

        if ($envPassword !== false && $envPassword !== '') {
            return $envPassword;
        }

        if (! $this->input->isInteractive()) {
            $this->error('No password provided. Run interactively or supply HYRLY_PLATFORM_OWNER_PASSWORD via environment.');

            return null;
        }

        $password = (string) $this->secret('Enter a strong password for the Platform Super Admin (min 12 chars, mixed case, number, symbol)');
        $confirmation = (string) $this->secret('Confirm password');

        if ($password !== $confirmation) {
            $this->error('Passwords do not match.');

            return null;
        }

        return $password;
    }
}
