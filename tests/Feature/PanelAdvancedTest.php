<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\CheckPanelHealthJob;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ConfigDelivery;
use App\Support\InboundMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A panel's advanced switches — who may buy from it, how its configs are delivered, whether one
 * customer is built on every inbound, and what «تست اتصال» answers with.
 *
 * These are all set-once-and-forget, which is exactly why they are worth pinning: nobody looks at them
 * again, so a switch that stops working is discovered by a customer. Two carry invariants the UI cannot
 * express on its own — delivery must never end up with both halves off (the customer would pay and
 * receive nothing) and «one user on every node» must not be set on a panel that refuses it.
 */
class PanelAdvancedTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p'.$this->shops.'-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    // ── delivery: the customer must receive SOMETHING ────────────────────

    public function test_the_last_delivery_method_cannot_be_switched_off(): void
    {
        // With both off, a customer pays and receives nothing at all — no subscription link and no
        // configs — and the bot has no other way to hand over what they bought. The UI cannot express
        // «you may turn this one off only if the other is on», so the handler has to refuse.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelsub:{$panel->id}");
        $this->assertFalse((bool) $panel->fresh()->meta['send_sub'], 'the first one goes off fine');

        $body = $this->tap($tenant, "panelcfg:{$panel->id}");

        $this->assertStringContainsString('حداقل یکی', $body);
        $this->assertTrue((bool) $panel->fresh()->meta['send_config'], 'the last one stays on');
    }

    public function test_toggling_writes_both_flags_so_the_panel_is_a_clear_override(): void
    {
        // The tenant has a delivery_mode default; a panel that recorded only the flag it changed would
        // silently follow the tenant on the other one, so changing the shop default later would move a
        // panel the admin had already decided about.
        $tenant = $this->shop(['delivery_mode' => 'both']);
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelsub:{$panel->id}");

        $meta = $panel->fresh()->meta;
        $this->assertArrayHasKey('send_sub', $meta);
        $this->assertArrayHasKey('send_config', $meta, 'the untouched half is written too');
    }

    public function test_the_flags_the_admin_sets_are_what_delivery_actually_reads(): void
    {
        // The end of the chain: ConfigDelivery decides what a customer is sent, off the panel this
        // account was built on. Asserted through it rather than off the row.
        $tenant = $this->shop(['delivery_mode' => 'both']);
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelcfg:{$panel->id}");

        $this->assertSame('sublink', ConfigDelivery::mode($this->account($panel)), 'configs are off for this panel');
    }

    public function test_a_panel_with_no_override_follows_the_shops_delivery_mode(): void
    {
        // The per-panel flags are an override; without them the shop's own setting decides, which is
        // why toggling has to write both halves rather than leaving one to be inherited later.
        $tenant = $this->shop(['delivery_mode' => 'sublink']);

        $this->assertSame('sublink', ConfigDelivery::mode($this->account($this->panel($tenant))));
    }

    /** A provisioned service on a panel, which is what ConfigDelivery reads the flags off. */
    private function account(Panel $panel): Account
    {
        $customer = BotUser::create([
            'tenant_id' => $panel->tenant_id, 'telegram_id' => random_int(6000, 9000), 'first_name' => 'C',
        ]);
        $order = Order::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0,
        ]);
    }

    // ── one customer on every inbound ───────────────────────────────────

    public function test_fan_out_cannot_be_turned_on_for_a_panel_that_refuses_it(): void
    {
        // The button is hidden for these panels, but callback_data can be sent directly — and the flag
        // reaches ProvisioningService, which would then promise coverage the panel rejects outright
        // (x-ui علیرضا refuses the same client on a second inbound).
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['type' => 'alireza', 'token' => null]);

        $body = $this->tap($tenant, "panelallib:{$panel->id}");

        $this->assertStringContainsString('پشتیبانی نمی‌کند', $body);
        $this->assertArrayNotHasKey('all_inbounds', $panel->fresh()->meta ?? []);
    }

    /**
     * The boolean became a three-way choice, because «one» and «all of them» were never the answer a
     * seller meant — see InboundMode. `panelallib:` now opens the picker rather than flipping a flag,
     * so the button still on somebody's phone lands somewhere sensible.
     */
    public function test_the_location_mode_is_picked_from_three_on_a_panel_that_supports_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['type' => 'marzban']);

        $body = $this->tap($tenant, "panelallib:{$panel->id}");
        $this->assertStringContainsString('panelallibset:'.$panel->id.':plan', $body, 'all three are offered');
        $this->assertStringContainsString('panelallibset:'.$panel->id.':all', $body);
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()), 'opening it chooses nothing');

        $this->tap($tenant, "panelallibset:{$panel->id}:plan");
        $this->assertSame(InboundMode::PLAN, InboundMode::of($panel->fresh()));
        // `all_inbounds` is kept in agreement — it is what the adapters read to fan out at all.
        $this->assertTrue((bool) $panel->fresh()->meta['all_inbounds']);

        $this->tap($tenant, "panelallibset:{$panel->id}:one");
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
        $this->assertFalse((bool) $panel->fresh()->meta['all_inbounds']);

        $this->tap($tenant, "panelallibset:{$panel->id}:nonsense");
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()), 'a value not in the table is refused');
    }

    // ── who may buy from this panel ─────────────────────────────────────

    public function test_the_audience_cycles_through_all_three_and_back(): void
    {
        // A three-way switch on one button. Landing anywhere outside the three would make the panel
        // invisible to everybody, since the buy screens filter on an explicit list.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['audience' => 'all']);

        foreach (['reseller', 'customer', 'all'] as $expected) {
            $this->tap($tenant, "panelaud:{$panel->id}");
            $this->assertSame($expected, $panel->fresh()->audience);
        }
    }

    public function test_a_reseller_only_panel_is_hidden_from_a_retail_customer(): void
    {
        // The switch has to reach the storefront, or it is decoration.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['audience' => 'all']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $this->tap($tenant, "panelaud:{$panel->id}");   // → reseller
        $this->assertSame('reseller', $panel->fresh()->audience);

        $body = $this->tap($tenant, 'menu:buy', from: (int) $customer->telegram_id);
        $this->assertStringNotContainsString("buyp:{$panel->id}", $body);
    }

    /**
     * Put a value outside the audience enum on the row.
     *
     * sqlite has no enum and simply stores it. A strict MySQL refuses it outright, and the only
     * off-list value a MySQL row can actually hold is the empty string a NON-strict write leaves
     * behind for an invalid enum value — so that is what is simulated there, for this one write.
     */
    private function storeUnknownAudience(Panel $panel): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $panel->update(['audience' => 'partners']);

            return;
        }

        $mode = (string) DB::selectOne('select @@session.sql_mode as m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        try {
            $panel->update(['audience' => 'partners']);   // stored as '' by a non-strict MySQL
        } finally {
            DB::statement('SET SESSION sql_mode = '.DB::getPdo()->quote($mode));
        }
    }

    public function test_an_unknown_audience_value_recovers_to_all_rather_than_sticking(): void
    {
        // A row hand-edited in the database, or a value from an older release, must not leave the
        // switch stuck on something no filter matches.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->storeUnknownAudience($panel);
        $this->assertNotContains($panel->fresh()->audience, ['all', 'reseller', 'customer'], 'the row really holds an unknown value');

        $this->tap($tenant, "panelaud:{$panel->id}");

        $this->assertSame('all', $panel->fresh()->audience);
    }

    // ── «تست اتصال» ─────────────────────────────────────────────────────

    public function test_a_fresh_reading_is_answered_from_the_row_without_a_job(): void
    {
        // Probing inline held the webhook for up to the adapter's 15-second timeout — long enough for
        // Telegram to expire the callback and re-deliver the update, so a healthy panel could show a
        // spinner and then an error, twice.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, [
            'health' => ['reachable' => true, 'latencyMs' => 42],
            'last_health_at' => now()->subMinute(),
        ]);

        $body = $this->tap($tenant, "paneltest:{$panel->id}");

        $this->assertStringContainsString('42', $body, 'the stored latency is the answer');
        Queue::assertNotPushed(CheckPanelHealthJob::class);
    }

    public function test_an_unreachable_reading_reports_the_error_it_recorded(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, [
            'health' => ['reachable' => false, 'error' => 'connection refused'],
            'last_health_at' => now()->subMinute(),
        ]);

        $body = $this->tap($tenant, "paneltest:{$panel->id}");

        $this->assertStringContainsString('connection refused', $body);
    }

    public function test_a_stale_reading_starts_a_check_instead_of_answering_from_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, [
            'health' => ['reachable' => true, 'latencyMs' => 42],
            'last_health_at' => now()->subHour(),
        ]);

        $body = $this->tap($tenant, "paneltest:{$panel->id}");

        $this->assertStringContainsString('بررسی', $body, 'the admin is told to look again shortly');
        Queue::assertPushed(CheckPanelHealthJob::class);
    }

    public function test_rediscovery_is_a_job_too(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "paneldisc:{$panel->id}");

        Queue::assertPushed(SyncPanelNodesJob::class);
    }

    // ── editing credentials in place ────────────────────────────────────

    public function test_a_login_panels_password_can_be_replaced_without_rebuilding_it(): void
    {
        // Rotating a panel password is routine; rebuilding the panel to do it would orphan every
        // location and every service record hanging off it.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['password' => 'old']);

        $this->tap($tenant, "peset:pass:{$panel->id}");
        $this->type($tenant, 'brand-new-secret');

        $this->assertSame('brand-new-secret', $panel->fresh()->password);
    }

    public function test_the_name_is_trimmed_to_what_fits_a_button(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "peset:name:{$panel->id}");
        $this->type($tenant, str_repeat('ط', 200));

        $this->assertLessThanOrEqual(60, mb_strlen($panel->fresh()->name));
    }

    public function test_an_unknown_field_from_a_stale_button_is_refused(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['name' => 'KEEP']);

        $this->tap($tenant, "peset:audience:{$panel->id}");
        $this->type($tenant, 'reseller');

        $this->assertSame('KEEP', $panel->fresh()->name);
        $this->assertSame('all', $panel->fresh()->audience, 'and it did not reach the column either');
    }

    // ── «🌐 پروکسی»: the panel's own route out ──────────────────────────

    private const PROXY = 'socks5h://user1:p4ssw0rd@93.184.216.34:1080';

    public function test_a_proxy_is_set_in_one_typed_step_and_its_credentials_are_never_shown_back(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->assertStringNotContainsString("panelproxyclear:{$panel->id}", $this->tap($tenant, "apaneladv:{$panel->id}"), 'nothing to remove yet');

        $this->tap($tenant, "peset:proxy:{$panel->id}");
        $reply = $this->type($tenant, '  '.self::PROXY.' ');

        $this->assertSame(self::PROXY, $panel->fresh()->meta['proxy']);
        $this->assertStringNotContainsString('p4ssw0rd', $reply);
        $this->assertStringNotContainsString('user1', $reply);

        $screen = $this->tap($tenant, "apaneladv:{$panel->id}");
        $this->assertStringContainsString('93.184.216.34:1080', $screen, 'where it goes is shown');
        $this->assertStringNotContainsString('p4ssw0rd', $screen);
        $this->assertStringNotContainsString('user1', $screen);
        $this->assertStringContainsString("panelproxyclear:{$panel->id}", $screen);

        $audit = AuditLog::where('tenant_id', $tenant->id)->where('action', 'panel.proxy_set')->sole();
        $this->assertSame($panel->id, (int) $audit->subject_id);
        $this->assertStringNotContainsString('p4ssw0rd', json_encode($audit->changes));
    }

    public function test_an_invalid_or_private_proxy_is_refused_and_asked_again(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['meta' => ['proxy' => self::PROXY]]);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->sole();

        $this->tap($tenant, "peset:proxy:{$panel->id}");

        foreach (['not a proxy', 'ftp://93.184.216.34:21', 'socks5://93.184.216.34', 'socks5://127.0.0.1:1080', 'http://10.0.0.7:3128', 'socks5://169.254.169.254:80'] as $bad) {
            $this->type($tenant, $bad);
            $this->assertSame(self::PROXY, $panel->fresh()->meta['proxy'], "{$bad} must not be stored");
            $this->assertSame("pefield:proxy:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null, "{$bad}: the step stays armed");
        }

        $this->type($tenant, 'http://93.184.216.34:3128');
        $this->assertSame('http://93.184.216.34:3128', $panel->fresh()->meta['proxy'], 'the right answer still lands');
    }

    public function test_the_proxy_is_removed_and_the_removal_is_audited(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['meta' => ['proxy' => self::PROXY, 'verify_tls' => false]]);

        $this->tap($tenant, "panelproxyclear:{$panel->id}");

        $meta = $panel->fresh()->meta;
        $this->assertArrayNotHasKey('proxy', $meta);
        $this->assertFalse($meta['verify_tls'], 'the other settings stay');
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'panel.proxy_removed')->where('subject_id', $panel->id)->exists());
    }

    public function test_another_shops_panel_proxy_can_be_neither_set_nor_removed(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs, ['meta' => ['proxy' => self::PROXY]]);
        $untouched = $this->panel($theirs);

        $this->tap($mine, "panelproxyclear:{$panel->id}");
        $this->tap($mine, "peset:proxy:{$untouched->id}");
        // And the write itself, armed by hand as a stale or crafted step would be.
        $admin = BotUser::where('tenant_id', $mine->id)->where('telegram_id', self::ADMIN)->sole();
        $admin->update(['meta' => ['awaiting' => "pefield:proxy:{$untouched->id}"]]);
        $this->type($mine, 'socks5://93.184.216.34:1080');

        $this->assertSame(self::PROXY, $panel->fresh()->meta['proxy']);
        $this->assertArrayNotHasKey('proxy', $untouched->fresh()->meta ?? []);
        $this->assertSame(0, AuditLog::where('action', 'like', 'panel.proxy%')->count());
    }

    // ── isolation and access ────────────────────────────────────────────

    public function test_another_shops_panel_keeps_all_of_its_switches(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs, ['audience' => 'all']);

        foreach (['panelaud', 'panelallib', 'panelverify', 'panelsub', 'panelcfg'] as $action) {
            $this->tap($mine, "{$action}:{$panel->id}");
        }

        $fresh = $panel->fresh();
        $this->assertSame('all', $fresh->audience);
        $this->assertSame([], $fresh->meta ?? [], 'nothing was written at all');
    }

    public function test_a_stranger_reaches_none_of_the_switches(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['audience' => 'all']);

        $this->tap($tenant, "panelaud:{$panel->id}", from: 4242);
        $this->tap($tenant, "panelallib:{$panel->id}", from: 4242);

        $this->assertSame('all', $panel->fresh()->audience);
    }

    public function test_a_panel_that_has_been_deleted_says_so_on_every_switch(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $id = $panel->id;
        $panel->delete();

        foreach (['panelaud', 'panelallib', 'panelverify', 'panelsub', 'paneltest', 'apaneladv'] as $action) {
            $this->assertStringContainsString(
                'پیدا نشد',
                $this->tap($tenant, "{$action}:{$id}"),
                "{$action} should report a missing panel rather than drawing an empty screen",
            );
        }
    }
}
