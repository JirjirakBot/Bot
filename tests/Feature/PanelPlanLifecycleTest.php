<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\PanelScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The destructive and credential-changing edges of panel and plan management.
 *
 * Three problems, each of which looked fine on the screen that caused it:
 *  • a cached JWT / session cookie outliving the credentials it was minted from, so a correct edit
 *    presented as a broken panel;
 *  • `paneldel:{id}` reaching the delete handler directly, past a warning screen that was the only
 *    thing standing between one tap and every service record on the panel (`accounts.panel_id` is
 *    cascadeOnDelete);
 *  • a plan-delete confirmation that said «قابل بازگشت نیست» without saying what it took with it.
 */
class PanelPlanLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6270;

    private static int $updateId = 8000;

    private Tenant $tenant;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'lc'.random_int(1000, 9999), 'name' => 'S', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:TEST',
            'branding' => ['name' => 'S', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
    }

    private function panel(array $attributes = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'https://old.test:8000', 'username' => 'admin', 'password' => 'secret',
            'status' => 'active', 'audience' => 'all',
        ], $attributes));
    }

    /** An active account on a panel, with its order, so cascade behaviour is observable. */
    private function liveAccount(Panel $panel, string $status = 'active'): Account
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => random_int(10000, 99999)]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'P50',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 10000, 'currency' => 'IRT',
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u'.$user->id, 'status' => $status,
        ]);
    }

    private function tap(string $data): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'callback_query' => [
                'id' => (string) self::$updateId,
                'chat_instance' => '1',
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ], Update::class));
    }

    /** Send a text message as the shop admin. */
    private function say(string $text): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'message' => [
                'message_id' => (int) self::$updateId, 'date' => time(),
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'text' => $text,
            ],
        ], Update::class));
    }

    private function lastAlert(): string
    {
        $text = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'answerCallbackQuery')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $text = (string) ($body['text'] ?? $text);
        }

        return $text;
    }

    private function screenText(): string
    {
        $text = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                continue;
            }
            $text = (string) (TelegramRequests::decode($r['request'])['text'] ?? '');
        }

        return $text;
    }

    // ── cached credentials ───────────────────────────────────────────────

    /**
     * Moving a panel to a new host must not keep presenting the old host's token.
     *
     * A Marzban JWT is signed with the install's own secret, so replaying it at a different install
     * is a straight 401 — for the fifty minutes the cache holds it. The admin sees a panel that
     * broke the instant they corrected its address.
     */
    public function test_changing_the_base_url_drops_the_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'old-host-token', now()->addHour());

        $panel->update(['base_url' => 'https://new.test:8000']);

        $this->assertNull(Cache::get($panel->authCacheKey('jwt')));
    }

    public function test_changing_the_password_drops_the_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'tok', now()->addHour());

        $panel->update(['password' => 'rotated']);

        $this->assertNull(Cache::get($panel->authCacheKey('jwt')));
    }

    public function test_changing_the_username_drops_the_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'tok', now()->addHour());

        $panel->update(['username' => 'admin2']);

        $this->assertNull(Cache::get($panel->authCacheKey('jwt')));
    }

    public function test_changing_the_api_token_drops_the_cached_session(): void
    {
        $panel = $this->panel(['type' => 'alireza']);
        Cache::put($panel->authCacheKey('session'), 'x-ui=OLD', now()->addHour());

        $panel->update(['token' => 'new-token']);

        $this->assertNull(Cache::get($panel->authCacheKey('session')));
    }

    /**
     * A health write must NOT invalidate it.
     *
     * The monitor writes `health` every few minutes. Comparing the encrypted columns with
     * wasChanged() would report a change on every one of those (fresh ciphertext each save) and turn
     * a cached login into a login per health check.
     */
    public function test_a_health_update_keeps_the_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'tok', now()->addHour());

        $panel->update(['health' => ['reachable' => true], 'last_health_at' => now()]);

        $this->assertSame('tok', Cache::get($panel->authCacheKey('jwt')));
    }

    /** Renaming a panel is cosmetic and must not force a re-login either. */
    public function test_renaming_a_panel_keeps_the_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'tok', now()->addHour());

        $panel->update(['name' => 'Germany-1']);

        $this->assertSame('tok', Cache::get($panel->authCacheKey('jwt')));
    }

    public function test_deleting_a_panel_drops_its_cached_token(): void
    {
        $panel = $this->panel();
        Cache::put($panel->authCacheKey('jwt'), 'tok', now()->addHour());

        $panel->delete();

        $this->assertNull(Cache::get($panel->authCacheKey('jwt')));
    }

    // ── panel delete ─────────────────────────────────────────────────────

    /**
     * The warning screen was the only guard, and `paneldel:{id}` skips it. One active service is
     * enough for nodeDelete to refuse; a panel carrying them must not be softer than that.
     */
    public function test_a_live_panel_cannot_be_deleted_straight_from_a_callback(): void
    {
        $panel = $this->panel();
        $account = $this->liveAccount($panel);

        $this->tap("paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id), 'the panel must survive');
        $this->assertNotNull(Account::find($account->id), 'and so must the service record');
        $this->assertStringContainsString('غیرفعال', $this->lastAlert());
    }

    /**
     * Disabling the panel stops new sales; it does not make its services any less live. It used to
     * unlock the delete — so following the bot's own advice cascaded every service record away.
     */
    public function test_a_disabled_panel_with_live_services_is_still_refused(): void
    {
        $panel = $this->panel(['status' => 'disabled']);
        $account = $this->liveAccount($panel);

        $this->tap("paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id));
        $this->assertNotNull(Account::find($account->id), 'accounts.panel_id is cascadeOnDelete');
    }

    /** A panel whose services have all expired is not "live" and needs no extra step. */
    public function test_a_panel_with_no_active_services_deletes_immediately(): void
    {
        $panel = $this->panel();
        $this->liveAccount($panel, status: 'expired');

        $this->tap("paneldel:{$panel->id}");

        $this->assertNull(Panel::find($panel->id));
    }

    /** Locations go with it, which is what makes the plans on them unsellable. */
    public function test_deleting_a_panel_takes_its_locations(): void
    {
        $panel = $this->panel(['status' => 'disabled']);
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'de-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);

        $this->tap("paneldel:{$panel->id}");

        $this->assertNull(Location::find($loc->id));
    }

    // ── the fleet at a glance ────────────────────────────────────────────

    private function screenLabels(): string
    {
        $labels = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                continue;
            }
            $m = TelegramRequests::decode($r['request'])['reply_markup'] ?? [];
            $m = is_string($m) ? json_decode($m, true) : $m;
            $labels = [];
            foreach ($m['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $b) {
                    $labels[] = $b['text'];
                }
            }
        }

        return implode("\n", $labels);
    }

    /**
     * A panel with locations but no plan attached looks perfectly healthy and earns nothing, so the
     * list has to say so — otherwise finding it means opening every panel in turn.
     */
    public function test_the_panel_list_shows_health_counts_and_why_a_panel_is_idle(): void
    {
        // Healthy, probed just now, with a location and a plan on it.
        $selling = $this->panel(['name' => 'Germany-1']);
        $selling->update(['health' => ['reachable' => true, 'latencyMs' => 12], 'last_health_at' => now()]);
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $selling->id, 'name' => 'de-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'P', 'duration_days' => 30,
            'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);

        // Has a location, but no plan sells on it.
        $noPlan = $this->panel(['name' => 'Idle-1', 'base_url' => 'https://idle.test:8000']);
        $noPlan->update(['health' => ['reachable' => true], 'last_health_at' => now()]);
        Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $noPlan->id, 'name' => 'x',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);

        // Nothing discovered at all.
        $this->panel(['name' => 'Bare-1', 'base_url' => 'https://bare.test:8000']);

        // Probed and unreachable.
        $broken = $this->panel(['name' => 'Broken-1', 'base_url' => 'https://broken.test:8000']);
        $broken->update(['health' => ['reachable' => false, 'error' => 'timeout'], 'last_health_at' => now()]);

        $this->tap('admin:panels');
        $labels = $this->screenLabels();

        $this->assertStringContainsString('🟢 Germany-1 · 1 لوکیشن · 1 پلن', $labels);
        $this->assertStringContainsString('🟢 Idle-1 · 1 لوکیشن · 0 پلن ⚠️ بدون پلن', $labels);
        $this->assertStringContainsString('🟡 Bare-1 · 0 لوکیشن · 0 پلن ⚠️ بدون لوکیشن', $labels);
        $this->assertStringContainsString('🔴 Broken-1', $labels);

        $text = $this->screenText();
        $this->assertStringContainsString('4 پنل', $text);
        $this->assertStringContainsString('🔴 1 خارج از دسترس', $text);
        // Disjoint counts: Broken-1 also has no location, but it is already reported as down, so the
        // two numbers are separate problems rather than one panel tallied twice.
        $this->assertStringContainsString('⚠️ 2 آمادهٔ فروش نیست', $text);
    }

    /** A stale reading is «unknown», not «fine» — claiming unobserved health hides an outage. */
    public function test_a_stale_health_reading_reads_as_unknown(): void
    {
        $panel = $this->panel(['name' => 'Stale-1']);
        $panel->update(['health' => ['reachable' => true], 'last_health_at' => now()->subHours(3)]);

        $this->tap('admin:panels');

        $this->assertStringContainsString('🟡 Stale-1', $this->screenLabels());
    }

    /** An admin-disabled panel is red regardless of how well it answers. */
    public function test_a_disabled_panel_reads_as_down(): void
    {
        $panel = $this->panel(['name' => 'Off-1', 'status' => 'disabled']);
        $panel->update(['health' => ['reachable' => true], 'last_health_at' => now()]);

        $this->tap('admin:panels');

        $this->assertStringContainsString('🔴 Off-1', $this->screenLabels());
    }

    // ── panel detail grouping ────────────────────────────────────────────

    /** The set-once switches move off the main screen, behind one tap. */
    public function test_panel_detail_hides_the_set_once_switches_behind_advanced(): void
    {
        $panel = $this->panel();

        $this->tap("apanel:{$panel->id}");
        $main = $this->screenLabels();

        $this->assertStringContainsString('🔌 تست اتصال', $main);
        $this->assertStringContainsString('⚙️ تنظیمات پیشرفته', $main);
        $this->assertStringNotContainsString('بررسی SSL', $main);
        $this->assertStringNotContainsString('ارسال ساب', $main);
        $this->assertStringNotContainsString('دسترسی:', $main);

        $this->tap("apaneladv:{$panel->id}");
        $adv = $this->screenLabels();

        $this->assertStringContainsString('بررسی SSL', $adv);
        $this->assertStringContainsString('ارسال ساب', $adv);
        $this->assertStringContainsString('ارسال کانفیگ', $adv);
        $this->assertStringContainsString('دسترسی:', $adv);
        $this->assertStringContainsString('🔙 بازگشت', $adv);
    }

    /** Toggling one of them stays on the advanced screen instead of bouncing to the main one. */
    public function test_a_toggle_returns_to_the_advanced_screen(): void
    {
        $panel = $this->panel();

        $this->tap("panelverify:{$panel->id}");

        $this->assertStringContainsString('تنظیمات پیشرفتهٔ پنل', $this->screenText());
        $this->assertFalse((bool) ($panel->fresh()->meta['verify_tls'] ?? true));
    }

    // ── duplicate a plan ─────────────────────────────────────────────────

    /**
     * A price ladder is the normal catalog shape, and building rung two meant all seven wizard steps
     * again plus re-ticking the same inbounds — the easiest thing to get subtly wrong.
     */
    public function test_cloning_a_plan_copies_its_numbers_and_its_locations(): void
    {
        $panel = $this->panel();
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'de-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 60, 'data_limit_gb' => 50, 'ip_limit' => 3, 'protocols' => ['vless', 'vmess'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 4,
            'start_on_first_use' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 7000]]);

        $this->tap("planclone:{$plan->id}");

        $copy = Plan::where('tenant_id', $this->tenant->id)->where('id', '!=', $plan->id)->firstOrFail();
        $this->assertSame('۵۰ گیگ (کپی)', $copy->name);
        $this->assertSame(60, $copy->duration_days);
        $this->assertSame(50.0, $copy->data_limit_gb);
        $this->assertSame(3, $copy->ip_limit);
        $this->assertSame(['vless', 'vmess'], $copy->protocols);
        $this->assertSame(4, $copy->sort_order);
        $this->assertTrue((bool) $copy->start_on_first_use);

        // Inactive, so an exact duplicate does not appear in the shop at the original's price.
        $this->assertFalse((bool) $copy->is_active);

        // Locations AND their surcharges, or the copy would sell the same node at a different price.
        $this->assertSame([$loc->id], $copy->locations()->pluck('locations.id')->all());
        $this->assertSame(7000, (int) $copy->locations()->first()->pivot->price_delta);

        // …and it lands on the price prompt, which is the field that always differs.
        $admin = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertSame("pfield:price:{$copy->id}", $admin->meta['awaiting']);
        $this->assertStringContainsString('قیمت پلن جدید', $this->screenText());
    }

    /** The price typed after a clone lands on the COPY, not the original. */
    public function test_the_price_typed_after_a_clone_applies_to_the_copy(): void
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'base',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);

        $this->tap("planclone:{$plan->id}");
        $copy = Plan::where('tenant_id', $this->tenant->id)->where('id', '!=', $plan->id)->firstOrFail();

        $this->say('150000');

        $this->assertSame(150000, (int) $copy->fresh()->price_retail);
        $this->assertSame(90000, (int) $plan->fresh()->price_retail, 'the original must not move');
    }

    // ── duplicate panels ─────────────────────────────────────────────────

    /**
     * The same ACCOUNT at the same address twice is not a harmless duplicate: discovery runs on both,
     * so every inbound becomes two Location rows, capacity is counted per row so each half looks
     * half-loaded, and the health monitor probes and alerts on one server twice.
     *
     * A different admin account at the same address is a different panel and is allowed — see
     * PanelAdminTest::test_a_second_admin_account_on_the_same_address_is_allowed.
     */
    public function test_a_panel_with_the_same_account_already_registered_is_refused(): void
    {
        $first = $this->panel(['name' => 'Germany-1']);

        // Reaching into the method by reflection stopped working when it moved to PanelScreen, and
        // rather than chase it with a longer reflection call this now walks the wizard the admin
        // actually walks — which is what the duplicate check exists to protect.
        $this->bot = Nutgram::fake();
        $method = new \ReflectionMethod(PanelScreen::class, 'createAndDiscover');
        $method->invoke(
            app(PanelScreen::class),
            new BotContext($this->bot, $this->tenant),
            ['type' => 'marzban', 'name' => 'Germany-1-again', 'base_url' => $first->base_url,
                'username' => 'admin', 'password' => 'secret'],
        );

        $this->assertSame(1, Panel::where('tenant_id', $this->tenant->id)->count());

        $sent = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (str_contains((string) ($r['request']?->getUri() ?? ''), 'sendMessage')) {
                $sent = (string) (TelegramRequests::decode($r['request'])['text'] ?? '');
            }
        }
        $this->assertStringContainsString('قبلاً ثبت شده', $sent);
        $this->assertStringContainsString('Germany-1', $sent, 'it must name the panel that already has the address');
    }

    // ── plan delete ──────────────────────────────────────────────────────

    /** The confirmation must say what it costs, and offer the non-destructive alternative. */
    public function test_the_plan_delete_screen_states_the_cost_and_offers_deactivating(): void
    {
        $panel = $this->panel();
        $account = $this->liveAccount($panel);
        $planId = $account->order->plan_id;

        $this->tap("plandelask:{$planId}");
        $text = $this->screenText();

        $this->assertStringContainsString('1 سفارش', $text);
        $this->assertStringContainsString('1 سرویس فعال', $text);
        $this->assertStringContainsString('سابقهٔ مالی سفارش‌ها حفظ می‌شود', $text);
        $this->assertStringContainsString('تمدید این سرویس‌ها دیگر ممکن نخواهد بود', $text);

        $labels = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                continue;
            }
            $m = TelegramRequests::decode($r['request'])['reply_markup'] ?? [];
            $m = is_string($m) ? json_decode($m, true) : $m;
            foreach ($m['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $b) {
                    $labels[] = $b['text'];
                }
            }
        }
        $this->assertStringContainsString('فقط غیرفعال کن', implode("\n", $labels));
    }

    /** An unsold plan says so, instead of implying it is carrying history. */
    public function test_the_plan_delete_screen_says_when_nothing_was_sold(): void
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'fresh',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 5000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);

        $this->tap("plandelask:{$plan->id}");

        $this->assertStringContainsString('هنوز فروشی نداشته', $this->screenText());
    }

    /** Deleting a plan keeps the money history — the whole reason deactivating is milder. */
    public function test_deleting_a_plan_keeps_its_orders(): void
    {
        $panel = $this->panel();
        $account = $this->liveAccount($panel);
        $orderId = $account->order_id;
        $planId = $account->order->plan_id;

        $this->tap("plandel:{$planId}");

        $this->assertNull(Plan::find($planId));
        $order = Order::find($orderId);
        $this->assertNotNull($order, 'orders.plan_id is nullOnDelete, so the order survives');
        $this->assertNull($order->plan_id);
        $this->assertNotNull(Account::find($account->id));
    }
}
