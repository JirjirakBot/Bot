<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\UserCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «👥 کاربر اضافه بعد از خرید» — a seller's own switch for raising the count of a running service:
 * on every service with a finite count (the default, unchanged for shops that never open it), only
 * on picked plans and categories, or off. Asked wherever the add-on is offered and where it is billed.
 */
class ExtraUsersAfterPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 700;

    private Tenant $tenant;

    private Panel $panel;

    private Category $parent;

    private Category $child;

    private Plan $unlimited;

    private Plan $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'xu', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:XU', 'bot_username' => 'xubot', 'webhook_secret' => 'xu',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_user' => 70000],
        ]);
        foreach ([self::ADMIN, self::CUSTOMER] as $tid) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $tid, 'first_name' => 'U'.$tid]);
        }
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'pasarguard', 'name' => 'PG', 'base_url' => 'http://pg.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->parent = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'نامحدودها', 'is_visible' => true]);
        $this->child = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'دو ماهه', 'is_visible' => true, 'parent_id' => $this->parent->id]);
        $elsewhere = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'حجمی', 'is_visible' => true]);
        $this->unlimited = $this->plan('یک کاربر', $this->child, 1);
        $this->other = $this->plan('ده گیگ', $elsewhere, 2, 10);
    }

    private function plan(string $name, Category $category, int $ip, int $gb = 0): Plan
    {
        return Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name, 'duration_days' => 30,
            'data_limit_gb' => $gb, 'protocols' => ['vless'], 'ip_limit' => $ip, 'price_retail' => 240000,
            'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function service(?Plan $plan, ?int $ip = 1): Account
    {
        $user = BotUser::where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id, 'panel_id' => $this->panel->id,
            'external_id' => 'u'.$order->id, 'status' => 'active', 'data_limit_gb' => 0, 'ip_limit' => $ip, 'expires_at' => now()->addDays(20),
        ]);
    }

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $who = ['id' => $from, 'is_bot' => false, 'first_name' => 'A'];
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $who,
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => $who],
        ]]));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= isset($r['request']) ? TelegramRequests::raw($r['request'])."\n" : '';
        }
        $this->tenant->refresh();

        return $out;
    }

    /** The JSON bodies with their Persian unescaped, to match sentences against. */
    private function readable(string $raw): string
    {
        return (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn (array $m) => mb_chr((int) hexdec($m[1])), $raw);
    }

    /** Offered on the service menu and billable — both, or neither. */
    private function assertSells(bool $expected, Account $account, string $why): void
    {
        $account = $account->fresh();
        $user = BotUser::where('telegram_id', self::CUSTOMER)->firstOrFail();
        $this->assertSame($expected, str_contains($this->tap("svcmore:{$account->id}").$this->tap("svc:{$account->id}"), "svcusers:{$account->id}"), "menu: {$why}");
        $order = app(ServiceTopUpScreen::class)->mintUsersOrder($this->tenant, $account, $user, 1);
        $this->assertSame($expected ? 70000 : null, $order ? (int) $order->amount : null, "invoice: {$why}");
    }

    public function test_a_shop_that_never_opened_the_screen_sells_as_before(): void
    {
        $this->assertSells(true, $this->service($this->unlimited), 'an unlimited-volume plan with a user cap');
        $this->assertSells(true, $this->service(null), 'a service on no plan');
        $this->assertSells(false, $this->service($this->unlimited, 0), 'no cap: nothing to raise');
        $this->assertSells(false, $this->service($this->unlimited, null), 'unknown cap: nothing to raise');
    }

    public function test_off_closes_it_everywhere_even_from_an_old_button(): void
    {
        $account = $this->service($this->unlimited);
        $this->tap('ucntafter:off', self::ADMIN);
        $this->assertSame('off', UserCount::settings($this->tenant)['after']);
        $this->assertSells(false, $account, 'switched off');

        $before = Order::count();
        $this->assertStringContainsString(ServiceTopUpScreen::USERS_OFF, $this->readable($this->tap("svcusers:{$account->id}")));
        $this->tap("svcusersset:{$account->id}:2");
        $this->assertSame($before, Order::count(), 'a button drawn earlier bills nobody');
        $this->assertSame(1, AuditLog::where('action', 'user_count.after_changed')->count());

        $this->tap('ucntafter:all', self::ADMIN);
        $this->assertSells(true, $account, 'back on');
    }

    public function test_picked_covers_only_the_picked_plans(): void
    {
        $mine = $this->service($this->unlimited);
        $volume = $this->service($this->other, 2);
        $this->tap('ucntafter:picked', self::ADMIN);
        $this->assertSells(false, $mine, 'nothing picked yet means nobody, not everybody');

        $this->tap("ucntapt:{$this->unlimited->id}:0", self::ADMIN);
        $this->assertSells(true, $mine, 'its plan is picked');
        $this->assertSells(false, $volume, 'its plan is not');
        $this->assertSells(false, $this->service(null), 'a trial or custom build is on no plan');

        $this->tap("ucntapt:{$this->unlimited->id}:0", self::ADMIN);
        $this->assertSells(false, $mine, 'unpicking the last plan closes it, it does not open the shop');
    }

    public function test_a_picked_category_covers_the_plans_inside_its_subcategories(): void
    {
        $mine = $this->service($this->unlimited);
        $volume = $this->service($this->other, 2);
        $this->tap('ucntafter:picked', self::ADMIN);
        $this->assertStringContainsString("ucntact:{$this->parent->id}:0", $this->tap('ucntac:0', self::ADMIN), 'a parent of a limited plan is listed');
        $this->tap("ucntact:{$this->parent->id}:0", self::ADMIN);

        $this->assertSame([$this->parent->id], UserCount::settings($this->tenant)['after_cats']);
        $this->assertSells(true, $mine, 'its plan sits in a subcategory of the picked one');
        $this->assertSells(false, $volume, 'another category');
        $this->assertSells(true, $this->service($this->plan('تازه', $this->child, 3), 3), 'a plan made later is covered too');
    }

    public function test_the_pick_follows_the_plan_the_service_is_on_now(): void
    {
        $account = $this->service($this->other, 2);
        UserCount::save($this->tenant, ['after' => UserCount::AFTER_PICKED, 'after_plans' => [$this->unlimited->id]]);
        $this->assertSells(false, $account, 'sold on a plan that is not picked');
        $account->update(['plan_id' => $this->unlimited->id]);
        $this->assertSells(true, $account, 'renewed onto the picked plan');
    }

    public function test_the_lists_hold_only_plans_with_a_user_cap(): void
    {
        $free = $this->plan('بدون سقف', Category::create(['tenant_id' => $this->tenant->id, 'name' => 'آزاد', 'is_visible' => true]), 0);
        $plans = $this->tap('ucntap:0', self::ADMIN);
        $this->assertStringContainsString("ucntapt:{$this->unlimited->id}:0", $plans);
        $this->assertStringNotContainsString("ucntapt:{$free->id}:0", $plans);
        $this->assertStringNotContainsString("ucntact:{$free->category_id}:0", $this->tap('ucntac:0', self::ADMIN));

        $this->tap("ucntapt:{$free->id}:0", self::ADMIN);
        $this->tap("ucntact:{$free->category_id}:0", self::ADMIN);
        $this->assertSame([[], []], [UserCount::settings($this->tenant)['after_plans'], UserCount::settings($this->tenant)['after_cats']], 'a crafted tap picks neither');
    }

    public function test_the_screen_says_when_no_price_hides_the_button(): void
    {
        $warning = 'تا قیمت نگذارید این دکمه به هیچ مشتری نشان داده نمی‌شود';
        $this->assertStringNotContainsString($warning, $this->readable($this->tap('ucntafter', self::ADMIN)));
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['price_per_user' => 0])]);
        $this->assertStringContainsString($warning, $this->readable($this->tap('ucntafter', self::ADMIN)));
        $this->assertSells(false, $this->service($this->unlimited), 'no price');
    }

    public function test_the_other_user_count_settings_survive_a_change_here(): void
    {
        UserCount::save($this->tenant, ['custom' => true, 'plans' => [$this->other->id]]);
        $this->tap('ucntafter:off', self::ADMIN);
        $this->tap('ucntbuy', self::ADMIN);
        $s = UserCount::settings($this->tenant);
        $this->assertSame([true, true, [$this->other->id], 'off'], [$s['custom'], $s['buy'], $s['plans'], $s['after']]);
    }

    public function test_a_customer_cannot_flip_it(): void
    {
        $this->tap('ucntafter:off');
        $this->tap("ucntapt:{$this->unlimited->id}:0");
        $this->tap("ucntact:{$this->parent->id}:0");
        $s = UserCount::settings($this->tenant);
        $this->assertSame(['all', [], []], [$s['after'], $s['after_plans'], $s['after_cats']]);
    }
}
