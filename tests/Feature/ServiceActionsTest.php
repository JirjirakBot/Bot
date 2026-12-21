<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ServiceScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\ConfigFile;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The four buttons on a customer's own service card that change something and had no test.
 *
 * ServiceTopUpTest covers everything on that card the customer PAYS for; CommerceTest covers what
 * the crons do to a service. These four are the ones a customer taps for free, and each one writes:
 *
 *   🔄 تعویض لینک      rotates the credential on the panel and rewrites the row from the answer
 *   🔁 تمدید خودکار     flips the flag the renewal cron reads
 *   ✏️ تغییر نام        stores the label the whole bot then calls the service by
 *   ⏸ غیرفعال کردن     pushes a state change to the panel and mirrors it locally
 *
 * ── Why the rotation is the one that mattered ───────────────────────────────────────────────
 *
 * `revoke()` adopts the panel's answer as the account's new identity: `$result->externalId ?:
 * $account->external_id`. That is correct and necessary — on Hiddify the uuid IS the credential, so
 * rotating it renames the account, and an app that kept the old name would address a user that no
 * longer exists on every later call. It is also the single place in the bot where a panel's reply
 * can overwrite the key everything else is filed under, and nothing exercised it: the adapters test
 * `revokeSubscription()` and stop at the adapter boundary.
 */
class ServiceActionsTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 6101;

    private const STRANGER = 6102;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failRevoke = false;
        FakePanelAdapter::$revokeExternalId = null;
        FakePanelAdapter::$revokeSubscriptionUrl = null;
        FakePanelAdapter::$failSetEnabled = false;
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$failRevoke = false;
        FakePanelAdapter::$revokeExternalId = null;
        FakePanelAdapter::$revokeSubscriptionUrl = null;
        FakePanelAdapter::$failSetEnabled = false;
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "svcact{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SA{$n}", 'bot_username' => "sabot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::STRANGER, 'first_name' => 'Sara']);

        return $tenant;
    }

    private function service(Tenant $tenant, array $attrs = [], bool $withPanel = true, int $owner = self::CUSTOMER): Account
    {
        $panel = $withPanel ? Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.$this->shops.'-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]) : null;

        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $owner)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel?->id, 'external_id' => 'ali_6788755', 'sub_token' => 'tok'.$order->id,
            'subscription_url' => 'https://sub.test/old', 'configs' => ['vless://old@host:443'],
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ], $attrs));
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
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
        ], Update::class));

        return $this->drain($bot);
    }

    private function type(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ], Update::class));

        return $this->drain($bot);
    }

    private function drain(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── 🔄 تعویض لینک ───────────────────────────────────────────────────

    public function test_the_rotation_is_confirmed_before_anything_is_touched(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $body = $this->tap($tenant, "svcrevoke:{$account->id}");

        $this->assertStringContainsString("svcrevokeok:{$account->id}", $body, 'the confirm is a second tap');
        $this->assertStringContainsString('لو رفته', $body, 'it says what the button is for');
        $this->assertSame('https://sub.test/old', $account->fresh()->subscription_url, 'nothing moved yet');
    }

    public function test_confirming_rotates_the_link_and_replaces_the_stored_configs(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");

        $fresh = $account->fresh();
        $this->assertSame('https://sub.test/ali_6788755-new', $fresh->subscription_url);
        $this->assertSame(['vless://rotated@host:443'], $fresh->configs);
        $this->assertNotNull($fresh->last_sync_at);
        $this->assertStringContainsString('لینک قبلی دیگر کار نمی‌کند', $body);
        $this->assertStringContainsString("svclink:{$account->id}", $body, 'and the new link is one tap away');
    }

    public function test_a_rotation_sends_the_new_wireguard_file_at_once(): void
    {
        // On PasarGuard a rotation mints a new WireGuard keypair, so the .conf the customer imported
        // is dead the moment it succeeds — it must not wait behind «دریافت لینک جدید».
        $tenant = $this->shop();
        $account = $this->service($tenant);
        FakePanelAdapter::$configFiles = [new ConfigFile('Germany.conf', "[Interface]\n[Peer]\n", 'WireGuard — Germany', 'wireguard')];
        FakePanelAdapter::$revokeConfigs = ['wireguard://newkey@de.example.com:51820'];

        try {
            $body = $this->tap($tenant, "svcrevokeok:{$account->id}");
        } finally {
            FakePanelAdapter::$configFiles = [];
            FakePanelAdapter::$revokeConfigs = null;
        }

        $this->assertStringContainsString('filename="Germany.conf"', $body);
    }

    public function test_a_rotation_of_a_service_without_wireguard_does_not_ask_the_panel_for_files(): void
    {
        // The rotation already waited on the panel once; a vless service must not wait again.
        $tenant = $this->shop();
        $account = $this->service($tenant);
        FakePanelAdapter::$configFilesCalls = 0;

        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertStringNotContainsString('filename=', $body);
        $this->assertSame(0, FakePanelAdapter::$configFilesCalls);
    }

    /**
     * Hiddify: the uuid IS the credential, so rotating it renames the account.
     *
     * Keeping the old id here would leave every later call — sync, renew, delete — addressing a user
     * the panel no longer has, and the service would look alive locally while being unreachable.
     */
    public function test_a_panel_that_renames_the_account_on_rotation_has_its_new_name_adopted(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        FakePanelAdapter::$revokeExternalId = 'brand-new-uuid';

        $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertSame('brand-new-uuid', $account->fresh()->external_id);
    }

    /**
     * …and the other half of that rule: an adapter that reports nothing must not blank the id.
     *
     * `$result->externalId ?: $account->external_id` is the whole guard. Without it a panel that
     * answers with an empty string would leave the account filed under '' — unreachable, unsyncable
     * and impossible to find by hand afterwards.
     */
    public function test_an_empty_answer_leaves_the_account_filed_under_the_name_it_had(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        FakePanelAdapter::$revokeExternalId = '';

        $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertSame('ali_6788755', $account->fresh()->external_id);
    }

    public function test_a_subscription_url_the_panel_cannot_supply_keeps_the_one_we_had(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        // Some panels answer with a relative path or nothing; only an http(s) URL is usable.
        FakePanelAdapter::$revokeSubscriptionUrl = '/sub/relative-path';

        $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertSame('https://sub.test/old', $account->fresh()->subscription_url);
    }

    public function test_a_panel_that_refuses_the_rotation_says_so_and_changes_nothing(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        FakePanelAdapter::$failRevoke = true;

        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertStringContainsString('ناموفق بود', $body);
        $fresh = $account->fresh();
        $this->assertSame('https://sub.test/old', $fresh->subscription_url);
        $this->assertSame(['vless://old@host:443'], $fresh->configs, 'a failed rotation must not strip the working configs');
    }

    public function test_a_pool_sold_config_with_no_panel_cannot_be_rotated(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, withPanel: false);

        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertStringContainsString('پنل این سرویس در دسترس نیست', $body);
        $this->assertSame(['vless://old@host:443'], $account->fresh()->configs);
    }

    public function test_nobody_can_rotate_a_link_that_is_not_theirs(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrevokeok:{$account->id}", from: self::STRANGER);

        $this->assertSame('https://sub.test/old', $account->fresh()->subscription_url);
    }

    // ── 🔁 تمدید خودکار ─────────────────────────────────────────────────

    public function test_the_auto_renew_flag_turns_on_and_off_from_the_card(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $on = $this->tap($tenant, "svcauto:{$account->id}");
        $this->assertTrue((bool) $account->fresh()->meta['auto_renew']);
        $this->assertStringContainsString('روشن شد', $on);
        $this->assertStringContainsString('کیف پول', $on, 'it says where the money comes from');

        $off = $this->tap($tenant, "svcauto:{$account->id}");
        $this->assertFalse((bool) $account->fresh()->meta['auto_renew']);
        $this->assertStringContainsString('خاموش شد', $off);
    }

    public function test_toggling_auto_renew_redraws_the_card_with_the_new_state(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $body = $this->tap($tenant, "svcauto:{$account->id}");

        $this->assertStringContainsString('🔁 تمدید خودکار ✅', $body);
    }

    /** The flag rides in `meta`, so the toggle must not be a blind overwrite of that blob. */
    public function test_toggling_auto_renew_keeps_the_rest_of_the_services_meta(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['meta' => ['label' => 'لپ‌تاپ', 'imported' => true]]);

        $this->tap($tenant, "svcauto:{$account->id}");

        $meta = $account->fresh()->meta;
        $this->assertSame('لپ‌تاپ', $meta['label']);
        $this->assertTrue($meta['imported']);
        $this->assertTrue($meta['auto_renew']);
    }

    public function test_a_stranger_cannot_flip_auto_renew_on_somebody_elses_service(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcauto:{$account->id}", from: self::STRANGER);

        $this->assertFalse((bool) ($account->fresh()->meta['auto_renew'] ?? false));
    }

    // ── ✏️ تغییر نام ────────────────────────────────────────────────────

    public function test_renaming_asks_for_one_name_and_stores_what_was_typed(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $prompt = $this->tap($tenant, "svcrename:{$account->id}");
        $this->assertStringContainsString('نام دلخواه', $prompt);

        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $this->assertSame("svcname:{$account->id}", $customer->fresh()->meta['awaiting'] ?? null);

        $saved = $this->type($tenant, 'گوشی خودم');
        $this->assertSame('گوشی خودم', $account->fresh()->meta['label']);
        $this->assertStringContainsString('نام سرویس تغییر کرد', $saved);
        $this->assertStringContainsString("svc:{$account->id}", $saved, 'and it offers the way back');
    }

    public function test_the_chosen_name_is_what_the_service_list_calls_it(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrename:{$account->id}");
        $this->type($tenant, 'لپ‌تاپ کاری');

        $this->assertStringContainsString('لپ‌تاپ کاری', $this->tap($tenant, 'menu:services'));
    }

    /** A name is a button label, and a label that wraps is one nobody can read on a phone. */
    public function test_an_absurdly_long_name_is_clipped_rather_than_stored_whole(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrename:{$account->id}");
        $this->type($tenant, str_repeat('ط', 200));

        $this->assertLessThanOrEqual(41, mb_strlen((string) $account->fresh()->meta['label']));
    }

    public function test_renaming_keeps_the_panel_username_visible_on_the_card(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrename:{$account->id}");
        $this->type($tenant, 'خانه');

        // The panel username is what support asks for, so a customer's own label must not hide it.
        $card = $this->tap($tenant, "svc:{$account->id}");
        $this->assertStringContainsString('خانه', $card);
        $this->assertStringContainsString('ali_6788755', $card);
    }

    public function test_a_rename_armed_against_somebody_elses_service_writes_nothing(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        // The stranger arms the step by hand — the callback would have refused, and the typed
        // answer has to refuse too, because `awaiting` carries an id from an earlier message.
        $stranger = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::STRANGER)->first();
        $stranger->update(['meta' => ['awaiting' => "svcname:{$account->id}"]]);

        $body = $this->type($tenant, 'مال من', from: self::STRANGER);

        $this->assertArrayNotHasKey('label', $account->fresh()->meta ?? []);
        $this->assertStringContainsString('سرویس یافت نشد', $body);
    }

    /** «⏸ غیرفعال» in «⚙️ مدیریت سرویس» asks first and says the expiry keeps running; «انصراف» changes nothing. */
    public function test_managing_asks_before_pausing_and_says_the_expiry_keeps_running(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $manage = $this->tap($tenant, "svcmore:{$account->id}");
        $this->assertStringContainsString("svcpause:{$account->id}", $manage);
        $this->assertStringNotContainsString("svcstatus:{$account->id}", $manage, 'no one-tap pause');

        $ask = $this->tap($tenant, "svcpause:{$account->id}");
        $this->assertSame('active', $account->fresh()->status, 'asking pauses nothing');
        $this->assertStringContainsString('تاریخ انقضا همان می‌ماند', $ask);
        $this->assertStringContainsString("svcstatus:{$account->id}", $ask);

        $this->tap($tenant, "svcstatus:{$account->id}");
        $this->assertSame('disabled', $account->fresh()->status);
    }

    /** An old «⏸» after the shop turned pausing off, or on a paused service, asks nothing. */
    public function test_the_pause_question_is_not_asked_when_the_pause_cannot_happen(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], [ServiceScreen::PAUSE_SWITCH => false])]);

        $body = $this->tap($tenant->fresh(), "svcpause:{$account->id}");
        $this->assertStringContainsString('غیرفعال کردن سرویس در این فروشگاه امکان‌پذیر نیست', $body);
        $this->assertStringNotContainsString('تاریخ انقضا همان می‌ماند', $body);

        $tenant->update(['switches' => array_merge($tenant->fresh()->switches ?? [], [ServiceScreen::PAUSE_SWITCH => true])]);
        $expired = $this->service($tenant, ['status' => 'expired', 'expires_at' => now()->subDay()]);
        $this->assertStringNotContainsString("svcpause:{$expired->id}", $this->tap($tenant->fresh(), "svcmore:{$expired->id}"), 'nothing running to pause');
        $this->assertStringContainsString('فقط سرویس فعال را می‌شود غیرفعال کرد', $this->tap($tenant->fresh(), "svcpause:{$expired->id}"));

        $paused = $this->service($tenant, ['status' => 'disabled']);
        $body = $this->tap($tenant->fresh(), "svcpause:{$paused->id}");
        $this->assertStringNotContainsString('تاریخ انقضا همان می‌ماند', $body, 'already paused: the card, not the question');
        $this->assertStringContainsString("svcstatus:{$paused->id}", $body, 'with its «▶️ فعال‌سازی»');
    }

    public function test_another_customers_pause_and_management_are_refused(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        foreach (["svcpause:{$account->id}", "svcmore:{$account->id}"] as $data) {
            $body = $this->tap($tenant, $data, from: self::STRANGER);
            $this->assertStringNotContainsString('svcstatus:', $body, $data);
            $this->assertStringNotContainsString('svcdelask:', $body, $data);
        }
        $this->assertSame('active', $account->fresh()->status);
    }
}
