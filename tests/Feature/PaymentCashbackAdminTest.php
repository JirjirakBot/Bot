<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\Tenant;
use App\Services\PaymentCashbackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The wallet-cashback admin — 264 statements that were at 0% coverage.
 *
 * These eight wizard steps decide money PAID OUT: for a given top-up rail and amount, what reward
 * lands in the customer's wallet. PaymentCashbackService (which applies a rule) has tests; the screens
 * that author the rules had none, so nothing checked the boundaries an admin is trusted not to cross —
 * a percentage over 100, a window that ends before it starts, a half-finished rule reaching the table.
 *
 * The validation here turned out to be in good shape, unlike the pricing wizard next door. These tests
 * pin it down rather than fix it, which is the right outcome for money code: the guards existed and now
 * they cannot be removed by accident.
 */
class PaymentCashbackAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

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
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function awaiting(): ?string
    {
        return BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;
    }

    /** The six questions; a window is set afterwards, on the rule's card. */
    private function buildRule(
        Tenant $tenant,
        string $name = '۱۰٪ شارژ',
        string $rail = 'all',
        string $min = '100000',
        string $type = 'percent',
        string $value = '10',
        string $cap = '0',
        string $start = '-',
        string $end = '-',
    ): ?PaymentCashbackRule {
        $this->tap($tenant, 'cbnew');
        $this->type($tenant, $name);
        $this->tap($tenant, "cbrail:{$rail}");
        $this->type($tenant, $min);
        $this->tap($tenant, "cbtype:{$type}");
        $this->type($tenant, $value);
        $this->type($tenant, $cap);

        $rule = PaymentCashbackRule::where('tenant_id', $tenant->id)->latest('id')->first();
        foreach (['start' => $start, 'end' => $end] as $field => $typed) {
            if ($rule && $typed !== '-') {
                $this->tap($tenant, "cbset:{$field}:{$rule->id}");
                $this->type($tenant, $typed);
            }
        }

        return $rule?->fresh();
    }

    // ── the happy path ──────────────────────────────────────────────────

    public function test_the_wizard_creates_a_rule_from_its_six_answers(): void
    {
        $tenant = $this->shop();

        $rule = $this->buildRule($tenant, min: '500000', value: '15', cap: '200000');

        $this->assertNotNull($rule);
        $this->assertSame('all', $rule->rail);
        $this->assertSame(500000, (int) $rule->min_amount);
        $this->assertSame('percent', $rule->reward_type);
        $this->assertSame(15.0, (float) $rule->reward_value);
        $this->assertSame(200000, (int) $rule->max_reward);
        $this->assertTrue((bool) $rule->is_active, 'a new rule starts live');
    }

    public function test_a_zero_cap_means_no_cap_rather_than_a_zero_reward(): void
    {
        // The prompt says «0 یعنی بدون سقف». Storing 0 would cap every reward at nothing.
        $rule = $this->buildRule($this->shop(), cap: '0');

        $this->assertNull($rule->max_reward);
    }

    public function test_a_fixed_amount_rule_is_stored_as_such(): void
    {
        $rule = $this->buildRule($this->shop(), type: 'fixed', value: '25000');

        $this->assertSame('fixed', $rule->reward_type);
        $this->assertSame(25000.0, (float) $rule->reward_value);
    }

    public function test_a_rule_can_target_one_rail(): void
    {
        $this->assertSame('card', $this->buildRule($this->shop(), rail: 'card')->rail);
    }

    public function test_a_dash_means_start_now_and_never_end(): void
    {
        $rule = $this->buildRule($this->shop(), start: '-', end: '-');

        $this->assertNull($rule->starts_at);
        $this->assertNull($rule->ends_at);
    }

    public function test_an_explicit_window_is_stored(): void
    {
        $rule = $this->buildRule($this->shop(), start: '2026-09-01 09:30', end: '2026-09-30 23:59');

        $this->assertNotNull($rule->starts_at);
        $this->assertNotNull($rule->ends_at);
        $this->assertTrue($rule->ends_at->gt($rule->starts_at));
    }

    // ── the boundaries that protect the payout ──────────────────────────

    public function test_a_percentage_over_one_hundred_is_refused(): void
    {
        // Paying back more than the customer topped up is a money leak with no floor.
        $tenant = $this->shop();
        $this->tap($tenant, 'cbnew');
        $this->type($tenant, 'test');
        $this->tap($tenant, 'cbrail:all');
        $this->type($tenant, '100000');
        $this->tap($tenant, 'cbtype:percent');

        $body = $this->type($tenant, '150');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame('cbvalue', $this->awaiting(), 'the step stays armed for a correction');
        $this->assertSame(0, PaymentCashbackRule::count());
    }

    public function test_a_zero_or_negative_reward_is_refused(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cbnew');
        $this->type($tenant, 'test');
        $this->tap($tenant, 'cbrail:all');
        $this->type($tenant, '100000');
        $this->tap($tenant, 'cbtype:percent');

        $this->type($tenant, '0');
        $this->assertSame('cbvalue', $this->awaiting(), 'a rule that pays nothing is not a rule');

        $this->type($tenant, 'abc');
        $this->assertSame('cbvalue', $this->awaiting());
    }

    public function test_a_decimal_percentage_is_accepted_with_either_separator(): void
    {
        // «2.5» and «2,5» are both what a real admin types; the comma is normalised to a point.
        $this->assertSame(2.5, (float) $this->buildRule($this->shop(), value: '2.5')->reward_value);
        $this->assertSame(2.5, (float) $this->buildRule($this->shop(), value: '2,5')->reward_value);
    }

    public function test_a_short_name_is_refused(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cbnew');

        $this->type($tenant, 'x');

        $this->assertSame('cbname', $this->awaiting());
    }

    public function test_a_window_that_ends_before_it_starts_is_refused(): void
    {
        // A rule live for negative time would silently never pay, which reads as «cashback is broken»
        // rather than as a mistake in the dates.
        $tenant = $this->shop();
        $rule = $this->buildRule($tenant, start: '1405/06/19');
        $this->tap($tenant, "cbset:end:{$rule->id}");

        $body = $this->type($tenant, '1405/06/10');

        $this->assertStringContainsString('بعد از زمان شروع', $body);
        $this->assertNull($rule->fresh()->ends_at);
        $this->assertSame('cbend', $this->awaiting());
    }

    public function test_a_shamsi_window_covers_its_last_day_whole(): void
    {
        $rule = $this->buildRule($this->shop(), start: '۱۴۰۵/۰۶/۰۱', end: '1405/06/31');

        $this->assertSame('2026-08-23 00:00', $rule->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-09-22 23:59', $rule->ends_at->format('Y-m-d H:i'));
    }

    /** «50,000» was read with the comma as a point: a fixed reward of fifty Toman. «۵۰ هزار» was refused, «۱۰٪» too. */
    public function test_amounts_are_read_as_money_and_percentages_with_their_sign(): void
    {
        $fixed = $this->buildRule($this->shop(), min: '۲ میلیون', type: 'fixed', value: '50,000', cap: '۱۰۰ هزار');
        $this->assertSame([50000, 2000000, 100000], [(int) $fixed->reward_value, (int) $fixed->min_amount, (int) $fixed->max_reward]);
        $this->assertSame(10.0, (float) $this->buildRule($this->shop(), value: '۱۰٪')->reward_value);
    }

    public function test_the_shortcut_buttons_name_the_rule_and_leave_the_limits_out(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cbnew');
        $this->tap($tenant, 'cbq:name');
        $this->tap($tenant, 'cbrail:card');
        $this->tap($tenant, 'cbq:min');
        $this->tap($tenant, 'cbtype:percent');
        $this->type($tenant, '5');
        $out = $this->tap($tenant, 'cbq:cap');

        $rule = PaymentCashbackRule::sole();
        $this->assertSame('۵٪ · کارت‌به‌کارت', $rule->name);
        $this->assertSame([0, null], [(int) $rule->min_amount, $rule->max_reward]);
        $this->assertStringContainsString('۵۰,۰۰۰ تومان', $out, 'the card works the rule out on a real figure');
    }

    public function test_a_final_step_with_no_wizard_behind_it_creates_nothing(): void
    {
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => ['awaiting' => 'cbcap']]);

        $body = $this->type($tenant, '0');

        $this->assertSame(0, PaymentCashbackRule::count());
        $this->assertStringContainsString('ناقص', $body);
    }

    // ── editing an existing rule ────────────────────────────────────────

    public function test_editing_updates_the_rule_instead_of_creating_a_second_one(): void
    {
        $tenant = $this->shop();
        $rule = $this->buildRule($tenant, name: 'original', value: '10');
        $this->assertSame(1, PaymentCashbackRule::count());

        // Each field has its own button on the card, and changing one leaves the others alone.
        $this->tap($tenant, "cbset:name:{$rule->id}");
        $this->type($tenant, 'renamed');
        $this->tap($tenant, "cbset:type:{$rule->id}");
        $this->tap($tenant, 'cbtype:fixed');
        $this->type($tenant, '30000');

        $this->assertSame(1, PaymentCashbackRule::count(), 'an edit must not fork the rule');
        $fresh = $rule->fresh();
        $this->assertSame('renamed', $fresh->name);
        $this->assertSame('fixed', $fresh->reward_type);
        $this->assertSame(30000.0, (float) $fresh->reward_value);
        $this->assertSame([$rule->rail, (int) $rule->min_amount], [$fresh->rail, (int) $fresh->min_amount]);
    }

    // ── lifecycle ───────────────────────────────────────────────────────

    public function test_a_rule_can_be_switched_off_without_being_deleted(): void
    {
        // Turning a promotion off has to be reversible; deleting loses the history behind it.
        $tenant = $this->shop();
        $rule = $this->buildRule($tenant);

        $this->tap($tenant, "cbtoggle:{$rule->id}");
        $this->assertFalse((bool) $rule->fresh()->is_active);

        $this->tap($tenant, "cbtoggle:{$rule->id}");
        $this->assertTrue((bool) $rule->fresh()->is_active);
    }

    public function test_deleting_asks_first(): void
    {
        $tenant = $this->shop();
        $rule = $this->buildRule($tenant);

        $body = $this->tap($tenant, "cbdelask:{$rule->id}");
        $this->assertNotNull(PaymentCashbackRule::find($rule->id), 'asking must not delete');

        $this->tap($tenant, "cbdel:{$rule->id}");
        $this->assertNull(PaymentCashbackRule::find($rule->id));
    }

    // ── the list ────────────────────────────────────────────────────────

    public function test_the_list_reports_the_total_already_paid_out(): void
    {
        // The number an owner actually wants from this screen: what the promotion has cost so far.
        $tenant = $this->shop();
        $rule = $this->buildRule($tenant);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        foreach ([12000, 8000] as $amount) {
            // A redemption hangs off the payment that earned it — the reward is not free-floating.
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'topup',
                'status' => 'paid', 'amount' => $amount * 10, 'currency' => 'IRT', 'meta' => [],
            ]);
            $payment = Payment::create([
                'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
                'status' => 'confirmed', 'amount' => $amount * 10, 'currency' => 'IRT',
            ]);
            PaymentCashbackRedemption::create([
                'tenant_id' => $tenant->id, 'rule_id' => $rule->id, 'bot_user_id' => $customer->id,
                'order_id' => $order->id, 'payment_id' => $payment->id, 'reward_amount' => $amount,
            ]);
        }

        $body = $this->tap($tenant, 'admin:cashback');

        $this->assertStringContainsString('20,000', $body);
    }

    // ── isolation and authority ─────────────────────────────────────────

    public function test_one_shop_cannot_read_toggle_or_delete_anothers_rule(): void
    {
        // Every one of these takes an id straight from a callback payload.
        $mine = $this->shop();
        $theirs = $this->shop();
        $rule = $this->buildRule($theirs);

        $this->tap($mine, "cb:{$rule->id}");
        $this->tap($mine, "cbtoggle:{$rule->id}");
        $this->tap($mine, "cbdel:{$rule->id}");

        $fresh = $rule->fresh();
        $this->assertNotNull($fresh, 'a neighbour\'s rule must survive');
        $this->assertTrue((bool) $fresh->is_active, 'and must not be switched off from outside');
    }

    /**
     * The wizard must offer every rail the rule engine will accept.
     *
     * These were two hand-written lists sitting a hundred lines apart, and they drifted the first
     * time a rail was added: `plisio` passed pickRail()'s allow-list and had no button anywhere, so
     * the only way to write a Plisio cashback rule was to already know the callback data. A step
     * that accepts more than it offers is a feature that looks finished and is not.
     */
    public function test_the_rail_step_offers_every_rail_the_rule_engine_accepts(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cbnew');
        $this->type($tenant, 'قانون تست');
        $out = $this->tap($tenant, 'cbrails');

        foreach (PaymentCashbackService::RAILS as $rail) {
            $this->assertStringContainsString("cbrail:{$rail}", $out, "the rail step never offers «{$rail}»");
        }
    }

    public function test_a_stranger_cannot_author_cashback(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cbnew', from: 4242);
        $this->type($tenant, 'sneaky', from: 4242);

        $this->assertSame(0, PaymentCashbackRule::count());
    }

    public function test_an_admin_without_the_finance_scope_is_refused(): void
    {
        $tenant = $this->shop(['admin_scopes' => [(string) self::ADMIN => ['tickets']]]);

        $this->assertStringNotContainsString('کش‌بک شارژ کیف پول', $this->tap($tenant, 'admin:cashback'));
    }
}
