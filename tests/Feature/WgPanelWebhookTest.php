<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\DeleteWgPanelWebhookJob;
use App\Jobs\HandleWgPanelEventJob;
use App\Jobs\RegisterWgPanelWebhookJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Panels\WgPanel\RequestSigner;
use App\Panels\WgPanel\WebhookSignature;
use App\Services\WgPanelWebhooks;
use App\Support\NoticeAction;
use App\Support\NoticeLedger;
use App\Support\TelegramSender;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use ReflectionMethod;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * WGPanel's webhook: the route that receives it (signature, replay window, event-id dedupe, mapping to the
 * service, one message per reminder across the poller and the webhook) and the registration with the panel
 * (success, a key without the `webhooks` permission, an older panel).
 */
class WgPanelWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    private const KEY_ID = 'wgk_hook';

    private const KEY_SECRET = 'sec-hook';

    private Nutgram $bot;

    private Tenant $tenant;

    private Panel $panel;

    private BotUser $user;

    private Account $account;

    /** @var list<array{method:string,path:string,body:string,ts:string,sig:string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);

        $this->tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '123456:TEST', 'bot_username' => 'testbot', 'branding' => ['admin_ids' => [9001]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'wgpanel', 'name' => 'WG', 'base_url' => 'https://wg.test',
            'username' => self::KEY_ID, 'password' => self::KEY_SECRET, 'status' => 'active', 'audience' => 'all',
            'meta' => ['wg_v3' => true, 'wg_webhook_status' => 'ok', 'wg_webhook' => [
                'id' => (string) Str::uuid(), 'secret' => Crypt::encryptString(self::SECRET), 'url' => 'x', 'at' => now()->toIso8601String(),
            ]],
        ]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        $this->account = $this->makeAccount();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── the route ───────────────────────────────────────────────────────

    public function test_a_validly_signed_quota_event_tells_the_customer_once_with_what_is_left(): void
    {
        $res = $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_000_000_000]));

        $res->assertOk()->assertJson(['ok' => true]);
        $msgs = $this->sent();
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('۸۰٪', $msgs[0]['text']);
        $this->assertStringContainsString('2 گیگ باقی مانده', $msgs[0]['text']);
        $this->assertContains("svcrenew:{$this->account->id}", array_map(fn ($d) => (string) NoticeAction::target($d), $msgs[0]['buttons']));
        $this->assertSame([80], $this->account->fresh()->meta['traffic_alerts']);
    }

    public function test_a_bad_stale_or_missing_signature_is_refused_and_nothing_is_sent(): void
    {
        $body = json_encode($this->event('account.quota_exhausted'));

        $this->postRaw($body, WebhookSignature::sign('whsec_wrong', time(), $body))->assertStatus(401);
        $this->postRaw($body, WebhookSignature::sign(self::SECRET, time() - 400, $body))->assertStatus(401);   // stale
        $this->postRaw($body, WebhookSignature::sign(self::SECRET, time() + 400, $body))->assertStatus(401);   // from the future
        $this->postRaw($body, null)->assertStatus(401);
        $this->postRaw($body.' ', WebhookSignature::sign(self::SECRET, time(), $body))->assertStatus(401);     // body altered

        $this->assertSame([], $this->sent());
        $this->assertArrayNotHasKey('traffic_alerts', (array) $this->account->fresh()->meta);
    }

    public function test_an_unknown_panel_or_one_with_no_secret_answers_the_same_401(): void
    {
        $body = json_encode($this->event('account.quota_exhausted'));
        $sig = WebhookSignature::sign(self::SECRET, time(), $body);

        $this->call('POST', '/webhooks/wgpanel/99999', [], [], [], $this->headers($sig), $body)->assertStatus(401);

        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();
        $this->call('POST', "/webhooks/wgpanel/{$this->panel->id}", [], [], [], $this->headers($sig), $body)->assertStatus(401);
    }

    public function test_a_redelivered_event_is_answered_ok_and_does_nothing_again(): void
    {
        $event = $this->event('account.quota_exhausted');

        $this->deliver($event)->assertOk();
        // The panel retries (its first answer was slow): same id, a fresh signature.
        $this->deliver($event)->assertOk()->assertJson(['duplicate' => true]);

        $this->assertCount(1, $this->sent());
    }

    public function test_the_service_is_found_by_external_ref_then_by_account_id(): void
    {
        // A ref naming the order wins…
        $other = $this->makeAccount(['external_id' => (string) Str::uuid()]);
        $this->deliver($this->event('account.quota_exhausted', [], accountId: (string) Str::uuid(), ref: "tg:4242:{$other->order_id}"))->assertOk();
        $this->assertSame([80, 95, 100], $other->fresh()->meta['traffic_alerts'] ?? null, 'found through the order id in external_ref');
        $this->assertArrayNotHasKey('traffic_alerts', (array) $this->account->fresh()->meta);

        // …a ref that is not ours falls back to the panel's own account id…
        $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_100_000_000], accountId: $this->account->external_id, ref: 'something-else'))->assertOk();
        $this->assertSame([80], $this->account->fresh()->meta['traffic_alerts']);

        // …and an account that is nobody's here is ignored with a 2xx, so the panel stops retrying.
        $this->deliver($this->event('account.quota_exhausted', [], accountId: (string) Str::uuid(), ref: 'tg:1:99999'))->assertOk();
        $this->assertCount(2, $this->sent());
    }

    public function test_a_ref_with_somebody_elses_telegram_id_is_not_trusted(): void
    {
        $this->deliver($this->event('account.quota_exhausted', [], accountId: (string) Str::uuid(), ref: "tg:777:{$this->account->order_id}"))->assertOk();

        $this->assertSame([], $this->sent(), 'the order is this customer\'s, the ref says another');
    }

    public function test_events_that_are_not_about_a_customer_are_acknowledged_and_ignored(): void
    {
        foreach (['ping', 'account.created', 'account.deleted', 'reseller.credit_low'] as $type) {
            $this->deliver($this->event($type))->assertOk();
        }

        $this->assertSame([], $this->sent());
    }

    // ── one reminder, however many senders ──────────────────────────────

    public function test_expiring_soon_after_the_hourly_job_says_nothing_more(): void
    {
        $this->account->update(['expires_at' => now()->addDays(2)->addHours(3), 'status' => 'active']);

        $this->artisan('bot:expiry-reminders')->assertSuccessful();
        $this->assertCount(1, $this->sent());

        $this->deliver($this->event('account.expiring_soon', ['expiry_at' => $this->account->fresh()->expires_at->toIso8601String()]))->assertOk();

        $this->assertCount(1, $this->sent(), 'the poller already told this customer');
    }

    public function test_the_hourly_job_after_an_expiring_soon_webhook_says_nothing_more(): void
    {
        $this->account->update(['expires_at' => now()->addDays(2)->addHours(3), 'status' => 'active']);

        $this->deliver($this->event('account.expiring_soon', ['expiry_at' => $this->account->expires_at->toIso8601String()]))->assertOk();
        $this->assertCount(1, $this->sent());
        $this->assertSame([3], $this->account->fresh()->meta['reminders_sent'], 'recorded where the job reads it');

        $this->artisan('bot:expiry-reminders')->assertSuccessful();

        $this->assertCount(1, $this->sent());
    }

    public function test_a_quota_warning_by_webhook_is_not_repeated_by_the_sync_and_the_other_way_round(): void
    {
        $this->account->update(['data_limit_gb' => 10, 'used_traffic_bytes' => (int) (8.5 * 1073741824)]);

        $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_500_000_000]))->assertOk();
        $this->syncAlert();
        $this->assertCount(1, $this->sent(), 'the sync finds 80% already recorded');

        // The other way round, on a second service: the sync first, then the webhook.
        $second = $this->makeAccount(['data_limit_gb' => 10, 'used_traffic_bytes' => (int) (8.5 * 1073741824)]);
        $this->syncAlert($second);
        $this->assertCount(2, $this->sent());
        $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_500_000_000], accountId: $second->external_id))->assertOk();
        $this->assertCount(2, $this->sent(), 'the webhook finds 80% already recorded');
    }

    public function test_a_stale_copy_in_the_sync_loop_does_not_resend_what_the_webhook_just_sent(): void
    {
        $this->account->update(['data_limit_gb' => 10, 'used_traffic_bytes' => (int) (8.5 * 1073741824)]);
        $stale = $this->account->fresh(['tenant', 'botUser']);   // the page the sync loaded before the webhook

        $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_500_000_000]))->assertOk();
        (new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic'))->invoke(new SyncPanelAccountsJob($this->panel->id), $stale);

        $this->assertCount(1, $this->sent());
    }

    public function test_exhausted_says_so_with_a_renew_button_and_a_renewal_rearms_it(): void
    {
        $this->deliver($this->event('account.quota_exhausted', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 10_000_000_000]))->assertOk();

        $msgs = $this->sent();
        $this->assertStringContainsString('به پایان رسید', $msgs[0]['text']);
        $this->assertContains("svcrenew:{$this->account->id}", array_map(fn ($d) => (string) NoticeAction::target($d), $msgs[0]['buttons']));

        // A renewal clears the stamps (ProvisioningService does exactly this); the next period warns again.
        $this->account->update(['meta' => array_merge($this->account->fresh()->meta, ['traffic_alerts' => []])]);
        $this->deliver($this->event('account.quota_exhausted'))->assertOk();
        $this->assertCount(2, $this->sent());
    }

    public function test_a_server_that_neither_renews_nor_sells_volume_offers_a_new_service_instead(): void
    {
        // Seen in production: hundreds of customers on such a server, each offered two buttons that both refused.
        $this->panel->update(['meta' => array_merge($this->panel->meta ?? [], ['no_renew' => true, 'sell_extra_gb' => false])]);

        $this->deliver($this->event('account.quota_exhausted', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 10_000_000_000]))->assertOk();

        $msg = $this->sent()[0];
        $targets = array_map(fn ($d) => (string) NoticeAction::target($d), $msg['buttons']);
        $this->assertContains('menu:buy', $targets);
        $this->assertNotContains("svcrenew:{$this->account->id}", $targets, 'a renew button the server refuses');
        $this->assertNotContains("svctraffic:{$this->account->id}", $targets, 'an extra-volume button the server refuses');
        $this->assertStringContainsString('سرویس جدید', $msg['text']);
        $this->assertStringNotContainsString('تمدید یا حجم', $msg['text'], 'promised two ways the server does not offer');
    }

    public function test_a_server_that_only_sells_volume_offers_just_that(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta ?? [], ['no_renew' => true])]);
        $this->account->update(['data_limit_gb' => 10]);

        $this->deliver($this->event('account.quota_exhausted', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 10_000_000_000]))->assertOk();

        $msg = $this->sent()[0];
        $targets = array_map(fn ($d) => (string) NoticeAction::target($d), $msg['buttons']);
        $this->assertContains("svctraffic:{$this->account->id}", $targets);
        $this->assertNotContains("svcrenew:{$this->account->id}", $targets);
        $this->assertNotContains('menu:buy', $targets);
        $this->assertStringContainsString('حجم سرویس را افزایش دهید', $msg['text']);
    }

    public function test_the_sync_loops_notice_follows_the_same_rule(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta ?? [], ['no_renew' => true, 'sell_extra_gb' => false])]);
        $this->account->update(['data_limit_gb' => 10, 'used_traffic_bytes' => 10 * 1073741824]);

        (new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic'))
            ->invoke(new SyncPanelAccountsJob($this->panel->id), $this->account->fresh(['tenant', 'botUser', 'panel']));

        $targets = array_map(fn ($d) => (string) NoticeAction::target($d), $this->sent()[0]['buttons']);
        $this->assertContains('menu:buy', $targets);
        $this->assertNotContains("svcrenew:{$this->account->id}", $targets);
    }

    public function test_expired_is_told_once_per_expiry_and_not_while_a_grace_window_will_extend_it(): void
    {
        $at = now()->subMinutes(5)->toIso8601String();
        $this->account->update(['expires_at' => now()->subMinutes(5), 'status' => 'expired']);

        $this->deliver($this->event('account.expired', ['expiry_at' => $at]))->assertOk();
        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('منقضی شد', $this->sent()[0]['text']);

        $this->deliver($this->event('account.expired', ['expiry_at' => $at]))->assertOk();   // a second event id, same expiry
        $this->assertCount(1, $this->sent());

        $this->tenant->update(['branding' => ['admin_ids' => [], 'grace_days' => 2]]);
        $graced = $this->makeAccount(['expires_at' => now()->subMinutes(5), 'status' => 'expired']);
        $this->deliver($this->event('account.expired', ['expiry_at' => $at], accountId: $graced->external_id))->assertOk();
        $this->assertCount(1, $this->sent(), 'bot:apply-grace is about to extend it');
    }

    public function test_an_admin_suspension_is_told_and_its_enable_follows_but_the_bots_own_switch_is_quiet(): void
    {
        $reason = 'admin';
        Http::fake(function (Request $r) use (&$reason) {
            return Http::response(['id' => $this->account->external_id, 'status' => 'suspended', 'suspend_reason' => $reason,
                'peers' => [], 'data_used_bytes' => 0, 'on_hold' => false]);
        });

        $this->deliver($this->event('account.suspended'))->assertOk();
        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('غیرفعال شد', $this->sent()[0]['text']);

        $this->deliver($this->event('account.enabled'))->assertOk();
        $this->assertCount(2, $this->sent());
        $this->assertStringContainsString('دوباره فعال', $this->sent()[1]['text']);

        // The customer's own pause (reason «manual») and its resume are not news.
        $reason = 'manual';
        $this->deliver($this->event('account.suspended'))->assertOk();
        $this->deliver($this->event('account.enabled'))->assertOk();
        $this->assertCount(2, $this->sent());
    }

    // ── registration ────────────────────────────────────────────────────

    public function test_registration_stores_the_id_and_the_secret_encrypted_and_asks_for_the_bots_public_url(): void
    {
        $this->fakePanel(list: [], create: [201, ['id' => ($id = (string) Str::uuid()), 'secret' => 'whsec_abc', 'url' => 'x', 'events' => [], 'enabled' => true]]);
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();

        $status = app(WgPanelWebhooks::class)->register($this->panel->fresh());

        $this->assertSame(WgPanelWebhooks::OK, $status);
        $post = collect($this->calls)->firstWhere('method', 'POST');
        $body = json_decode($post['body'], true);
        $this->assertSame("https://bot.example.com/webhooks/wgpanel/{$this->panel->id}", $body['url']);
        $this->assertSame(WgPanelWebhooks::EVENTS, $body['events']);
        $row = $this->panel->fresh();
        $this->assertSame($id, WgPanelWebhooks::webhookId($row));
        $this->assertSame('whsec_abc', WgPanelWebhooks::secret($row));
        $this->assertStringNotContainsString('whsec_abc', json_encode($row->meta), 'never stored in the clear');
        $this->assertTrue(WgPanelWebhooks::active($row));
    }

    public function test_registering_again_does_not_add_a_second_endpoint(): void
    {
        $id = (string) Str::uuid();
        $url = "https://bot.example.com/webhooks/wgpanel/{$this->panel->id}";
        $this->fakePanel(list: [['id' => $id, 'url' => $url, 'events' => WgPanelWebhooks::EVENTS, 'enabled' => true]], rotate: ['id' => $id, 'secret' => 'whsec_new']);
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();   // nothing stored: a registration whose answer was lost

        $this->assertSame(WgPanelWebhooks::OK, app(WgPanelWebhooks::class)->register($this->panel->fresh()));

        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && $c['path'] === '/api/v1/webhooks')), 'no second create');
        $this->assertSame('whsec_new', WgPanelWebhooks::secret($this->panel->fresh()), 'its secret was rotated to get one');
    }

    public function test_a_key_without_the_webhooks_permission_keeps_polling_and_gets_a_hint(): void
    {
        $this->fakePanel(list: [403, ['error' => ['code' => 'forbidden', 'message' => 'missing permission webhooks']]]);
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();

        $status = app(WgPanelWebhooks::class)->register($this->panel->fresh());

        $this->assertSame(WgPanelWebhooks::FORBIDDEN, $status);
        $row = $this->panel->fresh();
        $this->assertFalse(WgPanelWebhooks::active($row));
        $hint = (string) WgPanelWebhooks::hint($status);
        $this->assertStringContainsString('«webhooks»', $hint);
        $this->assertStringContainsString('«کلیدهای API»', $hint);
        $this->assertStringContainsString('تلاش مجدد', $hint);
        $this->assertSame('active', $row->status, 'the panel itself keeps selling and polling');
    }

    public function test_an_older_panel_without_the_routes_is_told_to_retry_after_the_upgrade(): void
    {
        $this->fakePanel(list: [404, '404 page not found']);
        $this->panel->forceFill(['meta' => []])->save();

        $this->assertSame(WgPanelWebhooks::UNSUPPORTED, app(WgPanelWebhooks::class)->register($this->panel->fresh()));
        $this->assertStringContainsString('به‌روزرسانی', (string) WgPanelWebhooks::hint(WgPanelWebhooks::UNSUPPORTED));
    }

    public function test_no_public_https_address_means_no_registration_and_no_call(): void
    {
        config(['services.telegram.webhook_base_url' => 'http://localhost:8091']);
        Http::fake();

        $this->assertSame(WgPanelWebhooks::NO_URL, app(WgPanelWebhooks::class)->register($this->panel->fresh()));
        Http::assertNothingSent();
    }

    public function test_the_job_tells_the_seller_what_to_do_when_the_key_lacks_the_permission(): void
    {
        $this->fakePanel(list: [403, ['error' => ['code' => 'forbidden', 'message' => 'x']]]);

        RegisterWgPanelWebhookJob::dispatchSync($this->panel->id, 9001);

        $texts = array_column($this->sent(9001), 'text');
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('کلیدهای API', $texts[0]);
        $this->assertSame(["pwhgo:{$this->panel->id}", "apanel:{$this->panel->id}"], $this->sent(9001)[0]['buttons']);
    }

    public function test_a_quiet_registration_says_nothing_when_all_is_well(): void
    {
        $this->fakePanel(list: [], create: [201, ['id' => (string) Str::uuid(), 'secret' => 'whsec_q', 'events' => [], 'enabled' => true]]);

        RegisterWgPanelWebhookJob::dispatchSync($this->panel->id, 9001, quietWhenOk: true);

        $this->assertSame([], $this->sent(9001));
    }

    public function test_deleting_the_panel_takes_its_webhook_off_the_panel(): void
    {
        Bus::fake([DeleteWgPanelWebhookJob::class]);
        $id = WgPanelWebhooks::webhookId($this->panel);

        $this->panel->delete();

        Bus::assertDispatched(DeleteWgPanelWebhookJob::class);

        // …and the job signs a DELETE with the panel's own key.
        $this->fakePanel();
        (new DeleteWgPanelWebhookJob([
            'base_url' => 'https://wg.test', 'username' => self::KEY_ID, 'password' => self::KEY_SECRET, 'webhook_id' => $id, 'meta' => [],
        ]))->handle(app(WgPanelWebhooks::class));
        $this->assertSame(['DELETE', "/api/v1/webhooks/{$id}"], [$this->calls[0]['method'], $this->calls[0]['path']]);
    }

    public function test_a_panel_with_no_webhook_dispatches_nothing_on_delete(): void
    {
        Bus::fake([DeleteWgPanelWebhookJob::class]);
        $this->panel->forceFill(['meta' => []])->save();

        $this->panel->delete();

        Bus::assertNotDispatched(DeleteWgPanelWebhookJob::class);
    }

    // ── the seller's screens ────────────────────────────────────────────

    public function test_the_panel_card_offers_the_webhook_and_the_screen_registers_or_removes_it(): void
    {
        $this->tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $card = $this->tap("apanel:{$this->panel->id}");
        $this->assertStringContainsString("pwh:{$this->panel->id}", TelegramRequests::raw($this->lastRequest($card)));
        $this->assertStringContainsString('اعلان لحظه‌ای', TelegramRequests::raw($this->lastRequest($card)));

        // Registered: the screen says so and offers to take it off.
        $screen = TelegramRequests::raw($this->lastRequest($this->tap("pwh:{$this->panel->id}")));
        $this->assertStringContainsString('🟢 فعال', $screen);
        $this->assertStringContainsString("pwhask:{$this->panel->id}", $screen, 'taking it off asks first');
        $ask = TelegramRequests::raw($this->lastRequest($this->tap("pwhask:{$this->panel->id}")));
        $this->assertStringContainsString("pwhoff:{$this->panel->id}", $ask);
        $this->assertStringContainsString("pwh:{$this->panel->id}", $ask, 'and can be cancelled');

        // Not registered (a 403 earlier): the hint and a retry.
        $this->panel->forceFill(['meta' => ['wg_v3' => true, 'wg_webhook_status' => WgPanelWebhooks::FORBIDDEN]])->save();
        $screen = TelegramRequests::raw($this->lastRequest($this->tap("pwh:{$this->panel->id}")));
        $this->assertStringContainsString('کلیدهای API', $screen);
        $this->assertStringContainsString("pwhgo:{$this->panel->id}", $screen);
        $this->assertStringContainsString("apanel:{$this->panel->id}", $screen, 'a way back');

        Bus::fake([RegisterWgPanelWebhookJob::class]);
        $this->tap("pwhgo:{$this->panel->id}");
        Bus::assertDispatched(RegisterWgPanelWebhookJob::class, fn ($j) => $j->panelId === $this->panel->id && $j->requestedBy === 900 && ! $j->quietWhenOk);
    }

    public function test_only_an_admin_with_the_panels_scope_may_touch_it(): void
    {
        Bus::fake([RegisterWgPanelWebhookJob::class]);

        $this->tap("pwhgo:{$this->panel->id}");   // 900 is not an admin of this shop

        Bus::assertNotDispatched(RegisterWgPanelWebhookJob::class);
    }

    // ── the edges of the route ──────────────────────────────────────────

    public function test_during_a_secret_rotation_either_signature_counts_and_a_malformed_header_does_not(): void
    {
        $body = '{"id":"evt_1"}';
        $now = 1_800_000_000;
        $new = WebhookSignature::sign(self::SECRET, $now, $body);
        $both = WebhookSignature::sign('whsec_old', $now, $body).','.substr($new, strpos($new, 'v1='));   // t=…,v1=<old>,v1=<new>

        $this->assertTrue(WebhookSignature::valid(self::SECRET, $both, $body, $now));
        $this->assertTrue(WebhookSignature::valid(self::SECRET, $new, $body, $now + WebhookSignature::TOLERANCE_SECONDS), 'the edge of the window');
        $this->assertFalse(WebhookSignature::valid(self::SECRET, $new, $body, $now + WebhookSignature::TOLERANCE_SECONDS + 1));
        $this->assertFalse(WebhookSignature::valid(self::SECRET, str_replace("t={$now}", 't=-5', $new), $body, $now), 'not a timestamp');
        $this->assertFalse(WebhookSignature::valid(self::SECRET, substr($new, strpos($new, 'v1=')), $body, $now), 'no timestamp at all');
        $this->assertFalse(WebhookSignature::valid('', $new, $body, $now), 'no secret to check against');
    }

    public function test_a_signed_body_that_is_not_an_event_is_acknowledged_and_queues_nothing(): void
    {
        Bus::fake([HandleWgPanelEventJob::class]);

        foreach (['[]', 'null', 'not json', '{"type":"account.expired"}', '{"id":"evt_1"}', '{"id":"","type":"account.expired"}'] as $body) {
            $this->postRaw($body, WebhookSignature::sign(self::SECRET, time(), $body))->assertOk()->assertJson(['ignored' => 'not_an_event']);
        }

        Bus::assertNotDispatched(HandleWgPanelEventJob::class);
    }

    public function test_a_panel_id_that_is_not_a_number_or_not_a_wgpanel_answers_the_same_401(): void
    {
        $other = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'M', 'base_url' => 'https://m.test',
            'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all', 'meta' => $this->panel->meta,
        ]);
        $body = json_encode($this->event('account.quota_exhausted'));

        foreach (['abc', "{$this->panel->id}x", (string) $other->id] as $id) {
            $this->call('POST', "/webhooks/wgpanel/{$id}", [], [], [], $this->headers(WebhookSignature::sign(self::SECRET, time(), $body)), $body)->assertStatus(401);
        }
        $this->assertSame([], $this->sent());
    }

    public function test_an_event_that_could_not_be_queued_is_taken_again_on_the_panels_retry(): void
    {
        $event = $this->event('account.quota_exhausted');
        $real = app(Dispatcher::class);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('the queue is down'));

        $this->deliver($event)->assertStatus(500);

        $this->app->instance(Dispatcher::class, $real);
        $this->deliver($event)->assertOk()->assertJsonMissing(['duplicate' => true]);
        $this->assertCount(1, $this->sent(), 'the retry is not mistaken for a duplicate');
    }

    public function test_a_shop_that_is_not_trading_messages_nobody_and_records_nothing(): void
    {
        $this->tenant->update(['status' => 'suspended']);

        $this->deliver($this->event('account.quota_exhausted'))->assertOk();

        $this->assertSame([], $this->sent());
        $this->assertArrayNotHasKey('traffic_alerts', (array) $this->account->fresh()->meta, 'the poller still tells them once it trades again');
    }

    // ── which events say something ──────────────────────────────────────

    public function test_a_fair_use_service_hears_nothing_at_80_and_one_message_at_its_cap(): void
    {
        $this->account->update(['meta' => ['fair_use' => true]]);

        $this->deliver($this->event('account.quota_80', ['quota_bytes' => 10_000_000_000, 'used_bytes' => 8_000_000_000]))->assertOk();
        $this->assertSame([], $this->sent(), 'a fair-use cap is never named before it is reached');

        $this->deliver($this->event('account.quota_exhausted'))->assertOk();
        $this->deliver($this->event('account.quota_exhausted'))->assertOk();   // a second event id

        $msgs = $this->sent();
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('مصرف منصفانه', $msgs[0]['text']);
        $targets = array_map(fn ($d) => (string) NoticeAction::target($d), $msgs[0]['buttons']);
        $this->assertContains("svcrenew:{$this->account->id}", $targets);
        $this->assertNotContains("svctraffic:{$this->account->id}", $targets, 'no volume to buy on a fair-use plan');
    }

    public function test_no_quota_warning_on_a_service_without_a_cap_or_with_the_shops_switch_off(): void
    {
        $this->account->update(['data_limit_gb' => 0]);
        $this->deliver($this->event('account.quota_exhausted'))->assertOk();

        $this->account->update(['data_limit_gb' => 10]);
        $this->tenant->update(['switches' => ['cron_traffic' => false]]);
        $this->deliver($this->event('account.quota_exhausted'))->assertOk();

        $this->assertSame([], $this->sent());
    }

    public function test_expiring_soon_is_quiet_for_a_renewed_a_held_or_a_switched_off_service(): void
    {
        // Renewed after the panel sent it: the event's date is behind the service's.
        $this->account->update(['expires_at' => now()->addDays(32)]);
        $this->deliver($this->event('account.expiring_soon', ['expiry_at' => now()->addDays(2)->toIso8601String()]))->assertOk();

        // Still waiting for its first connection: there is no date to remind about.
        $held = $this->makeAccount(['expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30]);
        $this->deliver($this->event('account.expiring_soon', [], accountId: $held->external_id))->assertOk();

        // The shop turned expiry reminders off.
        $due = $this->makeAccount(['expires_at' => now()->addDays(2)]);
        $this->tenant->update(['switches' => ['cron_expiry' => false]]);
        $this->deliver($this->event('account.expiring_soon', ['expiry_at' => $due->expires_at->toIso8601String()], accountId: $due->external_id))->assertOk();

        $this->assertSame([], $this->sent());
    }

    public function test_expired_is_told_once_the_grace_is_spent_but_never_for_a_renewed_or_held_service(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [], 'grace_days' => 2]]);
        $at = now()->subMinutes(5)->toIso8601String();

        $spent = $this->makeAccount(['expires_at' => now()->subMinutes(5), 'status' => 'expired', 'meta' => ['grace_granted' => true]]);
        $this->deliver($this->event('account.expired', ['expiry_at' => $at], accountId: $spent->external_id))->assertOk();
        $this->assertCount(1, $this->sent(), 'the grace has run out, so now it is true');

        $renewed = $this->makeAccount(['expires_at' => now()->addDays(30)]);
        $this->deliver($this->event('account.expired', ['expiry_at' => $at], accountId: $renewed->external_id))->assertOk();
        $held = $this->makeAccount(['expires_at' => null, 'starts_on_first_use' => true]);
        $this->deliver($this->event('account.expired', [], accountId: $held->external_id))->assertOk();

        $this->assertCount(1, $this->sent());
    }

    public function test_an_event_whose_date_is_not_a_date_is_read_as_having_none(): void
    {
        $this->account->update(['expires_at' => now()->addDays(2)]);

        $this->deliver($this->event('account.expiring_soon', ['expiry_at' => 'soon']))->assertOk();

        $this->assertCount(1, $this->sent(), 'the reminder the bot would send by its own date');
    }

    public function test_a_suspension_for_expiry_or_quota_says_nothing_and_neither_does_an_enable_that_follows(): void
    {
        $reason = 'expired';
        Http::fake(function () use (&$reason) {
            return Http::response(['id' => $this->account->external_id, 'status' => 'suspended', 'suspend_reason' => $reason,
                'peers' => [], 'data_used_bytes' => 0, 'on_hold' => false]);
        });

        $this->deliver($this->event('account.suspended'))->assertOk();
        $reason = 'quota_exceeded';
        $this->deliver($this->event('account.suspended'))->assertOk();
        $this->deliver($this->event('account.enabled'))->assertOk();   // never told it was off

        $this->assertSame([], $this->sent());
    }

    public function test_the_ledger_stamps_what_was_not_refused_and_gives_way_to_a_sender_mid_send(): void
    {
        $plan = fn (string $outcome) => fn (array $sent) => ['send' => fn () => $outcome, 'record' => ['x']];

        $this->assertFalse(NoticeLedger::run($this->account, 'wg_notices', $plan('failed')));
        $this->assertArrayNotHasKey('wg_notices', (array) $this->account->fresh()->meta, 'a failed send is tried again later');

        $this->assertFalse(NoticeLedger::run($this->account, 'wg_notices', $plan('blocked')));
        $this->assertSame(['x'], $this->account->fresh()->meta['wg_notices'], 'a customer who blocked the bot is not tried every pass');

        // Another sender holds this account: this one waits a while, then gives way without deciding.
        Sleep::fake(syncWithCarbon: true);
        Carbon::setTestNow(now());
        Cache::lock('notice:'.$this->account->id, 30)->get();
        $asked = false;
        $this->assertFalse(NoticeLedger::run($this->account, 'wg_notices', function () use (&$asked) {
            $asked = true;

            return null;
        }));
        $this->assertFalse($asked);
        Carbon::setTestNow();
    }

    // ── registration, the other outcomes ────────────────────────────────

    public function test_a_known_endpoint_keeps_its_secret_and_is_put_right_if_it_was_switched_off_or_moved(): void
    {
        $id = WgPanelWebhooks::webhookId($this->panel);
        $this->fakePanel(list: [['id' => $id, 'url' => 'https://old.example.com/x', 'events' => ['account.expired'], 'enabled' => false]]);

        $this->assertSame(WgPanelWebhooks::OK, app(WgPanelWebhooks::class)->register($this->panel->fresh()));

        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => str_ends_with($c['path'], '/rotate-secret'))), 'the stored secret still signs');
        $patch = collect($this->calls)->firstWhere('method', 'PATCH');
        $this->assertSame(['url' => "https://bot.example.com/webhooks/wgpanel/{$this->panel->id}", 'events' => WgPanelWebhooks::EVENTS, 'enabled' => true],
            json_decode($patch['body'] ?? '[]', true));
        $this->assertSame(self::SECRET, WgPanelWebhooks::secret($this->panel->fresh()));
    }

    public function test_an_endpoint_already_as_it_should_be_is_left_alone(): void
    {
        $id = WgPanelWebhooks::webhookId($this->panel);
        $this->fakePanel(list: [['id' => $id, 'url' => "https://bot.example.com/webhooks/wgpanel/{$this->panel->id}",
            'events' => array_reverse(WgPanelWebhooks::EVENTS), 'enabled' => true]]);

        $this->assertSame(WgPanelWebhooks::OK, app(WgPanelWebhooks::class)->register($this->panel->fresh()));

        $this->assertSame(['GET'], array_column($this->calls, 'method'), 'one read, no write');
    }

    public function test_a_create_answered_without_a_secret_is_a_failure_not_an_endpoint_the_bot_cannot_check(): void
    {
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();
        $this->fakePanel(list: [], create: [201, ['id' => (string) Str::uuid()]]);

        $this->assertSame(WgPanelWebhooks::FAILED, app(WgPanelWebhooks::class)->register($this->panel->fresh()));
        $this->assertFalse(WgPanelWebhooks::active($this->panel->fresh()));
    }

    public function test_an_endpoint_found_by_address_whose_rotation_gave_no_secret_is_a_failure(): void
    {
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();
        $this->fakePanel(list: [['id' => (string) Str::uuid(), 'url' => "https://bot.example.com/webhooks/wgpanel/{$this->panel->id}",
            'events' => WgPanelWebhooks::EVENTS, 'enabled' => true]], rotate: []);

        $this->assertSame(WgPanelWebhooks::FAILED, app(WgPanelWebhooks::class)->register($this->panel->fresh()));
        $this->assertNull(WgPanelWebhooks::webhookId($this->panel->fresh()));
    }

    public function test_a_panel_answering_something_that_is_not_json_fails_with_the_reason_kept(): void
    {
        $this->panel->forceFill(['meta' => ['wg_v3' => true]])->save();
        Http::fake(fn () => Http::response('<html>bad gateway</html>', 200));

        $this->assertSame(WgPanelWebhooks::FAILED, app(WgPanelWebhooks::class)->register($this->panel->fresh()));
        $this->assertStringContainsString('not JSON', (string) ($this->panel->fresh()->meta['wg_webhook_error'] ?? ''));
    }

    public function test_registration_does_not_erase_what_a_sync_learned_about_the_panel_meanwhile(): void
    {
        $this->fakePanel(list: [], create: [201, ['id' => (string) Str::uuid(), 'secret' => 'whsec_n', 'events' => [], 'enabled' => true]]);
        $this->panel->forceFill(['meta' => []])->save();
        $copy = $this->panel->fresh();   // the job's copy of the row…
        Panel::find($this->panel->id)->forceFill(['meta' => ['wg_v3' => true]])->save();   // …and what a sync learned since

        $this->assertSame(WgPanelWebhooks::OK, app(WgPanelWebhooks::class)->register($copy));

        $row = $this->panel->fresh();
        $this->assertTrue($row->meta['wg_v3'] ?? false, 'still known as v3 (its subscription page depends on it)');
        $this->assertSame('whsec_n', WgPanelWebhooks::secret($row));
    }

    public function test_switching_it_off_takes_it_off_the_panel_and_forgets_it_here(): void
    {
        $this->tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        $id = WgPanelWebhooks::webhookId($this->panel);
        $this->fakePanel();

        $bot = $this->tap("pwhoff:{$this->panel->id}");

        $this->assertSame([['DELETE', "/api/v1/webhooks/{$id}"]], array_map(fn ($c) => [$c['method'], $c['path']], $this->calls));
        $row = $this->panel->fresh();
        $this->assertNull(WgPanelWebhooks::webhookId($row));
        $this->assertNull(WgPanelWebhooks::secret($row));
        $this->assertNull(WgPanelWebhooks::status($row));
        $this->assertTrue($row->meta['wg_v3'], 'the rest of the row is untouched');
        $this->assertStringContainsString('غیرفعال شد', $this->answerOf($bot));
        $this->assertStringContainsString("pwhgo:{$this->panel->id}", TelegramRequests::raw($this->lastRequest($bot)), 'and can be registered again');
    }

    public function test_a_panel_that_cannot_be_reached_keeps_its_webhook_and_the_seller_is_told(): void
    {
        $this->tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        Http::fake(fn () => Http::response(['error' => ['code' => 'internal_error', 'message' => 'x']], 500));

        $bot = $this->tap("pwhoff:{$this->panel->id}");

        $this->assertNotNull(WgPanelWebhooks::secret($this->panel->fresh()), 'still able to verify what that panel sends');
        $this->assertStringContainsString('در دسترس نبود', $this->answerOf($bot));
    }

    public function test_a_failed_registration_nobody_asked_for_goes_to_the_shops_admins(): void
    {
        $this->fakePanel(list: [404, '404 page not found']);

        RegisterWgPanelWebhookJob::dispatchSync($this->panel->id);

        $msgs = $this->sent(9001);
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('به‌روزرسانی', $msgs[0]['text']);
        $this->assertContains("pwhgo:{$this->panel->id}", $msgs[0]['buttons']);
    }

    public function test_the_seller_who_asked_is_told_it_worked_with_no_retry_button(): void
    {
        $this->fakePanel(list: [], create: [201, ['id' => (string) Str::uuid(), 'secret' => 'whsec_q', 'events' => [], 'enabled' => true]]);

        RegisterWgPanelWebhookJob::dispatchSync($this->panel->id, 9001);

        $msgs = $this->sent(9001);
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('فعال است', $msgs[0]['text']);
        $this->assertSame(["apanel:{$this->panel->id}"], $msgs[0]['buttons']);
    }

    public function test_a_shop_that_is_not_trading_registers_nothing(): void
    {
        $this->tenant->update(['status' => 'suspended']);
        Http::fake();

        RegisterWgPanelWebhookJob::dispatchSync($this->panel->id, 9001);

        Http::assertNothingSent();
        $this->assertSame([], $this->sent(9001));
    }

    public function test_removing_the_webhook_of_a_deleted_panel_is_retried_while_the_panel_is_down_and_done_once_it_is_gone(): void
    {
        $job = new DeleteWgPanelWebhookJob([
            'base_url' => 'https://wg.test', 'username' => self::KEY_ID, 'password' => self::KEY_SECRET, 'webhook_id' => (string) Str::uuid(), 'meta' => [],
        ]);
        $status = 500;
        Http::fake(function () use (&$status) {
            return Http::response(['error' => ['code' => $status === 404 ? 'webhook_not_found' : 'internal_error', 'message' => 'x']], $status);
        });

        $thrown = null;
        try {
            $job->handle(app(WgPanelWebhooks::class));
        } catch (RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'a panel that is down fails the attempt, so the queue tries again');

        $status = 404;
        $job->handle(app(WgPanelWebhooks::class));   // already gone: the end state asked for
        $this->assertTrue(true);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The text of the first callback answer the bot gave. */
    private function answerOf(Nutgram $bot): string
    {
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request']) && str_contains((string) $req['request']->getUri(), 'answerCallbackQuery')) {
                return (string) (TelegramRequests::decode($req['request'])['text'] ?? '');
            }
        }

        return '';
    }

    private function tap(string $data): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]], Update::class));

        return $bot;
    }

    /** The last request the bot made that carried text (the edited or sent screen). */
    private function lastRequest(Nutgram $bot): RequestInterface
    {
        $requests = array_values(array_filter(array_column($bot->getRequestHistory(), 'request'),
            fn ($r) => $r && (str_contains((string) $r->getUri(), 'editMessageText') || str_contains((string) $r->getUri(), 'sendMessage'))));

        return end($requests);
    }

    /**
     * An event about this test's service — or, given `$accountId`, about that service, with the ref the bot gave
     * IT (the ref is looked up first, so a default one would quietly point every event back at $this->account).
     *
     * @return array<string,mixed>
     */
    private function event(string $type, array $data = [], ?string $accountId = null, ?string $ref = null): array
    {
        if ($accountId !== null && $ref === null) {
            $about = Account::acrossTenants()->where('external_id', $accountId)->first();
            $ref = $about ? "tg:4242:{$about->order_id}" : null;
        }

        return [
            'id' => 'evt_'.Str::random(12), 'type' => $type, 'created_at' => now()->toIso8601String(), 'namespace' => 'key:x',
            'data' => array_filter([
                'account_id' => $accountId ?? $this->account->external_id, 'label' => 'ali_1',
                'external_ref' => $ref ?? ($accountId === null ? "tg:4242:{$this->account->order_id}" : null),
            ] + $data, fn ($v) => $v !== null),
        ];
    }

    private function deliver(array $event, ?string $secret = null): TestResponse
    {
        $body = json_encode($event);

        return $this->postRaw($body, WebhookSignature::sign($secret ?? self::SECRET, time(), $body));
    }

    private function postRaw(string $body, ?string $signature): TestResponse
    {
        return $this->call('POST', "/webhooks/wgpanel/{$this->panel->id}", [], [], [], $this->headers($signature), $body);
    }

    private function headers(?string $signature): array
    {
        return array_filter(['CONTENT_TYPE' => 'application/json', 'HTTP_X_JIRJIRAK_SIGNATURE' => $signature, 'HTTP_X_JIRJIRAK_EVENT' => 'x']);
    }

    private function makeAccount(array $over = []): Account
    {
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => $this->panel->id, 'order_id' => $order->id,
            'external_id' => (string) Str::uuid(), 'status' => 'active', 'expires_at' => now()->addDays(20),
            'data_limit_gb' => 10, 'used_traffic_bytes' => 0,
        ], $over));
    }

    private function syncAlert(?Account $account = null): void
    {
        (new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic'))
            ->invoke(new SyncPanelAccountsJob($this->panel->id), ($account ?? $this->account)->fresh(['tenant', 'botUser']));
    }

    /** @return list<array{text:string, buttons:list<string>}> */
    private function sent(?int $chat = null): array
    {
        $out = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            if ($chat !== null && (int) ($body['chat_id'] ?? 0) !== $chat) {
                continue;
            }
            if ($chat === null && (int) ($body['chat_id'] ?? 0) !== 4242) {
                continue;
            }
            $buttons = [];
            foreach ($body['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $b) {
                    $buttons[] = (string) ($b['callback_data'] ?? '');
                }
            }
            $out[] = ['text' => (string) ($body['text'] ?? ''), 'buttons' => $buttons];
        }

        return $out;
    }

    /**
     * A panel answering the webhook routes. `list`, `create`, `rotate` are the bodies (or [status, body]).
     * Every signature is checked the way the panel does, so a badly signed call fails the test.
     */
    private function fakePanel(array $list = [], ?array $create = null, ?array $rotate = null): void
    {
        $this->app->instance(PanelAdapterFactory::class, app(PanelAdapterFactory::class));
        Http::fake(function (Request $r) use ($list, $create, $rotate) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $ts = $r->header('X-Timestamp')[0] ?? '';
            $this->calls[] = ['method' => $r->method(), 'path' => $path, 'body' => (string) $r->body(), 'ts' => $ts, 'sig' => $r->header('X-Signature')[0] ?? ''];

            $expected = RequestSigner::signature(self::KEY_SECRET, $r->method(), $path, $ts, (string) $r->body());
            if (! hash_equals($expected, $r->header('X-Signature')[0] ?? '')) {
                return Http::response(['error' => ['code' => 'unauthorized', 'message' => 'bad signature']], 401);
            }

            if ($path === '/api/v1/webhooks' && $r->method() === 'GET') {
                // [status, body] for a refusal, else the list of hooks.
                return isset($list[0]) && is_int($list[0]) ? Http::response($list[1], $list[0]) : Http::response(['items' => $list]);
            }
            if ($path === '/api/v1/webhooks' && $r->method() === 'POST') {
                return Http::response($create[1] ?? [], $create[0] ?? 201);
            }
            if (str_ends_with($path, '/rotate-secret')) {
                return Http::response($rotate ?? [], 200);
            }
            if ($r->method() === 'DELETE') {
                return Http::response('', 204);
            }

            return Http::response([], 200);
        });
    }
}
