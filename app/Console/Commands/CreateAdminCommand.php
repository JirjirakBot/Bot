<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Create or reset the web-console (/admin) super-admin.
 *
 * Filament 5 dropped `make:filament-user`, and every `User` row here is a super-admin
 * (customers are `BotUser`), so the installer needs a supported way to mint the first operator
 * instead of piping a password through `tinker`.
 *
 * The password is read from the ADMIN_PASSWORD environment variable by preference: an argument on
 * the command line is visible in `ps` output and lands in shell history, which for the credential
 * that opens the whole install is not a detail.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'bot:create-admin
        {--email= : the login email}
        {--name=Admin : display name}
        {--password= : the password (prefer the ADMIN_PASSWORD env var)}';

    protected $description = 'Create or reset the /admin web-console super-admin';

    public function handle(): int
    {
        // getenv(), not env(): these are one-shot PROCESS variables the installer passes in for this
        // single invocation, not application configuration. env() is also banned in app/ for a good
        // reason — production runs `config:cache`, after which it stops reading anything (see
        // SecurityHardeningTest::test_no_application_code_reads_env_directly) — and a config entry
        // would be the wrong home for a value that must never be baked into a cache file.
        $email = (string) ($this->option('email') ?: (getenv('ADMIN_EMAIL') ?: ''));
        $password = (string) ($this->option('password') ?: (getenv('ADMIN_PASSWORD') ?: ''));

        if ($email === '') {
            $email = (string) $this->ask('Admin email');
        }
        if ($password === '') {
            $password = (string) $this->secret('Admin password');
        }

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email'], 'password' => ['required', 'string', 'min:12']],
            ['password.min' => 'The admin password must be at least 12 characters — this login opens the whole install.'],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // Idempotent so the installer can be re-run, and so it doubles as a password reset.
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => (string) $this->option('name'), 'password' => $password],
        );

        $this->info(($user->wasRecentlyCreated ? '✅ Admin created: ' : '🔑 Password reset for: ').$email);

        return self::SUCCESS;
    }
}
