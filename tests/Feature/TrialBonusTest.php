<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «🎁 تست اضافه»: extra free tests for ONE customer, on top of the shop's cap. */
class TrialBonusTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 7788991;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,user:BotUser} */
    private function world(int $max = 1): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "tb{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TB{$n}", 'bot_username' => "tbbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1, 'hours' => 0, 'max' => $max]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => "http://p{$n}.test",
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '5', 'sale_enabled' => true, 'protocol' => 'vless',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return compact('tenant', 'panel', 'user');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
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

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_a_bonus_lets_a_capped_customer_take_one_more_trial(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(1);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::count());

        // Capped: the second is refused.
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::count());
        $this->assertSame(0, TrialPolicy::remaining($tenant, $user->fresh()));

        $this->tap($tenant, "ausbonusadd:{$user->id}:1", self::ADMIN);
        $this->assertSame(1, TrialPolicy::remaining($tenant, $user->fresh()));

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(2, Order::count(), 'the granted extra test is taken through the real claim path');

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(2, Order::count(), 'and only one extra');
    }

    /**
     * Under «هر سرور یک تست» (no cap) the bonus used to do nothing: the seller granted «+۵» and the
     * customer still got «از این سرور قبلاً تست گرفته‌اید». It is now that many repeat tests.
     */
    public function test_a_bonus_reopens_a_tested_server_under_the_per_server_rule(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(TrialPolicy::UNLIMITED);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::count());

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::count(), 'per-server: the same server is closed');
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));

        $body = $this->tap($tenant, "ausbonusadd:{$user->id}:2", self::ADMIN);
        $this->assertSame(2, TrialPolicy::repeatsLeft($tenant, $user->fresh()));
        $this->assertStringContainsString('تست اضافه', $body);

        $menu = $this->tap($tenant, 'menu:trial');
        $this->assertStringContainsString("trialpanel:{$panel->id}", $menu);
        $this->assertStringContainsString('تست اضافه', $menu);
        $this->assertStringNotContainsString('تست‌شده', $menu, 'a granted extra reopens the server in the menu');

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(3, Order::count(), 'both granted repeats are taken through the real claim path');
        $this->assertSame(0, TrialPolicy::repeatsLeft($tenant, $user->fresh()));

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(3, Order::count(), 'and no more than granted');
    }

    /**
     * The trial log is trimmed, and it was trimmed at the shop's own ceiling (50). With a bonus the cap
     * can be higher than that, the count stopped at 50, and the customer had unlimited free trials.
     */
    public function test_a_cap_above_fifty_with_a_bonus_is_still_a_cap(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(TrialPolicy::MAX_CAP);
        $meta = ['trial_bonus' => 1];
        for ($i = 0; $i < TrialPolicy::MAX_CAP + 1; $i++) {
            $user->forceFill(['meta' => $meta])->save();
            $meta = TrialPolicy::stamp($user->fresh(), null);
        }
        $user->forceFill(['meta' => $meta])->save();

        $this->assertCount(TrialPolicy::MAX_CAP + 1, TrialPolicy::own($user->fresh()), 'every trial of cap + bonus is remembered');
        $this->assertSame(0, TrialPolicy::remaining($tenant, $user->fresh()));
        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh()), 'the 52nd is refused');
    }

    /** The grant is written from a fresh, locked copy — a trial stamped meanwhile is not erased. */
    public function test_granting_a_bonus_keeps_a_trial_stamped_since_the_card_was_loaded(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(1);
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertCount(1, TrialPolicy::own($user->fresh()));

        $this->tap($tenant, "ausbonusadd:{$user->id}:2", self::ADMIN);

        $this->assertCount(1, TrialPolicy::own($user->fresh()), 'the trial log survives the grant');
        $this->assertSame(2, (int) $user->fresh()->meta['trial_bonus']);
    }

    public function test_the_taps_accumulate_and_the_screen_shows_what_is_left(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(1);

        $this->tap($tenant, "ausbonusadd:{$user->id}:2", self::ADMIN);
        $body = $this->tap($tenant, "ausbonusadd:{$user->id}:5", self::ADMIN);

        $this->assertSame(7, TrialPolicy::bonus($tenant, $user->fresh()));
        $this->assertSame(8, TrialPolicy::remaining($tenant, $user->fresh()));
        $this->assertStringContainsString('ausbonusadd:'.$user->id.':0', $body);
        $this->assertStringContainsString('تست باقی‌مانده: ۸', json_decode(explode("\n", trim($body))[count(explode("\n", trim($body))) - 1], true)['text'] ?? $body);
        $this->assertSame(2, AuditLog::where('action', 'user.trial_bonus')->count());
    }

    public function test_the_card_has_the_button_and_the_screen_opens(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(1);

        $this->assertStringContainsString("ausbonus:{$user->id}", $this->tap($tenant, "auser:{$user->id}", self::ADMIN));
        $this->assertStringContainsString("ausbonusadd:{$user->id}:5", $this->tap($tenant, "ausbonus:{$user->id}", self::ADMIN));
    }

    public function test_reset_takes_the_grant_back(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(1);

        $this->tap($tenant, "ausbonusadd:{$user->id}:5", self::ADMIN);
        $this->tap($tenant, "ausbonusadd:{$user->id}:0", self::ADMIN);

        $this->assertSame(0, TrialPolicy::bonus($tenant, $user->fresh()));
        $this->assertArrayNotHasKey('trial_bonus', $user->fresh()->meta ?? []);
    }

    public function test_a_forged_amount_is_refused(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(1);

        $this->tap($tenant, "ausbonusadd:{$user->id}:999", self::ADMIN);

        $this->assertSame(0, TrialPolicy::bonus($tenant, $user->fresh()));
    }

    public function test_a_customer_cannot_grant_themselves_tests(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world(1);

        $this->tap($tenant, "ausbonusadd:{$user->id}:5", self::CUSTOMER);
        $this->tap($tenant, "ausbonus:{$user->id}", self::CUSTOMER);

        $this->assertSame(0, TrialPolicy::bonus($tenant, $user->fresh()));
        $this->assertSame(0, AuditLog::where('action', 'user.trial_bonus')->count());
    }

    public function test_another_shops_user_id_is_refused(): void
    {
        ['tenant' => $a, 'user' => $victim] = $this->world(1);
        ['tenant' => $b] = $this->world(1);

        // Shop B's admin (same Telegram id, own bot) names shop A's customer row.
        $this->tap($b, "ausbonusadd:{$victim->id}:5", self::ADMIN);

        $this->assertSame(0, TrialPolicy::bonus($a, $victim->fresh()));
        $this->assertSame(0, AuditLog::where('action', 'user.trial_bonus')->count());
    }
}
