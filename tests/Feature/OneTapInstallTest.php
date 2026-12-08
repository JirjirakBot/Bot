<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ClientApps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * One-tap install (F2).
 *
 * The copy-the-URI-and-find-the-import-screen step is where non-technical buyers give up, and it
 * turns a correctly delivered order into a support ticket. These buttons hand the subscription
 * straight to the client app.
 *
 * Two properties are load-bearing and both are asserted here rather than left to review:
 *
 *  • Every button URL must be **http(s)**. Telegram rejects any other scheme in an inline button
 *    with BUTTON_URL_INVALID — and it rejects the whole message, so a `v2box://` URL here does not
 *    degrade gracefully, it takes the entire config delivery down with it. That is why the app
 *    scheme lives behind our own endpoint.
 *  • The endpoint is keyed on `sub_token`, which is NULL on accounts provisioned before it was
 *    minted. A blank or short token must never reach the lookup and match one of those rows.
 */
class OneTapInstallTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://shop.example.com';

    /** Several tests build more than one world; slug and bot_username are unique. */
    private int $shops = 0;

    /** @return array{tenant:Tenant,account:Account} */
    private function world(array $branding = [], array $account = []): array
    {
        config(['services.telegram.webhook_base_url' => self::BASE]);

        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop'], $branding),
        ]);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'A']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $row = Account::create(array_merge([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'panel_id' => $panel->id,
            'order_id' => $order->id,
            'external_id' => 'u1o1',
            'status' => 'active',
            // `sub_token` is uniquely indexed — it is a bearer credential, not a label.
            'sub_token' => str_pad("tok{$n}", 32, 'abcdef123456'),
            'subscription_url' => 'https://panel.example.com/sub/xyz',
        ], $account));

        return ['tenant' => $tenant, 'account' => $row->fresh()];
    }

    // ── scheme building ─────────────────────────────────────────────────

    public function test_each_placeholder_form_builds_the_right_scheme_url(): void
    {
        $sub = 'https://panel.example.com/sub/xyz?a=1';

        // {enc} — the URL must be encoded, or a query string in the sub link silently truncates
        // the app's own parameters.
        $this->assertSame(
            'v2rayng://install-sub?url='.rawurlencode($sub),
            ClientApps::target('v2rayng', $sub),
        );

        // {url} — path-style schemes append it raw.
        $this->assertSame("hiddify://import/{$sub}", ClientApps::target('hiddify', $sub));
        $this->assertSame("happ://add/{$sub}", ClientApps::target('happ', $sub));

        // {b64} — Shadowrocket's form, unpadded.
        $this->assertSame('sub://'.rtrim(base64_encode($sub), '='), ClientApps::target('shadowrocket', $sub));

        // {name} — encoded, and never empty (an app showing a blank profile name is a support call).
        $this->assertStringContainsString('&name='.rawurlencode('My Service'), (string) ClientApps::target('v2box', $sub, 'My Service'));
        $this->assertStringContainsString('&name=VPN', (string) ClientApps::target('v2box', $sub));
    }

    public function test_target_refuses_an_unknown_app_or_a_non_http_link(): void
    {
        $this->assertNull(ClientApps::target('nope', 'https://a.test/sub'));
        $this->assertNull(ClientApps::target('v2box', 'vless://uuid@host:443'));
        $this->assertNull(ClientApps::target('v2box', ''));
    }

    // ── per-tenant selection ────────────────────────────────────────────

    public function test_an_unconfigured_tenant_gets_the_defaults(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->assertSame(ClientApps::DEFAULTS, ClientApps::enabled($tenant));
    }

    public function test_turning_every_app_off_is_a_real_choice_and_does_not_revive_the_defaults(): void
    {
        ['tenant' => $tenant] = $this->world(['install_apps' => []]);

        $this->assertSame([], ClientApps::enabled($tenant));
    }

    public function test_selection_ignores_keys_that_are_no_longer_in_the_registry(): void
    {
        // A tenant configured before an app was dropped from the registry must not blow up or
        // render a button for something with no scheme behind it.
        ['tenant' => $tenant] = $this->world(['install_apps' => ['v2box', 'retired-app']]);

        $this->assertSame(['v2box'], ClientApps::enabled($tenant));
    }

    // ── buttons ─────────────────────────────────────────────────────────

    public function test_every_button_url_is_https_and_never_an_app_scheme(): void
    {
        ['account' => $account] = $this->world(['install_apps' => array_keys(ClientApps::APPS)]);

        $buttons = ClientApps::buttons($account);
        $this->assertCount(count(ClientApps::APPS), $buttons);

        foreach ($buttons as $button) {
            $this->assertStringStartsWith(
                self::BASE.'/i/',
                (string) $button->url,
                'Telegram rejects the whole message for a non-http button URL.'
            );
        }
    }

    public function test_no_buttons_without_a_public_host_a_sub_token_or_a_subscription_url(): void
    {
        ['account' => $account] = $this->world();

        config(['services.telegram.webhook_base_url' => '']);
        $this->assertSame([], ClientApps::buttons($account), 'A container-local URL only opens on this machine.');

        config(['services.telegram.webhook_base_url' => self::BASE]);
        $this->assertNotSame([], ClientApps::buttons($account));

        ['account' => $noToken] = $this->world(account: ['sub_token' => null, 'external_id' => 'u2o2']);
        $this->assertSame([], ClientApps::buttons($noToken));

        ['account' => $noSub] = $this->world(account: ['subscription_url' => null, 'external_id' => 'u3o3']);
        $this->assertSame([], ClientApps::buttons($noSub));
    }

    // ── the endpoint ────────────────────────────────────────────────────

    public function test_the_endpoint_renders_the_hand_off_and_a_fallback(): void
    {
        ['account' => $account] = $this->world(['install_apps' => ['v2box']]);

        $response = $this->get("/i/v2box/{$account->sub_token}");

        $response->assertOk();
        // The hand-off itself…
        $response->assertSee('v2box://install-sub?url='.rawurlencode('https://panel.example.com/sub/xyz'), escape: false);
        // …the store link for someone who has not installed it…
        $response->assertSee(ClientApps::STORES['v2box'], escape: false);
        // …and the raw link, for a client that is not on the list at all.
        $response->assertSee('https://panel.example.com/sub/xyz', escape: false);
    }

    public function test_an_app_the_seller_turned_off_is_not_reachable_by_url(): void
    {
        ['account' => $account] = $this->world(['install_apps' => ['v2box']]);

        // Disabling an app has to remove the capability, not just hide the button — otherwise the
        // setting is decorative for anyone who kept an older link.
        $this->get("/i/hiddify/{$account->sub_token}")->assertNotFound();
    }

    public function test_an_account_with_no_subscription_url_has_nothing_to_hand_off(): void
    {
        ['account' => $account] = $this->world(
            ['install_apps' => ['v2box']],
            ['subscription_url' => null],
        );

        $this->get("/i/v2box/{$account->sub_token}")->assertNotFound();
    }

    public function test_a_blank_or_short_token_cannot_match_an_account_whose_token_is_null(): void
    {
        $this->world(['install_apps' => ['v2box']], ['sub_token' => null]);

        // Both are rejected by the route pattern before any lookup happens.
        $this->get('/i/v2box/')->assertNotFound();
        $this->get('/i/v2box/x')->assertNotFound();
        // And a well-formed token that belongs to nobody is still a 404.
        $this->get('/i/v2box/zzz999zzz999zzz999zzz999zzz999zz')->assertNotFound();
    }

    // ── admin screen ────────────────────────────────────────────────────

    public function test_the_admin_toggle_persists_both_directions(): void
    {
        ['tenant' => $tenant] = $this->world(['admin_ids' => [777], 'install_apps' => ['v2box']]);

        $this->tap($tenant, 'iapp:hiddify', 777);
        $this->assertSame(['v2box', 'hiddify'], ClientApps::enabled($tenant->fresh()));

        $this->tap($tenant->fresh(), 'iapp:v2box', 777);
        $this->assertSame(['hiddify'], ClientApps::enabled($tenant->fresh()));

        // Off to empty, and it stays empty rather than reading back as «never configured».
        $this->tap($tenant->fresh(), 'iapp:hiddify', 777);
        $fresh = $tenant->fresh();
        $this->assertSame([], ClientApps::enabled($fresh));
        $this->assertSame([], $fresh->branding['install_apps']);
    }

    public function test_a_non_admin_cannot_change_the_selection(): void
    {
        ['tenant' => $tenant] = $this->world(['admin_ids' => [777], 'install_apps' => ['v2box']]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'B']);

        $this->tap($tenant, 'iapp:hiddify', 999);

        $this->assertSame(['v2box'], ClientApps::enabled($tenant->fresh()));
    }

    private function tap(Tenant $tenant, string $data, int $telegramId): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $telegramId, 'type' => 'private'],
                    'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        return $bot;
    }
}
