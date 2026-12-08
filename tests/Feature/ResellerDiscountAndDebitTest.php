<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\ResellerPurchaseService;
use App\Support\TenantContext;
use App\Support\ResellerInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Two levers on the reseller card, from «بتونیم درصد تخفیف نمایندگی رو حذف کنیم، چون همکاری با
 * بعضی از دوستان تفاوت داره. و اینکه بتونیم از موجودی کیف پول هم کسر کنیم همونطوری که اینجا میشه
 * بهش اضافه کرد.»
 *
 *  • «🗑 حذف تخفیف» sets the reseller's own percent to 0, and every price path then charges them in
 *    full — a plan's fixed «🤝 قیمت نماینده» included («آره، نماینده بدون تخفیف هم قیمت کامل
 *    بده») — and nothing re-applies the shop's default later. «✏️ درصد دلخواه» types any other figure.
 *  • «➖ کسر از اعتبار» is a two-step wizard (amount, reason) and a confirmation carrying the figure:
 *    never past the balance, written to the reseller's ledger, audited with the admin, and the
 *    reseller is told.
 */
class ResellerDiscountAndDebitTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const PERSON = 7771;

    private int $shops = 0;

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser} */
    private function world(int $credit = 100000, float $discount = 15): array
    {
        $n = ++$this->shops;
        $parent = Tenant::create([
            'slug' => "rdd{$n}", 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => "1:RDD{$n}", 'bot_username' => "rdd_bot{$n}",
            'branding' => ['name' => 'Acme', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::PERSON + $n, 'first_name' => 'Soheyl']);
        $user->forceFill(['role' => 'reseller'])->save();
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => $credit, 'discount_percent' => $discount,
        ]);

        return ['parent' => $parent, 'reseller' => $reseller, 'user' => $user];
    }

    private function plan(Tenant $tenant, int $retail = 100000, ?int $resellerPrice = null): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'VPN']);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $retail, 'price_reseller' => $resellerPrice, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    // ── «🗑 حذف تخفیف» ──────────────────────────────────────────────────

    public function test_the_card_offers_removing_the_discount_and_removing_it_sets_zero(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();

        $card = $this->tap($parent, "adminres:{$r->id}");
        $this->assertStringContainsString('تخفیف (هزینه خرید): 15٪', $card, 'not the raw «15.00٪»');
        $this->assertStringContainsString("aresdisc:{$r->id}:0", $card);
        $this->assertStringContainsString('🗑 حذف تخفیف', $card);
        $this->assertStringContainsString("aresdiscset:{$r->id}", $card, 'and any other figure');

        $after = $this->tap($parent, "aresdisc:{$r->id}:0");

        $this->assertSame(0.0, (float) $r->fresh()->discount_percent);
        $this->assertStringContainsString('تخفیف این نماینده برداشته شد', $after);
        $this->assertStringContainsString('تخفیف (هزینه خرید): ندارد', $after);
        $this->assertStringNotContainsString('🗑 حذف تخفیف', $after, 'nothing left to remove');

        $audit = AuditLog::where('action', 'reseller.discount_removed')->sole();
        $this->assertSame(self::OWNER, (int) $audit->actor_id);
        $this->assertSame(15.0, (float) $audit->changes['from']);
    }

    public function test_a_removed_discount_charges_the_reseller_in_full_on_every_price_path(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world();
        $plan = $this->plan($parent);
        $pricing = app(PricingService::class);

        $this->assertSame(85000, $pricing->planPrice($plan, null, $r), 'the 15٪ before');

        $this->tap($parent, "aresdisc:{$r->id}:0");
        $r->refresh();

        $this->assertSame(100000, $pricing->planPrice($plan, null, $r), 'a plan');
        $this->assertSame(100000, $pricing->forBuyer($user->fresh(), 100000), 'a top-up or extra');
        $this->assertSame(100000, $pricing->resellerRate(100000, $r), 'an extra user on a sale');
        $this->assertSame(100000, BotHandlers::resellerAdjustFor($user->fresh(), 100000), 'a migration fee');
    }

    /**
     * «آره، نماینده بدون تخفیف هم قیمت کامل بده» — the owner's rule: a plan's fixed «🤝 قیمت نماینده»
     * is for resellers WITH terms. Each line below is a rail that prices a plan for a reseller.
     */
    public function test_without_a_discount_a_fixed_reseller_price_is_not_honoured_either(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world();
        $fixed = $this->plan($parent, 100000, 70000);
        $pricing = app(PricingService::class);

        $this->assertSame(70000, $pricing->planPrice($fixed, null, $r), 'with terms: the fixed price');

        $card = $this->tap($parent, "aresdisc:{$r->id}:0");
        $r->refresh();

        $this->assertSame(100000, $pricing->planPrice($fixed, null, $r), 'buy, renew, mini app, auto-renew');
        $this->assertSame(100000, app(ResellerPurchaseService::class)->priceFor($r, $fixed), 'own-credit buy and the API');
        $this->assertSame(100000, $pricing->planPrice($fixed, null, $r, requireTrading: false), 'what a sale in their own bot costs them');
        $this->assertSame(120000, $pricing->quoteAmount($fixed, 120000, $r, null, true, 20000)['amount'], 'a dearer node: list plus its delta');
        $this->assertSame(100000, (int) app(OrderService::class)->createNew($user->fresh(), $fixed)->amount, 'the invoice itself');
        $this->assertStringContainsString('قیمت کامل؛ حتی روی ۱ پلنی که «🤝 قیمت نماینده» ثابت دارد', $card);

        // Terms back on: the fixed price is theirs again — only the no-discount case changed.
        $this->tap($parent, "aresdisc:{$r->id}:10");
        $this->assertSame(70000, $pricing->planPrice($fixed, null, $r->fresh()));
        $this->assertSame(90000, $pricing->quoteAmount($fixed, 120000, $r->fresh(), null, true, 20000)['amount']);
    }

    /** A quoted product reads the typed price as a ratio of list — and without terms, list it is. */
    public function test_a_quoted_product_without_a_discount_is_charged_its_quoted_list(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(discount: 10);
        $product = $this->plan($parent, 100000, 70000);
        $pricing = app(PricingService::class);

        $this->assertSame(210000, $pricing->quoteAmount($product, 300000, $r)['amount'], '70٪ of a 300,000 quote');

        $r->forceFill(['discount_percent' => 0])->save();
        $this->assertSame(300000, $pricing->quoteAmount($product, 300000, $r->fresh())['amount']);
    }

    public function test_the_removal_holds_through_a_suspension_and_reactivation(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();
        $parent->update(['branding' => array_merge($parent->branding, ['reseller_program' => ['discount_percent' => 25]])]);

        $this->tap($parent, "aresdisc:{$r->id}:0");
        $this->tap($parent->fresh(), "aressusp:{$r->id}");
        $this->tap($parent->fresh(), "aresreac:{$r->id}");

        $this->assertSame(0.0, (float) $r->fresh()->discount_percent, 'the shop default is for NEW resellers only');
    }

    public function test_the_reseller_sees_no_discount_rather_than_zero_point_zero_zero(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();
        $this->tap($parent, "aresdisc:{$r->id}:0");

        $this->assertStringContainsString('٪ تخفیف خرید شما: ندارد', ResellerInfo::resellerText($r->fresh()));
    }

    public function test_a_typed_percent_is_saved_including_a_fraction_and_zero_removes(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();

        $prompt = $this->tap($parent, "aresdiscset:{$r->id}");
        $this->assertStringContainsString('۰ یعنی بدون تخفیف', $prompt);
        $this->type($parent, '۱۲٫۵');
        $this->assertSame(12.5, (float) $r->fresh()->discount_percent);
        $this->assertStringContainsString('تخفیف (هزینه خرید): 12.5٪', $this->tap($parent, "adminres:{$r->id}"));

        $this->tap($parent, "aresdiscset:{$r->id}");
        $done = $this->type($parent, '0');
        $this->assertSame(0.0, (float) $r->fresh()->discount_percent);
        $this->assertStringContainsString('برداشته شد', $done);
        $this->assertSame(1, AuditLog::where('action', 'reseller.discount_removed')->count());
    }

    public function test_a_typed_percent_out_of_range_or_not_a_number_is_asked_again(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();

        $this->tap($parent, "aresdiscset:{$r->id}");
        foreach (['95', 'بیست', '1,5,0', '-5'] as $bad) {
            $reply = $this->type($parent, $bad);
            $this->assertStringContainsString('فقط یک عدد بین ۰ تا ۹۰', $reply, $bad);
            $this->assertSame(15.0, (float) $r->fresh()->discount_percent, $bad);
            $this->assertSame("aresfield:disc:{$r->id}", $this->owner($parent)->meta['awaiting'] ?? null, 'still listening');
        }

        $back = $this->tap($parent, 'cancel');
        $this->assertStringContainsString('🤝 نماینده', $back, 'cancel lands on the card');
        $this->assertNull($this->owner($parent)->meta['awaiting'] ?? null);
    }

    public function test_another_shop_or_a_customer_cannot_touch_the_discount(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world();
        ['parent' => $other] = $this->world();

        $this->tap($other, "aresdisc:{$r->id}:0");
        $this->tap($parent, "aresdisc:{$r->id}:0", (int) $user->telegram_id);

        $this->assertSame(15.0, (float) $r->fresh()->discount_percent);
    }

    // ── «➖ کسر از اعتبار» ──────────────────────────────────────────────

    public function test_the_whole_deduction_takes_the_credit_logs_audits_and_tells_the_reseller(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world(credit: 100000);

        $this->assertStringContainsString("aresdebit:{$r->id}", $this->tap($parent, "adminres:{$r->id}"));

        $ask = $this->tap($parent, "aresdebit:{$r->id}");
        $this->assertStringContainsString('(۱ از ۲)', $ask);
        $this->assertStringContainsString('100,000 تومان', $ask, 'shows what there is to take');

        $noteStep = $this->type($parent, '۳۰٬۰۰۰ تومان');
        $this->assertStringContainsString('(۲ از ۲)', $noteStep);
        $this->assertStringContainsString("aresdebskip:{$r->id}", $noteStep);
        $this->assertSame(100000, (int) $r->fresh()->credit, 'nothing moves before the confirmation');

        $confirm = $this->type($parent, 'شارژ اشتباه دیروز');
        $this->assertStringContainsString('100,000 تومان ← 70,000 تومان', $confirm);
        $this->assertStringContainsString('شارژ اشتباه دیروز', $confirm);
        $this->assertStringContainsString("aresdebok:{$r->id}:30000", $confirm);
        $this->assertSame(100000, (int) $r->fresh()->credit);

        $sent = $this->sent($parent, "aresdebok:{$r->id}:30000");

        $this->assertSame(70000, (int) $r->fresh()->credit);
        $row = ResellerTransaction::where('reseller_id', $r->id)->sole();
        $this->assertSame(-30000, $row->amount);
        $this->assertSame('adjustment', $row->type);
        $this->assertSame(70000, $row->balance_after);
        $this->assertStringContainsString('شارژ اشتباه دیروز', (string) $row->description);

        $audit = AuditLog::where('action', 'reseller.credit_deducted')->sole();
        $this->assertSame(self::OWNER, (int) $audit->actor_id);
        $this->assertSame(30000, (int) $audit->changes['amount']);

        $notice = collect($sent)->first(fn (array $m) => $m['method'] === 'sendMessage'
            && (string) ($m['data']['chat_id'] ?? '') === (string) $user->telegram_id);
        $this->assertNotNull($notice, 'the reseller is told');
        $this->assertStringContainsString('30,000 تومان از اعتبار نمایندگی شما کسر شد', $notice['data']['text']);
        $this->assertStringContainsString('شارژ اشتباه دیروز', $notice['data']['text']);
        $this->assertStringContainsString('70,000 تومان', $notice['data']['text']);

        $this->assertArrayNotHasKey('resdebit_wizard', $this->owner($parent)->meta ?? [], 'the bag is gone');
    }

    public function test_the_reason_can_be_skipped(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 50000);

        $this->tap($parent, "aresdebit:{$r->id}");
        $this->type($parent, '20000');
        $confirm = $this->tap($parent, "aresdebskip:{$r->id}");
        $this->assertStringContainsString('بدون توضیح', $confirm);
        $this->tap($parent, "aresdebok:{$r->id}:20000");

        $this->assertSame(30000, (int) $r->fresh()->credit);
        $this->assertSame('کسر اعتبار توسط مدیر', ResellerTransaction::where('reseller_id', $r->id)->sole()->description);
    }

    public function test_more_than_the_balance_or_a_non_amount_is_asked_again(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 100000);

        $this->tap($parent, "aresdebit:{$r->id}");

        $reply = $this->type($parent, '150000');
        $this->assertStringContainsString('حداکثر 100,000 تومان', $reply);

        foreach (['-5000', '1.5', 'صد هزار', '0'] as $bad) {
            $this->assertStringContainsString('فقط مبلغ را به تومان', $this->type($parent, $bad), $bad);
            $this->assertSame("aresdebamt:{$r->id}", $this->owner($parent)->meta['awaiting'] ?? null, $bad);
        }

        $this->assertSame(100000, (int) $r->fresh()->credit);
        $this->assertSame(0, ResellerTransaction::count());
    }

    public function test_no_credit_or_a_debt_has_nothing_to_deduct(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 0);
        ['parent' => $p2, 'reseller' => $inDebt] = $this->world(credit: -40000);

        $this->assertStringContainsString('اعتباری برای کسر ندارد', $this->tap($parent, "aresdebit:{$r->id}"));
        $this->assertStringContainsString('اعتباری برای کسر ندارد', $this->tap($p2, "aresdebit:{$inDebt->id}"));
        $this->assertArrayNotHasKey('awaiting', array_filter($this->owner($parent)->meta ?? []));
    }

    public function test_a_sale_that_spent_the_credit_meanwhile_refuses_the_confirmation_whole(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 100000);

        $this->tap($parent, "aresdebit:{$r->id}");
        $this->type($parent, '80000');
        $this->tap($parent, "aresdebskip:{$r->id}");
        $r->forceFill(['credit' => 30000])->save();

        $reply = $this->tap($parent, "aresdebok:{$r->id}:80000");

        $this->assertStringContainsString('این مبلغ را پوشش نمی‌دهد', $reply);
        $this->assertSame(30000, (int) $r->fresh()->credit, 'not taken in part, not taken into debt');
        $this->assertSame(0, ResellerTransaction::count());
    }

    public function test_a_second_tap_on_the_confirmation_deducts_once(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 100000);

        $this->tap($parent, "aresdebit:{$r->id}");
        $this->type($parent, '10000');
        $this->tap($parent, "aresdebskip:{$r->id}");
        $this->tap($parent, "aresdebok:{$r->id}:10000");
        $again = $this->tap($parent, "aresdebok:{$r->id}:10000");

        $this->assertStringContainsString('پیام قدیمی', $again);
        $this->assertSame(90000, (int) $r->fresh()->credit);
        $this->assertSame(1, ResellerTransaction::count());
    }

    public function test_a_confirmation_for_another_figure_than_the_wizard_holds_is_refused(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 100000);

        $this->tap($parent, "aresdebit:{$r->id}");
        $this->type($parent, '10000');
        $this->tap($parent, "aresdebskip:{$r->id}");
        $this->tap($parent, "aresdebok:{$r->id}:90000");

        $this->assertSame(100000, (int) $r->fresh()->credit);
    }

    public function test_cancelling_at_any_point_returns_to_the_card_and_takes_nothing(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: 100000);

        // At the amount step.
        $this->tap($parent, "aresdebit:{$r->id}");
        $back = $this->tap($parent, 'cancel');
        $this->assertStringContainsString('🤝 نماینده', $back);
        $this->assertArrayNotHasKey('resdebit_wizard', $this->owner($parent)->meta ?? []);

        // On the confirmation, where nothing is armed any more — and without an «are you sure?».
        $this->tap($parent, "aresdebit:{$r->id}");
        $this->type($parent, '10000');
        $this->type($parent, 'دلیل');
        $back = $this->tap($parent, 'cancel');
        $this->assertStringContainsString('🤝 نماینده', $back);
        $this->assertStringNotContainsString('مطمئنید', $back);
        $this->assertArrayNotHasKey('resdebit_wizard', $this->owner($parent)->meta ?? []);

        // …and the old confirmation button is dead.
        $this->tap($parent, "aresdebok:{$r->id}:10000");
        $this->assertSame(100000, (int) $r->fresh()->credit);
        $this->assertSame(0, ResellerTransaction::count());
    }

    public function test_another_shop_or_a_customer_cannot_deduct(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world(credit: 100000);
        ['parent' => $other] = $this->world();

        $this->tap($other, "aresdebit:{$r->id}");
        $this->assertArrayNotHasKey('resdebit_wizard', $this->owner($other)->meta ?? []);

        $this->tap($parent, "aresdebit:{$r->id}", (int) $user->telegram_id);
        $this->type($parent, '10000', (int) $user->telegram_id);
        $this->tap($parent, "aresdebok:{$r->id}:10000", (int) $user->telegram_id);

        $this->assertSame(100000, (int) $r->fresh()->credit);
    }

    public function test_deduct_credit_refuses_past_the_balance_and_logs_what_it_takes(): void
    {
        ['reseller' => $r] = $this->world(credit: 5000);

        $this->assertFalse($r->deductCredit(6000, 'x'));
        $this->assertFalse($r->deductCredit(0, 'x'));
        $this->assertSame(5000, (int) $r->fresh()->credit);

        $this->assertTrue($r->deductCredit(5000, 'تسویه'));
        $this->assertSame(0, (int) $r->credit);
        $this->assertSame(-5000, ResellerTransaction::sole()->amount);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function owner(Tenant $tenant): BotUser
    {
        return BotUser::acrossTenants()->where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->sole();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->text($this->sent($tenant, $data, $from));
    }

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->text($this->dispatch($tenant, [
            'message' => [
                'message_id' => 2, 'date' => 1000, 'text' => $text,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]));
    }

    /** @return list<array{method:string,data:array<string,mixed>,raw:string}> */
    private function sent(Tenant $tenant, string $data, int $from = self::OWNER): array
    {
        return $this->dispatch($tenant, [
            'callback_query' => [
                'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    /** @return list<array{method:string,data:array<string,mixed>,raw:string}> */
    private function dispatch(Tenant $tenant, array $payload): array
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class);
        // As the webhook runs it: every query scoped to the bot the update arrived on.
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = [
                    'method' => basename($r['request']->getUri()->getPath()),
                    'data' => TelegramRequests::decode($r['request']),
                    'raw' => urldecode(TelegramRequests::raw($r['request'])),
                ];
            }
        }

        return $out;
    }

    /** @param list<array{raw:string}> $sent */
    private function text(array $sent): string
    {
        return implode("\n", array_column($sent, 'raw'));
    }
}
