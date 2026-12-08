<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\ExpiredPurge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🗓 حذف منقضی‌ها پس از» — each shop picks how long an unrenewed service waits before bot:purge
 * removes it. It was a flat fourteen days, with only the on/off switch in the seller's hands.
 */
class ExpiredPurgeWindowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 910;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function shop(array $branding = [], array $switches = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "purge{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:P{$n}", 'bot_username' => "purgebot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function expired(Tenant $tenant, int $daysAgo): Account
    {
        $panel = Panel::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'P1'], [
            'type' => '3x-ui', 'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 77]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc'.uniqid(), 'status' => 'expired', 'expires_at' => now()->subDays($daysAgo),
            'used_traffic_bytes' => 0, 'data_limit_gb' => 10,
        ]);
    }

    // ── the sweep ────────────────────────────────────────────────────────

    public function test_each_shop_is_purged_on_its_own_window(): void
    {
        $short = $this->shop([ExpiredPurge::KEY => 3]);
        $long = $this->shop([ExpiredPurge::KEY => 30]);
        $default = $this->shop();

        $shortGone = $this->expired($short, 5);
        $shortKept = $this->expired($short, 2);
        $longKept = $this->expired($long, 20);   // past the old fourteen, inside this shop's thirty
        $longGone = $this->expired($long, 31);
        $defaultKept = $this->expired($default, 10);
        $defaultGone = $this->expired($default, 15);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($shortGone->id), 'a 3-day shop keeps a service 5 days dead');
        $this->assertNotNull(Account::find($shortKept->id));
        $this->assertNotNull(Account::find($longKept->id), 'a 30-day shop lost a service to the old 14-day rule');
        $this->assertNull(Account::find($longGone->id));
        $this->assertNotNull(Account::find($defaultKept->id));
        $this->assertNull(Account::find($defaultGone->id), 'a shop that never picked a number keeps 14 days');
    }

    public function test_the_switch_still_wins_over_the_window(): void
    {
        $off = $this->shop([ExpiredPurge::KEY => 1], ['cron_purge' => false]);
        $account = $this->expired($off, 40);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Account::find($account->id));
    }

    public function test_the_window_is_clamped_to_its_range(): void
    {
        $this->assertSame(ExpiredPurge::DEFAULT_DAYS, ExpiredPurge::days($this->shop()));
        $this->assertSame(ExpiredPurge::MIN_DAYS, ExpiredPurge::days($this->shop([ExpiredPurge::KEY => 0])));
        $this->assertSame(ExpiredPurge::MAX_DAYS, ExpiredPurge::days($this->shop([ExpiredPurge::KEY => 9999])));
        $this->assertSame(21, ExpiredPurge::days($this->shop([ExpiredPurge::KEY => 'junk']), 21), 'fallback is --account-days');
    }

    // ── the screen ───────────────────────────────────────────────────────

    public function test_the_crons_screen_shows_the_window_only_while_the_purge_is_on(): void
    {
        $on = $this->shop([ExpiredPurge::KEY => 30]);
        $screen = $this->tap($on, 'admin:crons');
        $this->assertStringContainsString('admin:purgedays', $screen);
        $this->assertStringContainsString('حذف منقضی‌ها پس از: ۳۰ روز', $screen);
        $this->assertStringContainsString('بیش از ۳۰ روز از انقضایشان', $screen, 'the description still says fourteen');

        $off = $this->shop([], ['cron_purge' => false]);
        $this->assertStringNotContainsString('admin:purgedays', $this->tap($off, 'admin:crons'));
    }

    public function test_a_quick_pick_saves_the_window(): void
    {
        $tenant = $this->shop();

        $picker = $this->tap($tenant, 'admin:purgedays');
        $this->assertStringContainsString('purgeday:7', $picker);
        $this->assertStringContainsString('✅ ۱۴', $picker, 'the current window is ticked');

        $this->tap($tenant, 'purgeday:7');

        $this->assertSame(7, ExpiredPurge::days($tenant->fresh()));
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'purge.days')->exists());
    }

    public function test_a_forged_quick_pick_out_of_range_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'purgeday:0');

        $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding);
    }

    public function test_a_typed_number_is_checked_then_saved(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'purgedayask');
        $this->assertSame('purgedays', BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);

        $this->assertStringContainsString('یک عدد بین', $this->type($tenant, '۵۰۰'));
        $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding);

        $reply = $this->type($tenant, '۴۵');
        $this->assertSame(45, ExpiredPurge::days($tenant->fresh()));
        $this->assertStringContainsString('۴۵ روز', $reply);
        $this->assertArrayNotHasKey('awaiting', BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    public function test_a_fraction_or_a_minus_sign_is_refused_not_misread(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'purgedayask');

        foreach (['۱٫۵', '1.5', '-3', 'سه', '۰'] as $typed) {
            $this->assertStringContainsString('یک عدد بین', $this->type($tenant, $typed), "«{$typed}» was taken");
            $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding, "«{$typed}» was saved");
        }

        $this->type($tenant, '365');
        $this->assertSame(365, ExpiredPurge::days($tenant->fresh()), 'the top of the range is allowed');
    }

    public function test_an_admin_without_the_settings_scope_cannot_change_the_window(): void
    {
        $tenant = $this->shop(['admin_scopes' => [(string) self::ADMIN => ['support']]]);

        $this->tap($tenant, 'purgeday:3');
        $this->tap($tenant, 'admin:purgedays');

        $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding);
    }

    public function test_a_scope_narrowed_after_the_step_was_armed_is_refused_on_the_answer(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'purgedayask');

        $branding = $tenant->fresh()->branding;
        $branding['admin_scopes'] = [(string) self::ADMIN => ['support']];
        $tenant->update(['branding' => $branding]);
        $this->type($tenant, '5');

        $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding);
    }

    public function test_a_resellers_bot_follows_its_own_window_not_its_parents(): void
    {
        $parent = $this->shop([ExpiredPurge::KEY => 60]);
        $reseller = $this->shop([ExpiredPurge::KEY => 3]);
        $reseller->update(['type' => 'reseller', 'parent_tenant_id' => $parent->id]);

        $resellerGone = $this->expired($reseller->fresh(), 5);
        $parentKept = $this->expired($parent, 5);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($resellerGone->id));
        $this->assertNotNull(Account::find($parentKept->id));
    }

    public function test_the_deletion_record_names_the_shops_window(): void
    {
        $tenant = $this->shop([ExpiredPurge::KEY => 5]);
        $this->expired($tenant, 6);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertTrue(
            AuditLog::where('tenant_id', $tenant->id)->get()->contains(fn ($l) => str_contains(json_encode($l->changes, JSON_UNESCAPED_UNICODE) ?: '', 'expired for more than 5 days')),
            'the money trail still says the default window',
        );
    }

    public function test_the_picker_offers_a_way_back_and_a_typed_number(): void
    {
        $out = $this->tap($this->shop(), 'admin:purgedays');

        $this->assertStringContainsString('purgedayask', $out);
        $this->assertStringContainsString('admin:crons', $out);
        foreach (ExpiredPurge::PRESETS as $days) {
            $this->assertStringContainsString("purgeday:{$days}", $out);
        }
    }

    public function test_cancel_on_the_typed_step_returns_to_the_crons_screen(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'purgedayask');

        $out = $this->tap($tenant, 'cancel');

        $this->assertStringContainsString('کرون‌ها', $out);
        $this->assertArrayNotHasKey(ExpiredPurge::KEY, $tenant->fresh()->branding);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function fire(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->fire($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->fire($tenant, ['message' => [
            'message_id' => random_int(2, 99999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }
}
