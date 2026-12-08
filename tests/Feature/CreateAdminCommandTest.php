<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `bot:create-admin` mints the /admin super-admin.
 *
 * It exists because Filament 5 dropped `make:filament-user`, which left the installer with
 * no supported way to create the first operator — the alternative being a password piped through
 * `tinker`, visible in `ps` and left in shell history for the credential that opens the admin panel.
 */
class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_admin_who_can_sign_in(): void
    {
        $this->artisan('bot:create-admin', ['--email' => 'ops@example.com', '--password' => 'a-long-enough-secret'])
            ->assertSuccessful();

        $user = User::where('email', 'ops@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('a-long-enough-secret', $user->password), 'the password is usable and hashed');
        $this->assertNotSame('a-long-enough-secret', $user->password, 'and never stored in the clear');
    }

    /** Re-running the installer must not fail, and doubles as a password reset. */
    public function test_running_it_again_resets_the_password_instead_of_failing(): void
    {
        $this->artisan('bot:create-admin', ['--email' => 'ops@example.com', '--password' => 'first-password-here'])
            ->assertSuccessful();
        $this->artisan('bot:create-admin', ['--email' => 'ops@example.com', '--password' => 'second-password-here'])
            ->assertSuccessful();

        $this->assertSame(1, User::where('email', 'ops@example.com')->count());
        $this->assertTrue(Hash::check('second-password-here', User::where('email', 'ops@example.com')->value('password')));
    }

    /**
     * Every User row is a super-admin with full access to every tenant's money, so a weak
     * password here is not a matter of taste. Refused rather than warned about.
     */
    public function test_it_refuses_a_password_too_short_to_be_worth_having(): void
    {
        $this->artisan('bot:create-admin', ['--email' => 'ops@example.com', '--password' => 'short'])
            ->assertFailed();

        $this->assertSame(0, User::count(), 'nothing was created');
    }

    public function test_it_refuses_an_invalid_email(): void
    {
        $this->artisan('bot:create-admin', ['--email' => 'not-an-email', '--password' => 'a-long-enough-secret'])
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    /**
     * The installer passes the password as a process environment variable precisely so it stays off
     * the command line, so that path has to work.
     */
    public function test_it_reads_the_credentials_from_the_environment(): void
    {
        putenv('ADMIN_EMAIL=env@example.com');
        putenv('ADMIN_PASSWORD=from-the-environment');

        try {
            $this->artisan('bot:create-admin')->assertSuccessful();
        } finally {
            putenv('ADMIN_EMAIL');
            putenv('ADMIN_PASSWORD');
        }

        $this->assertTrue(Hash::check('from-the-environment', User::where('email', 'env@example.com')->value('password')));
    }
}
