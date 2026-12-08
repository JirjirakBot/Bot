<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\Exemptions;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎁 تست اضافه» under «هر سرور یک تست» — the edges of the repeat count.
 *
 * With no cap the shop's rule is one test per server, and a per-person bonus is that many REPEAT tests
 * on servers the person already tested. A repeat is a counted trial on a server an earlier counted
 * trial also used; everything here is about what does and does not count as one.
 */
class TrialBonusRepeatTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 7788992;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,user:BotUser} */
    private function world(int $max = TrialPolicy::UNLIMITED, int $window = 0): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "tbr{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TBR{$n}", 'bot_username' => "tbrbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => [
                'gb' => 1, 'days' => 1, 'hours' => 0, 'max' => $max, 'window' => $window,
            ]],
        ]);
        $panel = $this->panel($tenant, 'P');
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return compact('tenant', 'panel', 'user');
    }

    private function panel(Tenant $tenant, string $name): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => $name, 'base_url' => 'http://'.uniqid().'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE'.$panel->id,
            'external_ref' => (string) $panel->id, 'sale_enabled' => true, 'protocol' => 'vless',
        ]);

        return $panel;
    }

    private function subBot(Tenant $parent, string $slug): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);
    }

    /** Write log entries straight onto one row: [panel_id|null, days ago|null] each. */
    private function log(BotUser $user, array $entries, array $extra = []): void
    {
        $trials = array_map(fn (array $e) => [
            'panel_id' => $e[0],
            'at' => $e[1] === null ? null : now()->subDays($e[1])->toIso8601String(),
        ], $entries);
        $user->forceFill(['meta' => array_merge($user->fresh()->meta ?? [], ['trials' => $trials, 'trial_used' => true], $extra)])->save();
    }

    private function grant(BotUser $user, int $bonus): void
    {
        $user->forceFill(['meta' => array_merge($user->fresh()->meta ?? [], ['trial_bonus' => $bonus])])->save();
    }

    /** @return list<array<string,mixed>> every request the bot sent, decoded */
    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): array
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'X']);
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = TelegramRequests::decode($r['request']);
            }
        }

        return $out;
    }

    /** Every `text` the bot sent (message bodies and callback alerts). */
    private function texts(array $requests): string
    {
        return implode("\n", array_map(fn (array $r) => (string) ($r['text'] ?? ''), $requests));
    }

    /** The label of the button carrying `$callback`, or null. */
    private function buttonText(array $requests, string $callback): ?string
    {
        foreach ($requests as $r) {
            foreach ((array) ($r['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $button) {
                    if (($button['callback_data'] ?? null) === $callback) {
                        return (string) $button['text'];
                    }
                }
            }
        }

        return null;
    }

    // ── what counts as a repeat ──────────────────────────────────────────

    /** A first test on a server not tested before is never paid for out of the bonus. */
    public function test_first_tests_on_new_servers_do_not_spend_the_bonus(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $b = $this->panel($tenant, 'B');
        $this->grant($user, 1);

        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->tap($tenant, "trialpanel:{$b->id}");

        $this->assertSame(2, Order::count());
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()), 'two different servers, no repeat yet');

        $this->tap($tenant, "trialpanel:{$b->id}");
        $this->assertSame(3, Order::count(), 'the repeat is spent on a tested server');
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));

        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->assertSame(3, Order::count(), 'and the other tested server is closed again');
    }

    /** Undated legacy marks carry no server: they never block one and are never repeats. */
    public function test_legacy_marks_and_serverless_entries_are_never_repeats(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();

        // The bare legacy boolean, no log at all.
        $user->forceFill(['meta' => ['trial_used' => true, 'trial_bonus' => 1]])->save();
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id), 'a legacy mark names no server');

        // A log with serverless entries between two tests of the same server: one repeat, not three.
        $this->log($user, [[null, null], [$a->id, 3], [null, 2], [$a->id, 1], [null, null]]);
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));
    }

    /** Reducing the grant below what was already used reads as none left — never a negative. */
    public function test_a_grant_taken_back_after_use_clamps_to_zero_and_the_menu_closes_again(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->log($user, [[$a->id, 3], [$a->id, 2], [$a->id, 1]], ['trial_bonus' => 2]);
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));

        $this->tap($tenant, "ausbonusadd:{$user->id}:0", self::ADMIN);
        $this->assertSame(0, TrialPolicy::bonus($tenant, $user->fresh()));
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()), 'two repeats used, none granted: zero, not -2');

        $menu = $this->tap($tenant, 'menu:trial');
        $label = (string) $this->buttonText($menu, "trialpanel:{$a->id}");
        $this->assertStringContainsString('تست‌شده', $label, 'with no repeat left the tested server is marked closed again');
        $this->assertStringNotContainsString('تست اضافه', $this->texts($menu), 'and no «🎁 تست اضافه» line');
    }

    /**
     * «➕ N» is N more tests from now. Tests already taken past the rule — two repeats from before the
     * shop switched to «هر سرور یک تست», or a grant taken back after use — used to swallow the new
     * grant whole: the admin saw «+ ۰» and the customer was still refused.
     */
    public function test_a_grant_after_tests_past_the_rule_is_still_that_many_more(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->log($user, [[$a->id, 3], [$a->id, 2], [$a->id, 1]]);   // two repeats, no grant at all
        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));

        $this->tap($tenant, "ausbonusadd:{$user->id}:1", self::ADMIN);

        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id), 'the granted repeat is usable');

        // …and after «صفر کردن», a new «➕ ۱» is one more again — not swallowed by the used ones.
        $this->tap($tenant, "ausbonusadd:{$user->id}:0", self::ADMIN);
        $this->tap($tenant, "ausbonusadd:{$user->id}:1", self::ADMIN);
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
    }

    /** The same under a numeric cap — a cap lowered below what the customer already took. */
    public function test_a_grant_over_a_lowered_cap_is_still_that_many_more(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world(1);
        $this->log($user, [[$a->id, 3], [$a->id, 2], [$a->id, 1]]);   // three taken, cap is now one
        $this->assertSame(0, TrialPolicy::remaining($tenant, $user->fresh()));

        $this->tap($tenant, "ausbonusadd:{$user->id}:2", self::ADMIN);

        $this->assertSame(2, TrialPolicy::remaining($tenant, $user->fresh()));
        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));
    }

    /** A customer with nothing past the rule gets exactly what was tapped — no padding. */
    public function test_a_grant_with_no_shortfall_is_exactly_the_amount(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->log($user, [[$a->id, 1]]);

        $this->tap($tenant, "ausbonusadd:{$user->id}:2", self::ADMIN);

        $this->assertSame(2, TrialPolicy::bonus($tenant, $user->fresh()));
        $this->assertSame(2, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
    }

    // ── one person, one allowance, across the family ─────────────────────

    /** The grant on the seller row and the repeats taken in a reseller's bot are the same allowance. */
    public function test_grants_and_repeats_add_up_across_the_seller_and_its_sub_bots(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $seller] = $this->world();
        $subA = $this->subBot($tenant, 'tbrsuba');
        $subB = $this->subBot($tenant, 'tbrsubb');
        $inA = BotUser::create(['tenant_id' => $subA->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $inB = BotUser::create(['tenant_id' => $subB->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        // A grant written on a sub-bot row counts as much as one on the seller row.
        $this->grant($seller, 1);
        $this->grant($inA, 1);
        $this->assertSame(2, TrialPolicy::bonus($tenant, $inB));
        $this->assertSame(2, TrialPolicy::repeatsLeft($tenant, $inB));

        // First test in the seller's bot, a repeat in each sub-bot: the family has spent both.
        $this->log($seller, [[$a->id, 3]]);
        $this->log($inA, [[$a->id, 2]]);
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $seller->fresh()));
        $this->log($inB, [[$a->id, 1]]);

        foreach ([$seller, $inA, $inB] as $row) {
            $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $row->fresh()));
            $this->assertNotNull(TrialPolicy::refusal($tenant, $row->fresh(), $a->id), 'no bot of the family has a repeat left');
        }

        // A different person in the same sub-bot is untouched.
        $stranger = BotUser::create(['tenant_id' => $subA->id, 'telegram_id' => 5550001, 'first_name' => 'S']);
        $this->assertNull(TrialPolicy::refusal($tenant, $stranger, $a->id));
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $stranger));
    }

    /** The last repeat taken in a sub-bot is refused through the real claim path in the seller bot. */
    public function test_the_last_repeat_cannot_be_taken_again_from_another_bot(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $seller] = $this->world();
        $sub = $this->subBot($tenant, 'tbrsub');
        $inSub = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $this->grant($seller, 1);
        $this->log($seller, [[$a->id, 2]]);
        $this->log($inSub, [[$a->id, 1]]);   // the one repeat, already taken over there

        $out = $this->tap($tenant, "trialpanel:{$a->id}");

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('قبلاً تست گرفته‌اید', $this->texts($out));
    }

    /** The claim lock is the person's, family-wide: a claim in flight blocks a parallel tap. */
    public function test_a_claim_in_flight_blocks_a_second_tap_for_the_same_repeat(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->grant($user, 1);
        $this->log($user, [[$a->id, 1]]);

        $held = Cache::lock(TrialPolicy::claimLock($tenant, $user), 10);
        $this->assertTrue($held->get());
        try {
            $out = $this->tap($tenant, "trialpanel:{$a->id}");
        } finally {
            $held->release();
        }

        $this->assertSame(0, Order::count(), 'nothing is minted while the other claim holds the lock');
        $this->assertStringContainsString('در حال بررسی', $this->texts($out));
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()), 'and the repeat is still there for it');

        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->assertSame(1, Order::count(), 'once released, exactly one repeat is taken');
    }

    // ── the reset window ─────────────────────────────────────────────────

    /** Repeats are counted inside the window: when the tests age out, the grant is whole again. */
    public function test_the_reset_window_gives_the_repeats_back(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world(TrialPolicy::UNLIMITED, 30);
        $this->grant($user, 1);
        $this->log($user, [[$a->id, 20], [$a->id, 10]]);
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));

        // Day +11: the first test is out of the window, the repeat is now the server's one test.
        $this->travel(11)->days();
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));

        // Day +21: both are out — the server is open as a FIRST test and the grant is untouched.
        $this->travel(10)->days();
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $menu = $this->tap($tenant, 'menu:trial');
        $this->assertStringNotContainsString('تست‌شده', (string) $this->buttonText($menu, "trialpanel:{$a->id}"));
    }

    // ── switching rules ─────────────────────────────────────────────────

    /** Numeric cap ↔ «هر سرور یک تست» with history in place: each rule reads the bonus its own way. */
    public function test_switching_between_a_cap_and_the_per_server_rule_keeps_each_rule_honest(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world(2);
        $b = $this->panel($tenant, 'B');
        $this->grant($user, 1);
        $this->log($user, [[$a->id, 2], [$b->id, 1]]);

        // Cap 2 + bonus 1, two used: one left, and repeatsLeft does not apply.
        $this->assertNull(TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertSame(1, TrialPolicy::remaining($tenant, $user->fresh()));

        // Per-server: two servers once each — no repeat taken, the bonus is a whole repeat.
        TrialPolicy::save($tenant, 'max', TrialPolicy::UNLIMITED);
        $this->assertNull(TrialPolicy::remaining($tenant->fresh(), $user->fresh()));
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant->fresh(), $user->fresh()));
        $this->tap($tenant->fresh(), "trialpanel:{$a->id}");
        $this->assertSame(1, Order::count(), 'the repeat is taken on a server tested under the old cap');
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant->fresh(), $user->fresh()));

        // Back to the cap: three trials against 2 + 1 — nothing left, refused.
        TrialPolicy::save($tenant->fresh(), 'max', 2);
        $this->assertSame(0, TrialPolicy::remaining($tenant->fresh(), $user->fresh()));
        $this->assertNotNull(TrialPolicy::refusal($tenant->fresh(), $user->fresh(), $b->id));
    }

    // ── failures and deletions ───────────────────────────────────────────

    /** A repeat whose provision failed is handed back, and only that one. */
    public function test_a_failed_repeat_is_given_back(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->grant($user, 1);

        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->tap($tenant, "trialpanel:{$a->id}");
        $this->assertSame(2, Order::count());
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));

        // The repeat's provision fails for good.
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'provisioning',
            'amount' => 0, 'meta' => ['trial' => true, 'trial_panel_id' => $a->id],
        ]);
        (new ProvisionAccountJob($order->id))->failed(new RuntimeException('panel down'));

        $this->assertCount(1, TrialPolicy::own($user->fresh()), 'the delivered first test survives');
        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()), 'and the repeat is available again');
        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id));
    }

    /** A server deleted after it was tested neither breaks the menu nor refunds a repeat taken on it. */
    public function test_a_deleted_server_keeps_its_history(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $b = $this->panel($tenant, 'B');
        $this->grant($user, 2);
        $this->log($user, [[$a->id, 3], [$a->id, 2]]);
        $gone = $a->id;
        $a->locations()->delete();
        $a->delete();

        $this->assertSame(1, TrialPolicy::repeatsLeft($tenant, $user->fresh()), 'the repeat taken on it is still spent');

        $menu = $this->tap($tenant, 'menu:trial');
        $this->assertNull($this->buttonText($menu, "trialpanel:{$gone}"));
        $this->assertNotNull($this->buttonText($menu, "trialpanel:{$b->id}"));
        $this->assertStringContainsString('۱', $this->texts($menu), 'the menu shows the one repeat left');

        $out = $this->tap($tenant, "trialpanel:{$gone}");
        $this->assertSame(0, Order::count(), 'a stale tap on the deleted server mints nothing');
        $this->assertStringContainsString('در دسترس نیست', $this->texts($out));
    }

    // ── the trimmed log ─────────────────────────────────────────────────

    /** The log keeps MAX_CAP + MAX_BONUS entries: a full 50-repeat grant on one server stays counted. */
    public function test_the_trimmed_log_still_counts_a_full_grant_of_repeats(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $meta = ['trial_bonus' => TrialPolicy::MAX_BONUS];
        for ($i = 0; $i < TrialPolicy::MAX_BONUS + 1; $i++) {
            $user->forceFill(['meta' => $meta])->save();
            $meta = TrialPolicy::stamp($user->fresh(), $a->id);
        }
        $user->forceFill(['meta' => $meta])->save();

        $this->assertCount(TrialPolicy::MAX_BONUS + 1, TrialPolicy::own($user->fresh()));
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh(), $a->id), 'the 52nd test on one server is refused');
    }

    // ── what the seller and the customer read ────────────────────────────

    /** The admin card says what the bonus means under each rule, in Persian digits. */
    public function test_the_admin_screen_explains_the_bonus_under_each_rule(): void
    {
        ['tenant' => $tenant, 'panel' => $a, 'user' => $user] = $this->world();
        $this->log($user, [[$a->id, 2], [$a->id, 1]]);

        $perServer = $this->texts($this->tap($tenant, "ausbonusadd:{$user->id}:5", self::ADMIN));
        // «➕ ۵» is five MORE: the repeat already taken past the rule is covered first (bonusShortfall).
        $this->assertStringContainsString('تست اضافه‌ی این کاربر: ۶', $perServer);
        $this->assertStringContainsString('هر سرور یک بار + ۵ تست اضافه', $perServer, 'five more, after the one repeat already taken');
        $this->assertStringContainsString('دوباره تست بگیرد', $perServer);

        TrialPolicy::save($tenant, 'max', 3);
        $capped = $this->texts($this->tap($tenant->fresh(), "ausbonus:{$user->id}", self::ADMIN));
        $this->assertStringContainsString('تست باقی‌مانده: ۷', $capped, '3 + 6 − 2');
        $this->assertStringContainsString('به سقف تست فروشگاه اضافه', $capped);
        $this->assertStringNotContainsString('هر سرور یک بار', $capped);
    }

    /** An exempt admin's menu shows neither a 🎁 line nor ✅ marks: the caps are not theirs. */
    public function test_an_exempt_admin_sees_no_repeat_line(): void
    {
        ['tenant' => $tenant, 'panel' => $a] = $this->world();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->grant($admin, 3);
        $this->log($admin, [[$a->id, 1]]);

        // Admins are exempt from every kind by default (Exemptions::forAdmin).
        $menu = $this->tap($tenant, 'menu:trial', self::ADMIN);
        $this->assertStringContainsString('معاف', $this->texts($menu));
        $this->assertStringNotContainsString('تست اضافه', $this->texts($menu));
        $this->assertStringNotContainsString('تست‌شده', (string) $this->buttonText($menu, "trialpanel:{$a->id}"));

        // With the trial exemption taken away the admin is an ordinary customer with three repeats.
        Exemptions::saveAdmin($tenant, self::ADMIN, []);
        $menu = $this->tap($tenant->fresh(), 'menu:trial', self::ADMIN);
        $this->assertStringContainsString('تست اضافه', $this->texts($menu));
        $this->assertStringContainsString('۳', $this->texts($menu));
    }
}
