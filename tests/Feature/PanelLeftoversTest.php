<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\ServiceScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelLeftover;
use App\Models\Tenant;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelLeftovers;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\RefusingDeletes;
use Tests\Support\RefusingDeletesFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🧹 مانده روی پنل» — a service the bot deleted while its panel kept it.
 *
 * Seen in production: a shop whose PasarGuard admin had no `users.delete` permission lost track of
 * users every night. The purge gave up after a day, dropped its row and left the user on the panel
 * with nothing but an ERROR line in a log the seller never sees.
 */
class PanelLeftoversTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 920;

    private const PERMISSION = 'PasarGuard deleteAccount failed (HTTP 403): Permission denied: users.delete. This is a PERMISSION on the panel admin';

    private ?Nutgram $sender = null;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        RefusingDeletes::$refusal = null;
        RefusingDeletes::$asked = [];
        $this->app->instance(PanelAdapterFactory::class, new RefusingDeletesFactory);
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── recording ────────────────────────────────────────────────────────

    public function test_the_purge_writes_down_what_the_panel_kept_and_tells_the_owner_once(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        RefusingDeletes::refuse(self::PERMISSION, 403);
        $first = $this->givingUp($tenant, $panel, 'u-first', 'سرویس علی');
        $second = $this->givingUp($tenant, $panel, 'u-second', 'سرویس رضا');

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($first->id), 'the bot\'s row still goes — that part is unchanged');
        $this->assertNull(Account::find($second->id));
        $rows = PanelLeftover::acrossTenants()->where('panel_id', $panel->id)->orderBy('external_id')->get();
        $this->assertSame(['u-first', 'u-second'], $rows->pluck('external_id')->all());
        $this->assertSame(['purge', 'purge'], $rows->pluck('source')->all());
        $this->assertSame('سرویس علی', $rows->first()->label);
        $this->assertSame($tenant->id, $rows->first()->tenant_id);

        $sent = $this->sent();
        $this->assertSame(1, substr_count($sent, 'سرویس مانده روی پنل'), 'one notice for the night, not one per service');
        $this->assertStringContainsString('users.delete', $sent, 'the notice names the permission to grant');
        $this->assertStringContainsString("notice:plo:{$panel->id}", $sent);
    }

    public function test_a_switched_off_notice_still_keeps_the_record(): void
    {
        [$tenant, $panel] = $this->shopWithPanel(['notify_panel_leftovers' => false]);
        RefusingDeletes::refuse(self::PERMISSION, 403);
        $this->givingUp($tenant, $panel, 'u-1');

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertSame(1, PanelLeftovers::count($panel));
        $this->assertStringNotContainsString('سرویس مانده روی پنل', $this->sent());
    }

    public function test_a_refusal_that_means_already_gone_is_not_a_leftover(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $account = $this->account($tenant, $panel, 'u-gone');

        PanelLeftovers::remember($account, 'customer', new PanelRequestFailed('deleteAccount failed (HTTP 404)', 404));
        PanelLeftovers::remember($account, 'customer', new \RuntimeException('3x-ui delClient failed: client not found'));

        $this->assertSame(0, PanelLeftovers::count($panel));
    }

    public function test_an_adopted_service_is_never_a_leftover(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $account = $this->account($tenant, $panel, 'u-adopted', meta: ['imported' => true]);

        PanelLeftovers::remember($account, 'customer', new PanelRequestFailed(self::PERMISSION, 403));

        $this->assertSame(0, PanelLeftovers::count($panel), 'the bot never owned it; staying on the panel is by design');
    }

    public function test_a_customer_delete_the_panel_refuses_is_recorded(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        RefusingDeletes::refuse(self::PERMISSION, 403);
        $account = $this->account($tenant, $panel, 'u-customer');

        $remove = new ReflectionMethod(ServiceScreen::class, 'remove');
        $remove->invoke(app(ServiceScreen::class), $account, 77, 'customer deleted it');

        $this->assertNull(Account::find($account->id));
        $row = PanelLeftover::acrossTenants()->where('panel_id', $panel->id)->first();
        $this->assertNotNull($row, 'the customer\'s own delete left a user on the panel with no record');
        $this->assertSame('customer', $row->source);
    }

    public function test_the_same_user_refused_twice_is_one_row(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $account = $this->account($tenant, $panel, 'u-twice');

        PanelLeftovers::remember($account, 'purge', new PanelRequestFailed(self::PERMISSION, 403));
        PanelLeftovers::remember($account, 'customer', new PanelRequestFailed(self::PERMISSION, 403));

        $this->assertSame(1, PanelLeftovers::count($panel));
        $this->assertSame(2, PanelLeftover::acrossTenants()->first()->attempts);
    }

    // ── the screen ───────────────────────────────────────────────────────

    public function test_the_panel_card_shows_the_list_only_while_it_has_rows(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $this->assertStringNotContainsString("plo:{$panel->id}", $this->tap($tenant, "apanel:{$panel->id}"));

        $this->leftover($panel, 'u-1', 'سرویس یک');
        $card = $this->tap($tenant, "apanel:{$panel->id}");
        $this->assertStringContainsString("plo:{$panel->id}", $card);
        $this->assertStringContainsString('مانده روی پنل (۱)', $card);
    }

    public function test_the_list_names_each_service_and_the_fix(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $row = $this->leftover($panel, 'u-1', 'سرویس یک');

        $out = $this->tap($tenant, "plo:{$panel->id}");

        $this->assertStringContainsString('سرویس یک', $out);
        $this->assertStringContainsString("plor:{$row->id}", $out);
        $this->assertStringContainsString("plofask:{$row->id}", $out);
        $this->assertStringContainsString('users.delete', $out);
        $this->assertStringContainsString("apanel:{$panel->id}", $out, 'no way back to the panel');
    }

    public function test_a_retry_clears_the_row_once_the_panel_accepts(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $row = $this->leftover($panel, 'u-1');

        RefusingDeletes::refuse(self::PERMISSION, 403);
        $this->tap($tenant, "plor:{$row->id}");
        $this->assertSame(2, $row->fresh()->attempts, 'a refusal is counted');

        RefusingDeletes::$refusal = null;
        $this->tap($tenant, "plor:{$row->id}");
        $this->assertNull($row->fresh());
        $this->assertContains('u-1', RefusingDeletes::$asked);
    }

    public function test_dismiss_asks_first_then_removes_only_the_record(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $row = $this->leftover($panel, 'u-1', 'سرویس یک');

        $confirm = $this->tap($tenant, "plofask:{$row->id}");
        $this->assertNotNull($row->fresh(), 'the first tap only asks');
        $this->assertStringContainsString("plof:{$row->id}", $confirm);

        $this->tap($tenant, "plof:{$row->id}");
        $this->assertNull($row->fresh());
        $this->assertSame([], RefusingDeletes::$asked, 'dismissing must not touch the panel');
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'panel_leftover.dismissed')->exists());
    }

    public function test_another_shops_leftover_cannot_be_reached_by_id(): void
    {
        [$mine] = $this->shopWithPanel();
        [, $theirPanel] = $this->shopWithPanel();
        $theirs = $this->leftover($theirPanel, 'u-theirs');

        $this->tap($mine, "plof:{$theirs->id}");
        $this->tap($mine, "plor:{$theirs->id}");
        $this->tap($mine, "plo:{$theirPanel->id}");

        $this->assertNotNull($theirs->fresh());
        $this->assertSame([], RefusingDeletes::$asked);
    }

    public function test_an_admin_without_the_panels_scope_is_refused(): void
    {
        [$tenant, $panel] = $this->shopWithPanel([], ['admin_scopes' => [(string) self::ADMIN => ['support']]]);
        $row = $this->leftover($panel, 'u-1');

        $this->tap($tenant, "plof:{$row->id}");
        $this->tap($tenant, "plor:{$row->id}");

        $this->assertNotNull($row->fresh());
        $this->assertSame([], RefusingDeletes::$asked);
    }

    public function test_retry_all_reports_back_to_the_admin_who_asked(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $this->leftover($panel, 'u-1');
        $this->leftover($panel, 'u-2');

        $this->tap($tenant, "plora:{$panel->id}");   // sync queue: the job runs inline

        $this->assertSame(0, PanelLeftovers::count($panel));
        $this->assertStringContainsString('۲ سرویس از پنل حذف شد', $this->sent());
    }

    // ── the nightly pass ─────────────────────────────────────────────────

    public function test_the_nightly_pass_empties_the_list_once_the_permission_is_fixed(): void
    {
        [, $panel] = $this->shopWithPanel();
        foreach (['u-1', 'u-2', 'u-3'] as $id) {
            $this->leftover($panel, $id);
        }

        $this->artisan('bot:panel-leftovers')->assertSuccessful();

        $this->assertSame(0, PanelLeftovers::count($panel));
        $this->assertSame([], array_diff(['u-1', 'u-2', 'u-3'], RefusingDeletes::$asked));
    }

    public function test_the_nightly_pass_stops_asking_a_panel_that_keeps_refusing(): void
    {
        [, $panel] = $this->shopWithPanel();
        foreach (range(1, 6) as $i) {
            $this->leftover($panel, "u-{$i}");
        }
        RefusingDeletes::refuse(self::PERMISSION, 403);

        $this->artisan('bot:panel-leftovers')->assertSuccessful();

        $this->assertCount(PanelLeftovers::STOP_AFTER_FAILURES, RefusingDeletes::$asked, 'kept hammering a panel that refuses everything');
        $this->assertSame(6, PanelLeftovers::count($panel));
    }

    public function test_the_nightly_pass_skips_a_suspended_shop(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $this->leftover($panel, 'u-1');
        $tenant->update(['status' => 'suspended']);

        $this->artisan('bot:panel-leftovers')->assertSuccessful();

        $this->assertSame([], RefusingDeletes::$asked);
    }

    public function test_the_hint_matches_the_refusal(): void
    {
        $this->assertStringContainsString('users.delete', PanelLeftovers::hint(self::PERMISSION));
        $this->assertStringContainsString('سهمیه', PanelLeftovers::hint('PasarGuard extend failed (HTTP 403): Admin is limited — write actions blocked'));
        $this->assertStringContainsString('اطلاعات ورود', PanelLeftovers::hint('deleteAccount failed (HTTP 401): Could not validate credentials'));
        $this->assertStringContainsString('در دسترس نبود', PanelLeftovers::hint('cURL error 28: Connection timed out after 8006 milliseconds'));
        $this->assertStringContainsString('قبول نکرد', PanelLeftovers::hint(null));
    }

    public function test_a_retry_never_deletes_a_name_a_live_service_holds_again(): void
    {
        [$tenant, $panel] = $this->shopWithPanel();
        $row = $this->leftover($panel, 'u-reused');
        $this->account($tenant, $panel, 'u-reused', expiredDaysAgo: -20);   // bought since, live

        $this->tap($tenant, "plor:{$row->id}");

        $this->assertNull($row->fresh(), 'the stray was the live service all along');
        $this->assertSame([], RefusingDeletes::$asked, 'a paying customer was deleted from the panel');
    }

    public function test_the_old_half_of_a_move_is_recorded_when_the_panel_keeps_it(): void
    {
        [, $panel] = $this->shopWithPanel();

        PanelLeftovers::rememberOn($panel, 'u-moved', 'سرویس جابه‌جا', 'move', new PanelRequestFailed(self::PERMISSION, 403));

        $row = PanelLeftover::acrossTenants()->where('panel_id', $panel->id)->first();
        $this->assertSame(['u-moved', 'move'], [$row?->external_id, $row?->source]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0: Tenant, 1: Panel} */
    private function shopWithPanel(array $switches = [], array $branding = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "left{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:L{$n}", 'bot_username' => "leftbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => "پنل {$n}",
            'base_url' => "https://panel{$n}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel];
    }

    private function account(Tenant $tenant, Panel $panel, string $externalId, ?string $label = null, array $meta = [], int $expiredDaysAgo = 30): Account
    {
        $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 5000 + $tenant->id], ['first_name' => 'C']);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => $externalId, 'status' => 'expired', 'expires_at' => now()->subDays($expiredDaysAgo),
            'used_traffic_bytes' => 0, 'data_limit_gb' => 10,
            'meta' => array_merge($label !== null ? ['label' => $label] : [], $meta),
        ]);
    }

    /** An expired account whose panel has already refused twice for over a day: this purge gives up on it. */
    private function givingUp(Tenant $tenant, Panel $panel, string $externalId, ?string $label = null): Account
    {
        return $this->account($tenant, $panel, $externalId, $label, [
            'panel_delete_attempts' => Account::PANEL_DELETE_ATTEMPTS - 1,
            'panel_delete_failing_since' => now()->subDays(2)->toIso8601String(),
        ]);
    }

    private function leftover(Panel $panel, string $externalId, ?string $label = null): PanelLeftover
    {
        return PanelLeftover::acrossTenants()->create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'external_id' => $externalId,
            'label' => $label, 'source' => 'purge', 'reason' => self::PERMISSION, 'attempts' => 1, 'last_tried_at' => now(),
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        return self::decode($bot);
    }

    /** What went out through the background sender (admin notices). */
    private function sent(): string
    {
        return self::decode($this->sender);
    }

    private static function decode(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }
}
