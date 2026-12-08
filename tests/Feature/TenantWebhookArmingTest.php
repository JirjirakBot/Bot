<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Filament\Pages\ShopSettings;
use App\Models\Tenant;
use App\Services\Provisioning\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A tenant's bot has to be connected to Telegram by whichever path saved its token.
 *
 * Three paths do — the first-install command, a reseller registering their own bot, and the
 * shop-settings page — and each must leave Telegram knowing where to deliver updates, or the bot sits
 * silent. `php artisan bot:set-webhook {slug}` is the manual cure.
 */
class TenantWebhookArmingTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');

    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── the service the paths share ───────────────────────────────

    public function test_arming_registers_the_webhook_and_reports_the_bot(): void
    {
        $this->fakeBot->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'shopbot']);
        $tenant = $this->tenant(['webhook_secret' => Str::random(40)]);

        $result = app(TenantProvisioner::class)->armTenantBot($tenant);

        $this->assertTrue($result['ok']);
        $this->assertSame('shopbot', $result['username']);
        $this->assertSame(
            "https://shop.example.com/bot/webhook/{$tenant->fresh()->webhook_secret}",
            $this->lastSetWebhookUrl(),
        );
    }

    /**
     * The panel treats the webhook secret as optional, and a blank one means the callback URL has no
     * path segment for the resolver to match — every update 404s. Arming has to mint one.
     */
    public function test_arming_generates_a_missing_webhook_secret(): void
    {
        $this->fakeBot->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'shopbot']);
        $tenant = $this->tenant(['webhook_secret' => null]);

        $result = app(TenantProvisioner::class)->armTenantBot($tenant);

        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($tenant->fresh()->webhook_secret);
        $this->assertStringContainsString($tenant->fresh()->webhook_secret, $this->lastSetWebhookUrl());
    }

    /**
     * Nothing in the panel asks for `bot_username`, but the payment callback needs it to send a buyer
     * back to the shop (`https://t.me/{bot_username}`) — blank there and a customer who has just paid
     * gets a bare status page instead of the bot. Telegram is asked for it anyway to validate the
     * token, so it costs nothing to fill in.
     */
    public function test_arming_fills_in_the_bot_username_the_payment_callback_needs(): void
    {
        $this->fakeBot->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'realbot']);
        $tenant = $this->tenant(['bot_username' => null, 'webhook_secret' => Str::random(40)]);

        app(TenantProvisioner::class)->armTenantBot($tenant);

        $this->assertSame('realbot', $tenant->fresh()->bot_username);
    }

    public function test_arming_reports_a_token_telegram_rejects_without_throwing(): void
    {
        $this->fakeBot->willReceive([], ok: false);
        $tenant = $this->tenant(['webhook_secret' => Str::random(40)]);

        $result = app(TenantProvisioner::class)->armTenantBot($tenant);

        $this->assertFalse($result['ok']);
        $this->assertNotNull($result['error']);
    }

    public function test_arming_a_tenant_with_no_token_is_reported_not_attempted(): void
    {
        $tenant = $this->tenant(['bot_token' => null]);

        $this->assertSame('no_token', app(TenantProvisioner::class)->armTenantBot($tenant)['error']);
        $this->assertNull($this->lastSetWebhookUrl());
    }

    /** With no public host there is no URL to hand Telegram, so this must say so rather than guess. */
    public function test_arming_without_a_public_base_url_is_reported(): void
    {
        config()->set('services.telegram.webhook_base_url', '');
        $tenant = $this->tenant(['webhook_secret' => Str::random(40)]);

        $this->assertSame('no_base_url', app(TenantProvisioner::class)->armTenantBot($tenant)['error']);
    }

    // ── the Filament pages ──────────────────────────────────────────────

    /**
     * Replacing the token has to disconnect the bot being replaced as well. Otherwise its webhook
     * stays pointed at the same secret and it keeps answering that shop's customers in the new bot's
     * place — the reseller own-bot flow has always handled this; the panel handled neither half.
     */
    public function test_changing_the_token_arms_the_new_bot_and_disconnects_the_old_one(): void
    {
        $tenant = $this->tenant(['bot_token' => 'old:token', 'webhook_secret' => Str::random(40)]);
        $this->fakeBot->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'newbot']);

        $page = $this->pageFor(ShopSettings::class, $tenant);
        $this->callHook($page, 'beforeSave');            // captures the outgoing token
        $tenant->forceFill(['bot_token' => 'new:token'])->save();
        $this->callHook($page, 'afterSave');

        $this->assertContains('deleteWebhook', $this->calledMethods(), 'the replaced bot is taken dark');
        $this->assertSame(
            "https://shop.example.com/bot/webhook/{$tenant->fresh()->webhook_secret}",
            $this->lastSetWebhookUrl(),
        );
    }

    /** A new secret alone still needs re-arming: Telegram is holding the old URL. */
    public function test_changing_only_the_webhook_secret_re_arms_the_same_bot(): void
    {
        $tenant = $this->tenant(['webhook_secret' => Str::random(40)]);
        $this->fakeBot->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'shopbot']);

        $page = $this->pageFor(ShopSettings::class, $tenant);
        $this->callHook($page, 'beforeSave');
        $tenant->forceFill(['webhook_secret' => $new = Str::random(40)])->save();
        $this->callHook($page, 'afterSave');

        $this->assertSame("https://shop.example.com/bot/webhook/{$new}", $this->lastSetWebhookUrl());
        $this->assertNotContains('deleteWebhook', $this->calledMethods(), 'the bot itself did not change');
    }

    /** Editing anything else must not touch Telegram on every save. */
    public function test_saving_an_unrelated_field_does_not_re_arm_the_webhook(): void
    {
        $tenant = $this->tenant(['webhook_secret' => Str::random(40)]);

        $page = $this->pageFor(ShopSettings::class, $tenant);
        $this->callHook($page, 'beforeSave');
        $tenant->forceFill(['name' => 'Renamed Store'])->save();
        $this->callHook($page, 'afterSave');

        $this->assertSame([], $this->calledMethods(), 'Telegram was left alone');
    }

    /**
     * The tunnel/public URL changes whenever it is restarted, which leaves every tenant's webhook
     * pointed at an address that no longer exists — so re-arming must not require a shell.
     *
     * Asserted against the source rather than by mounting the page and pressing the button. Mounting
     * a Filament page is expensive, and enough of them in one process ends the PHP process outright
     * ("Premature end of PHP process") partway through a full-suite run — this test passed alone and
     * took the whole suite down together with it. A test that cannot be run with the others is worth
     * less than a cheap one that can, and what the behind-the-button behaviour does is already pinned
     * by the arming tests above. Same static-analysis approach BotUiIntegrityTest uses on BotHandlers.
     */
    public function test_the_settings_page_offers_a_one_tap_re_arm(): void
    {
        $source = file_get_contents(app_path('Filament/Pages/ShopSettings.php'));

        $this->assertStringContainsString("Action::make('armWebhook')", $source, 'no re-arm button');
        $this->assertMatchesRegularExpression(
            '/armWebhook.*?armWebhookFor/s',
            $source,
            'the re-arm button must go through the shared arming path',
        );
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * A page instance holding the record, WITHOUT mounting it through Livewire.
     *
     * Livewire::test() on a Filament page boots the whole panel, and enough of those in one PHP
     * process ends the process outright — "Premature end of PHP process", which fails the entire
     * suite rather than one test, and which moved from test to test as the class grew because the
     * cost is cumulative rather than specific.
     *
     * Nothing under test needs the mount: the hooks read `$this->getRecord()` and call the shared
     * trait, so a constructed page with its record set exercises exactly the same code.
     */
    private function pageFor(string $pageClass, Tenant $tenant): object
    {
        $page = new $pageClass;
        (new ReflectionProperty($page, 'record'))->setValue($page, $tenant);

        return $page;
    }

    /** Fire one of a page's protected lifecycle hooks — the thing under test. */
    private function callHook(object $page, string $hook): void
    {
        (new ReflectionMethod($page, $hook))->invoke($page);
    }

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'type' => 'seller',
            'name' => 'Shop',
            'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token',
            'bot_username' => 'shopbot',
            'status' => 'active',
            'currency' => 'IRT',
        ], $attrs));
    }

    /** @return list<string> the Telegram methods the fake bot was asked for, in order. */
    private function calledMethods(): array
    {
        $methods = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $methods[] = (string) $r['request']->getUri()->getPath();
            }
        }

        return $methods;
    }

    /**
     * The URL of the last setWebhook call, or null if there wasn't one.
     *
     * Nutgram sends setWebhook as MULTIPART, not JSON, so the url has to be pulled out of the form
     * body rather than json_decode'd — decoding it silently yields null, which reads in a test as
     * "no webhook was set" for a call that in fact succeeded.
     */
    private function lastSetWebhookUrl(): ?string
    {
        $url = null;
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || $r['request']->getUri()->getPath() !== 'setWebhook') {
                continue;
            }
            $body = TelegramRequests::raw($r['request']);
            $url = preg_match('/name="url".*?\r\n\r\n(\S+)\r\n/s', $body, $m) ? $m[1] : null;
        }

        return $url;
    }
}
