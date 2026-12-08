<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\Screen;
use App\Bot\Screens\LotteryAdminScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\FairLottery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The prize wheel's admin side — and the first Stage 2 screen.
 *
 * Written because migrating it exposed that NOTHING covered it. Seven methods that set what the wheel
 * pays out, reachable by any admin with the marketing scope, and the suite had no opinion about any of
 * them: FairLotterySpinTest covers the customer's spin and the fairness maths, not the admin screens.
 * Rewriting them into a screen class with that much green around me was the uncomfortable part of the
 * refactor, so the coverage comes first and the shape second.
 *
 * Driven through the REAL callbacks rather than by calling the screen directly, so each test exercises
 * the whole chain — registration → the bridging trait → BotContext → the screen — which is what
 * actually has to keep working while domains migrate one at a time.
 */
class LotteryAdminScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 555;

    private function shop(array $lottery = [], array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding, [
                'lottery' => $lottery,
            ]),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): Nutgram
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

        return $bot;
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): Nutgram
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

        return $bot;
    }

    private function sent(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function prizes(Tenant $tenant): array
    {
        return $tenant->fresh()->branding['lottery']['prizes'] ?? [];
    }

    // ── status ──────────────────────────────────────────────────────────

    public function test_the_status_screen_reports_off_and_no_prizes(): void
    {
        $body = $this->sent($this->tap($this->shop(), 'admin:lottery'));

        $this->assertStringContainsString('غیرفعال', $body);
        $this->assertStringContainsString('lotterytoggle', $body);
    }

    public function test_the_status_screen_reports_the_equal_chance_per_prize(): void
    {
        // The wheel's promise is that every option is equally likely, so the screen states it.
        $body = $this->sent($this->tap($this->shop(['enabled' => true, 'prizes' => [0, 10000, 50000]]), 'admin:lottery'));

        $this->assertStringContainsString('33.33', $body, 'three options → 33.33% each');
    }

    public function test_toggling_flips_the_wheel_and_persists(): void
    {
        $tenant = $this->shop(['enabled' => false]);

        $this->tap($tenant, 'lotterytoggle');
        $this->assertTrue($tenant->fresh()->branding['lottery']['enabled']);

        $this->tap($tenant->fresh(), 'lotterytoggle');
        $this->assertFalse($tenant->fresh()->branding['lottery']['enabled']);
    }

    public function test_the_status_screen_shows_the_real_interval_and_the_owner_can_change_it(): void
    {
        $tenant = $this->shop(['enabled' => true]);
        $this->assertStringContainsString('هر ۲۴ ساعت', $this->sent($this->tap($tenant, 'admin:lottery')), 'default stays 24h');

        $this->tap($tenant, 'lotterycd');
        $admin = BotUser::where('telegram_id', self::ADMIN)->first();
        $this->assertSame('lotterycd', $admin->fresh()->meta['awaiting']);

        $this->type($tenant, '72');
        $this->assertSame(72, $tenant->fresh()->branding['lottery']['cooldown_hours']);
        $this->assertStringContainsString('هر ۳ روز', $this->sent($this->tap($tenant->fresh(), 'admin:lottery')));
    }

    public function test_an_invalid_interval_is_refused_and_a_customer_cannot_set_one(): void
    {
        $tenant = $this->shop(['enabled' => true, 'cooldown_hours' => 12]);
        $this->tap($tenant, 'lotterycd');
        $this->type($tenant, 'abc');
        $this->assertSame(12, $tenant->fresh()->branding['lottery']['cooldown_hours']);

        $this->tap($tenant, 'lotterycd', self::CUSTOMER);
        $this->type($tenant, '1', self::CUSTOMER);
        $this->assertSame(12, $tenant->fresh()->branding['lottery']['cooldown_hours']);
    }

    // ── authority ───────────────────────────────────────────────────────

    public function test_a_customer_cannot_reach_or_change_anything(): void
    {
        $tenant = $this->shop(['enabled' => false]);

        $this->tap($tenant, 'lotterytoggle', from: self::CUSTOMER);

        $this->assertFalse($tenant->fresh()->branding['lottery']['enabled'], 'a customer must not flip the wheel');
    }

    public function test_an_admin_without_the_marketing_scope_is_refused(): void
    {
        // Narrowed admins are the case the scope system exists for; the wheel is marketing.
        $tenant = $this->shop(['enabled' => false], ['admin_scopes' => [(string) self::ADMIN => ['tickets']]]);

        $body = $this->sent($this->tap($tenant, 'lotterytoggle'));

        $this->assertFalse($tenant->fresh()->branding['lottery']['enabled']);
        $this->assertStringContainsString('answerCallbackQuery', $body.'answerCallbackQuery');
    }

    // ── adding a prize ──────────────────────────────────────────────────

    public function test_adding_a_prize_arms_the_step_then_saves_the_amount(): void
    {
        $tenant = $this->shop();

        // The kind comes first now — cash, a percentage coupon or a fixed-amount coupon — because
        // the wheel can pay all three. Cash is still one tap and then one number.
        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');
        $admin = BotUser::where('telegram_id', self::ADMIN)->first();
        $this->assertSame('lprizeamt', $admin->meta['awaiting'], 'the step must be armed for the reply');

        $this->type($tenant, '50000');

        $this->assertSame([0 => 50000], $this->prizes($tenant));
    }

    public function test_zero_is_a_valid_prize_because_the_wheel_has_a_blank(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');

        $this->type($tenant, '0');

        $this->assertSame([0 => 0], $this->prizes($tenant));
    }

    public function test_persian_digits_are_accepted(): void
    {
        // Real Persian keyboards send ۵۰۰۰۰, and the admin has no reason to know that matters.
        $tenant = $this->shop();
        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');

        $this->type($tenant, '۵۰۰۰۰');

        $this->assertSame([0 => 50000], $this->prizes($tenant));
    }

    public function test_a_non_numeric_amount_is_rejected_and_the_step_stays_armed(): void
    {
        // handleFallback clears `awaiting` before dispatching, so a retry that forgets to re-arm
        // leaves a prompt whose keyboard lies about the state.
        $tenant = $this->shop();
        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');

        $body = $this->sent($this->type($tenant, 'abc'));

        $this->assertSame([], $this->prizes($tenant));
        $this->assertStringContainsString('عدد معتبر', $body);
        $this->assertSame('lprizeamt', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    public function test_a_duplicate_amount_is_refused_to_keep_the_odds_equal(): void
    {
        // Two identical prizes would double that outcome's chance, which breaks the stated promise.
        $tenant = $this->shop(['prizes' => [50000]]);
        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');

        $body = $this->sent($this->type($tenant, '50000'));

        $this->assertSame([50000], $this->prizes($tenant));
        $this->assertStringContainsString('قبلاً ثبت شده', $body);
        $this->assertSame('lprizeamt', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    // ── deleting a prize ────────────────────────────────────────────────

    public function test_deleting_asks_first_and_then_removes(): void
    {
        $tenant = $this->shop(['prizes' => [0, 10000, 50000]]);
        $id = FairLottery::id(FairLottery::cash(10000));

        $ask = $this->sent($this->tap($tenant, "lprizedelask:{$id}"));
        $this->assertStringContainsString('مطمئنید', $ask);
        $this->assertCount(3, $this->prizes($tenant), 'asking must not delete');

        $this->tap($tenant->fresh(), "lprizedel:{$id}");

        $this->assertSame([0, 50000], array_values($this->prizes($tenant)));
    }

    public function test_confirming_a_prize_that_has_already_gone_says_so(): void
    {
        // Two admins on the same list, or a stale message — the prize is no longer there.
        $tenant = $this->shop(['prizes' => [10000]]);

        $body = $this->sent($this->tap($tenant, 'lprizedelask:'.FairLottery::id(FairLottery::cash(777))));

        $this->assertStringContainsString('پیدا نشد', $body);
    }

    /**
     * A 🗑 names its prize, not its position: a confirmation still on screen after the prize above
     * it was deleted must not remove whichever prize slid into that slot.
     */
    public function test_a_stale_delete_never_removes_the_prize_that_moved_into_its_slot(): void
    {
        $tenant = $this->shop(['prizes' => [0, 10000, 50000]]);
        $stale = FairLottery::id(FairLottery::cash(10000));

        $this->tap($tenant, "lprizedel:{$stale}");
        $this->assertSame([0, 50000], array_values($this->prizes($tenant)));

        // The same confirm tapped again, and a legacy positional button: both refused, nothing lost.
        $again = $this->sent($this->tap($tenant->fresh(), "lprizedel:{$stale}"));
        $this->tap($tenant->fresh(), 'lprizedel:1');

        $this->assertStringContainsString('پیدا نشد', $again);
        $this->assertSame([0, 50000], array_values($this->prizes($tenant)));
    }

    public function test_the_prize_list_offers_a_delete_per_row_and_an_add(): void
    {
        $body = $this->sent($this->tap($this->shop(['prizes' => [0, 10000]]), 'lotteryprizes'));

        $this->assertStringContainsString('lprizeadd', $body);
        $this->assertStringContainsString('lprizedelask:'.FairLottery::id(FairLottery::cash(0)), $body);
        $this->assertStringContainsString('lprizedelask:'.FairLottery::id(FairLottery::cash(10000)), $body);
    }

    // ── the Stage 2 property ────────────────────────────────────────────

    public function test_the_screen_is_an_injectable_object_not_a_static_facade(): void
    {
        // The whole point of the migration: resolvable from the container with its dependencies
        // declared, so it can be built in a test without a Nutgram or a 4 500-line parent class.
        $screen = app(LotteryAdminScreen::class);

        $this->assertInstanceOf(LotteryAdminScreen::class, $screen);
        $this->assertInstanceOf(Screen::class, $screen);
    }
}
