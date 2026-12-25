<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\CryptoRailScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Payments\Providers\NowPaymentsProvider;
use App\Payments\Providers\PlisioProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The two crypto rails, which shipped as a switch with nothing behind it.
 *
 * NowPayments reads `payment_config['nowpay']` and Cryptomus reads `payment_config['crypto']`, and
 * nothing in the bot ever wrote to either. A seller could turn a crypto rail on and had no way to
 * tell it whose account to pay into — which matters here more than it would for a card gateway,
 * because both providers fall back to a server-wide key from the environment. With CRYPTOMUS_* set
 * on the host, a shop that switched Cryptomus on took its customers' money into the server
 * operator's merchant account, with a successful checkout and nobody any the wiser.
 */
class CryptoRailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function shop(array $config = []): Tenant
    {
        $n = ++$this->n;

        return Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "b{$n}",
            'branding' => ['admin_ids' => [900]],
            'payment_config' => $config,
        ]);
    }

    private function admin(Tenant $tenant, int $telegramId = 900): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'Ad',
            'role' => $telegramId === 900 ? 'admin' : 'user',
        ]);
    }

    private function save(Tenant $tenant, BotUser $admin, string $target, string $value): Tenant
    {
        $this->onScreen(CryptoRailScreen::class, 'saveField', Nutgram::fake(), $tenant, $admin, $target, $value);

        return $tenant->fresh();
    }

    // ── Writing the keys the providers actually read ────────────────────

    public function test_a_key_lands_where_the_provider_looks_for_it(): void
    {
        $tenant = $this->shop();

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:api_key', 'ABCDEF-1234567890-GHIJKL');

        $this->assertSame('ABCDEF-1234567890-GHIJKL', $tenant->payment_config['nowpay']['api_key']);
    }

    public function test_cryptomus_has_its_own_section(): void
    {
        $tenant = $this->shop();
        $admin = $this->admin($tenant);

        $tenant = $this->save($tenant, $admin, 'crypto:cryptomus_merchant_id', 'merchant-abc-123');
        $tenant = $this->save($tenant, $admin, 'crypto:cryptomus_api_key', 'key-abc-1234567890');

        $this->assertSame('merchant-abc-123', $tenant->payment_config['crypto']['cryptomus_merchant_id']);
        $this->assertSame('key-abc-1234567890', $tenant->payment_config['crypto']['cryptomus_api_key']);
    }

    public function test_saving_one_rail_leaves_every_other_setting_alone(): void
    {
        // payment_config is one JSON column holding every rail. A write that replaced it instead of
        // merging would take out the shop's card numbers on the way past.
        $tenant = $this->shop([
            'card' => ['cards' => [['number' => '5859471111222232', 'holder' => 'ف']]],
            'nowpay' => ['ipn_secret' => 'existing-secret-value'],
        ]);

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:api_key', 'ABCDEF-1234567890');

        $this->assertSame('5859471111222232', $tenant->payment_config['card']['cards'][0]['number']);
        $this->assertSame('existing-secret-value', $tenant->payment_config['nowpay']['ipn_secret']);
    }

    public function test_a_dash_clears_a_key(): void
    {
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:api_key', '-');

        $this->assertSame('', $tenant->payment_config['nowpay']['api_key']);
    }

    public function test_a_mistyped_key_is_refused_rather_than_stored(): void
    {
        // A key too short to be one of NowPayments' own is a mis-paste. Stored, it becomes «payment
        // failed» at a customer's checkout instead of an error the seller sees while they are looking.
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:api_key', 'abc');

        $this->assertSame('ABCDEF-1234567890', $tenant->payment_config['nowpay']['api_key']);
    }

    public function test_a_rate_typed_in_persian_digits_is_a_number(): void
    {
        // Every other price field in this bot accepts «۹۰,۰۰۰», so this one has to as well.
        $tenant = $this->shop();

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:usd_irt_rate', '۹۰,۰۰۰');

        $this->assertSame('90000', $tenant->payment_config['nowpay']['usd_irt_rate']);
    }

    public function test_a_rate_in_rials_is_questioned_and_a_key_leaves_no_trace(): void
    {
        PlatformSetting::put('usd_irt_rate', '90000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $tenant = $this->shop();
        $admin = $this->admin($tenant);

        $tenant = $this->save($tenant, $admin, 'nowpay:usd_irt_rate', '900000');
        $this->assertEmpty($tenant->payment_config['nowpay']['usd_irt_rate'] ?? null);
        $tenant = $this->save($tenant, $admin, 'nowpay:usd_irt_rate', '۹۵ هزار');
        $this->assertSame(95000, (int) $tenant->payment_config['nowpay']['usd_irt_rate']);

        $this->save($tenant, $admin, 'nowpay:api_key', 'SECRET1-SECRET2-SECRET3-SECRET4');
        $log = AuditLog::where('action', 'payment_rail.updated')->get();
        $this->assertCount(2, $log);
        $this->assertStringNotContainsString('SECRET1', $log->toJson());
    }

    public function test_a_rate_that_is_not_a_number_is_refused(): void
    {
        $tenant = $this->shop(['nowpay' => ['usd_irt_rate' => '60000']]);

        $tenant = $this->save($tenant, $this->admin($tenant), 'nowpay:usd_irt_rate', 'زیاد');

        $this->assertSame('60000', $tenant->payment_config['nowpay']['usd_irt_rate']);
    }

    public function test_an_unknown_rail_or_field_writes_nothing(): void
    {
        $tenant = $this->shop();
        $admin = $this->admin($tenant);

        $this->save($tenant, $admin, 'nowpay:secret_backdoor', 'ABCDEF-1234567890');
        $this->save($tenant, $admin, 'stripe:api_key', 'ABCDEF-1234567890');

        $this->assertSame([], $tenant->fresh()->payment_config ?? []);
    }

    public function test_a_non_admin_cannot_change_where_the_money_goes(): void
    {
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);
        $stranger = $this->admin($tenant, 7777);

        $tenant = $this->save($tenant, $stranger, 'nowpay:api_key', 'ATTACKER-KEY-0987654321');

        $this->assertSame('ABCDEF-1234567890', $tenant->payment_config['nowpay']['api_key']);
    }

    // ── Sandbox ─────────────────────────────────────────────────────────

    public function test_the_sandbox_flag_moves_the_whole_provider(): void
    {
        $live = $this->shop(['nowpay' => ['api_key' => 'k']]);
        $test = $this->shop(['nowpay' => ['api_key' => 'k', 'sandbox' => true]]);

        $this->assertSame(NowPaymentsProvider::LIVE_BASE, NowPaymentsProvider::baseFor($live));
        $this->assertSame(NowPaymentsProvider::SANDBOX_BASE, NowPaymentsProvider::baseFor($test));
        $this->assertNotSame(NowPaymentsProvider::LIVE_BASE, NowPaymentsProvider::SANDBOX_BASE);
    }

    public function test_toggling_sandbox_flips_it_both_ways(): void
    {
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);
        $this->admin($tenant);

        $this->tap($tenant, 'crysandbox:nowpay');
        $this->assertTrue((bool) ($tenant->fresh()->payment_config['nowpay']['sandbox'] ?? false));

        $this->tap($tenant->fresh(), 'crysandbox:nowpay');
        $this->assertFalse((bool) ($tenant->fresh()->payment_config['nowpay']['sandbox'] ?? false));
    }

    // ── Reachable at all ────────────────────────────────────────────────

    public function test_the_settings_screen_is_reachable_from_the_payments_hub(): void
    {
        // The whole defect was a rail with nothing behind its switch. A screen that exists and is
        // wired to no button would be the same bug with more code in it.
        $tenant = $this->shop();
        $this->admin($tenant);

        // payments → «➕ افزودن» → the rail's page → its settings.
        $this->assertStringContainsString('admin:railadd', $this->tap($tenant, 'admin:payments'));
        $out = $this->tap($tenant, 'admin:railadd');
        $this->assertStringContainsString('payrail:nowpay', $out);
        $this->assertStringContainsString('payrail:crypto', $out);

        $this->assertStringContainsString('admin:nowpay', $this->tap($tenant, 'payrail:nowpay'));
        $this->assertStringContainsString('admin:crypto', $this->tap($tenant, 'payrail:crypto'));
    }

    public function test_the_screen_names_every_field_the_provider_reads(): void
    {
        $tenant = $this->shop();
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:nowpay');

        foreach (['api_key', 'ipn_secret', 'usd_irt_rate'] as $field) {
            $this->assertStringContainsString("cryset:nowpay:{$field}", $out);
        }
    }

    public function test_the_screen_says_which_market_the_automatic_rate_is_from(): void
    {
        $tenant = $this->shop();
        $this->admin($tenant);
        PlatformSetting::put('usd_irt_rate', '269600');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());

        $out = $this->tap($tenant, 'admin:nowpay');
        $this->assertStringContainsString('269,600', $out);
        $this->assertStringContainsString('نوبیتکس، والکس و بیت‌پین', $out, 'the note names where the rate is read');
        $this->assertStringNotContainsString('bonbast.com', $out);
        $this->assertStringNotContainsString('منبع نرخ', $out, 'no source line before a read has recorded one');

        PlatformSetting::put('usd_irt_rate_source', 'nobitex+bitpin');
        $this->assertStringContainsString('منبع نرخ: نوبیتکس، بیت‌پین', $this->tap($tenant, 'admin:nowpay'));

        PlatformSetting::put('usd_irt_rate_source', 'bonbast');
        $this->assertStringContainsString('منبع نرخ: بن‌بست', $this->tap($tenant, 'admin:nowpay'));
    }

    public function test_a_secret_is_masked_on_screen_rather_than_echoed(): void
    {
        // An API key echoed in full sits in a Telegram chat for ever, on every device that account
        // is signed into.
        $tenant = $this->shop(['nowpay' => ['api_key' => 'SECRET-KEY-1234567890']]);
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:nowpay');

        $this->assertStringNotContainsString('SECRET-KEY-1234567890', $out);
    }

    /**
     * THE SERVER'S KEY IS NOT A FALLBACK ANY MORE.
     *
     * Both providers used to reach for a server-wide key when the shop had none, so a seller who
     * switched Cryptomus on and configured nothing took their customers' money into the SERVER
     * operator's merchant account — successfully, and silently. The screen warned about it; a
     * warning is the wrong tool for a state that should not be reachable. Now there is no such key
     * to reach for: the shop is simply told its settings are incomplete, the invoice is refused, and
     * the rail is not offered to a customer at all.
     */
    public function test_an_unconfigured_shop_cannot_reach_the_servers_account(): void
    {
        config(['services.cryptomus.merchant_id' => 'server-merchant-id']);
        $tenant = $this->shop();
        $tenant->update(['switches' => ['payment_crypto' => true]]);
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:crypto');

        $this->assertStringNotContainsString('حساب پیش‌فرض سرور', $out);
        $this->assertStringContainsString('تنظیماتش کامل نیست', $out);
    }

    public function test_a_configured_shop_is_told_nothing_is_missing(): void
    {
        $tenant = $this->shop(['crypto' => [
            'cryptomus_merchant_id' => 'their-own-merchant', 'cryptomus_api_key' => 'their-own-key-123456',
        ]]);
        $tenant->update(['switches' => ['payment_crypto' => true]]);
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:crypto');

        $this->assertStringNotContainsString('حساب پیش‌فرض سرور', $out);
        $this->assertStringNotContainsString('تنظیماتش کامل نیست', $out);
    }

    private function tap(Tenant $tenant, string $data, int $from = 900): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    // ── «How do I know it works?» ───────────────────────────────────────

    /** One dynamic fake, because Http::fake() MERGES stubs rather than replacing them. */
    private function fakeNowPayments(?int $statusCode, ?int $balanceCode, array $balanceBody = []): void
    {
        Http::fake(function ($request) use ($statusCode, $balanceCode, $balanceBody) {
            if (str_contains($request->url(), '/status')) {
                return Http::response(['message' => 'OK'], $statusCode ?? 200);
            }

            return Http::response($balanceBody, $balanceCode ?? 200);
        });
    }

    public function test_a_working_setup_reports_working(): void
    {
        $this->fakeNowPayments(200, 200, ['currencies' => []]);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertTrue($h['ok']);
        $this->assertTrue($h['reachable']);
        $this->assertTrue($h['key']);
    }

    public function test_a_rejected_key_is_reported_as_rejected_and_not_as_unknown(): void
    {
        $this->fakeNowPayments(200, 401);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertTrue($h['reachable'], 'the service answered — only the key was refused');
        $this->assertFalse($h['key']);
    }

    public function test_an_unreachable_service_is_not_blamed_on_the_key(): void
    {
        // A firewalled server and a mistyped key both look like «payment failed» at checkout, and a
        // seller sent to re-copy a key that was fine will never find the real fault.
        $this->fakeNowPayments(503, 200);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertFalse($h['reachable']);
        $this->assertNull($h['key'], 'the key was never tested, so it must not be reported on');
    }

    public function test_a_missing_key_is_said_out_loud(): void
    {
        $this->fakeNowPayments(200, 200);
        $tenant = $this->shop(['nowpay' => []]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertTrue($h['reachable']);
        $this->assertNull($h['key']);
    }

    public function test_an_answer_that_means_nothing_is_never_rounded_up_to_success(): void
    {
        // A health check that reports an unknown answer as ✅ is worse than no health check: it is
        // the reason the seller stops running it.
        $this->fakeNowPayments(200, 500, ['message' => 'internal']);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertNull($h['key']);
    }

    public function test_the_health_check_asks_the_sandbox_when_the_shop_is_in_sandbox(): void
    {
        $this->fakeNowPayments(200, 200);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890', 'sandbox' => true]]);

        $h = app(NowPaymentsProvider::class)->health($tenant);

        $this->assertTrue($h['sandbox']);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), NowPaymentsProvider::SANDBOX_BASE));
    }

    // ── Plisio ──────────────────────────────────────────────────────────

    public function test_the_plisio_screen_is_reachable_from_the_payments_hub(): void
    {
        $tenant = $this->shop();
        $this->admin($tenant);

        $this->assertStringContainsString('payrail:plisio', $this->tap($tenant, 'admin:railadd'));
        $this->assertStringContainsString('admin:plisio', $this->tap($tenant, 'payrail:plisio'));
    }

    public function test_the_plisio_screen_names_every_field_the_provider_reads(): void
    {
        $tenant = $this->shop();
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:plisio');

        foreach (['api_key', 'usd_irt_rate', 'expire_min'] as $field) {
            $this->assertStringContainsString("cryset:plisio:{$field}", $out);
        }
    }

    public function test_the_plisio_key_lands_where_the_provider_looks_for_it(): void
    {
        $tenant = $this->shop();

        $tenant = $this->save($tenant, $this->admin($tenant), 'plisio:api_key', 'plisio-secret-key-1234567890');

        $this->assertSame('plisio-secret-key-1234567890', $tenant->payment_config['plisio']['api_key']);
    }

    public function test_the_plisio_key_is_masked_on_screen_rather_than_echoed(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'PLISIO-SECRET-1234567890']]);
        $this->admin($tenant);

        $this->assertStringNotContainsString('PLISIO-SECRET-1234567890', $this->tap($tenant, 'admin:plisio'));
    }

    public function test_plisio_offers_no_sandbox_because_it_has_none(): void
    {
        // A «حالت تست» button on a provider with one mode would be a control that cannot do
        // anything — the exact shape of bug this screen was rewritten to stop producing.
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:plisio');

        $this->assertStringNotContainsString('crysandbox:plisio', $out);
        $this->assertStringContainsString('crytest:plisio', $out, 'but the health check must still be offered');
    }

    public function test_the_sandbox_toggle_refuses_a_rail_that_has_no_sandbox(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->admin($tenant);

        $this->tap($tenant, 'crysandbox:plisio');

        $this->assertArrayNotHasKey('sandbox', $tenant->fresh()->payment_config['plisio']);
    }

    public function test_an_invoice_expiry_outside_what_plisio_accepts_is_refused(): void
    {
        $tenant = $this->shop(['plisio' => ['expire_min' => '60']]);
        $admin = $this->admin($tenant);

        $this->assertSame('60', $this->save($tenant, $admin, 'plisio:expire_min', '2')->payment_config['plisio']['expire_min']);
        $this->assertSame('60', $this->save($tenant, $admin, 'plisio:expire_min', '99999')->payment_config['plisio']['expire_min']);
        // …and a short number is still a number: the «too short for a key» guard must not eat it.
        $this->assertSame('45', $this->save($tenant, $admin, 'plisio:expire_min', '۴۵')->payment_config['plisio']['expire_min']);
    }

    public function test_no_plisio_key_is_a_shop_that_is_simply_not_configured(): void
    {
        // This rail deliberately has NO server-wide fallback, so the «paying into the server's
        // account» warning must never appear for it — there is no such account to pay into.
        $tenant = $this->shop();
        $tenant->update(['switches' => ['payment_plisio' => true]]);
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:plisio');

        $this->assertStringNotContainsString('حساب پیش‌فرض سرور', $out);
        $this->assertStringContainsString('تنظیماتش کامل نیست', $out);
    }

    public function test_a_plisio_key_plisio_rejects_is_reported_as_the_key_and_not_the_network(): void
    {
        // The two halves fail differently and the seller has to know which: a firewalled server and
        // a mistyped key both present as «payment failed» at checkout and have nothing to do with
        // each other.
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);

        $this->fakePlisio(401, ['status' => 'error', 'data' => ['message' => 'Invalid key']]);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertTrue($h['reachable'], 'the service answered — it was the key that did not');
        $this->assertFalse($h['key']);
    }

    /** One dynamic fake: /shops answers the key question, /currencies the enabled-coins one. */
    private function fakePlisio(int $shopsStatus, array $shopsBody, ?array $currencies = null): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), '/currencies/')
            ? Http::response(['status' => 'success', 'data' => $currencies ?? [['cid' => 'BTC', 'hidden' => 0]]])
            : Http::response($shopsBody, $shopsStatus));
    }

    public function test_a_working_plisio_setup_reports_working(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->fakePlisio(200, ['status' => 'success', 'data' => ['name' => 'Mrsmoge']]);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertTrue($h['ok']);
        $this->assertTrue($h['key']);
        // The shop's own name, so a seller with two Plisio shops can see which one this bot pays into.
        $this->assertStringContainsString('Mrsmoge', $h['message']);
        // Plisio has one mode, so the health report must not carry a Live/Sandbox line to be wrong about.
        $this->assertArrayNotHasKey('sandbox', $h);
    }

    public function test_a_401_from_plisio_means_the_key_is_wrong_not_that_the_server_is_offline(): void
    {
        // The bug this replaced. The reachability probe used to be `/currencies/{fiat}` WITHOUT a
        // key — documented as a guest call, and answered 401 by the live API — so it failed always.
        // Every correctly-configured shop was told «Plisio پاسخ نداد», and the key was never tested.
        // An HTTP reply of any status is proof the server got there and back.
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->fakePlisio(401, ['status' => 'error', 'data' => ['message' => 'Unauthorized']]);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertTrue($h['reachable'], 'a 401 is Plisio answering, not Plisio being unreachable');
        $this->assertFalse($h['key']);
        $this->assertFalse($h['ok']);
    }

    public function test_a_valid_key_with_no_coins_enabled_is_not_reported_as_ready(): void
    {
        // A shop that enabled no cryptocurrency in its Plisio panel has a perfectly valid key and a
        // checkout that fails for every customer: Plisio picks the coin from the shop's own list.
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->fakePlisio(200, ['status' => 'success', 'data' => ['name' => 'Mrsmoge']], currencies: []);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertTrue($h['key'], 'the key itself is fine, and saying otherwise sends the seller to the wrong screen');
        $this->assertStringContainsString('فعال نیست', $h['message']);
    }

    public function test_a_coin_the_shop_switched_off_is_not_counted_as_available(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);
        $this->fakePlisio(200, ['status' => 'success', 'data' => ['name' => 'S']], currencies: [
            ['cid' => 'BTC', 'hidden' => 1],
            ['cid' => 'ETH', 'hidden' => 1],
        ]);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertStringContainsString('فعال نیست', $h['message']);
    }

    public function test_the_plisio_health_check_reports_an_unclear_answer_as_unclear(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]);

        $this->fakePlisio(500, ['status' => 'error', 'data' => ['message' => 'internal']]);

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertNull($h['key']);
    }
}
