<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\TopUpTier;
use App\Support\TopUpPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Brackets on «افزایش حجم» and «افزایش زمان»: from N units the unit price drops for the whole
 * purchase. With no brackets (the default) the one flat price applies, exactly as before.
 */
class TopUpBracketsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    private Account $account;

    private BotUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'tb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:TB', 'bot_username' => 'tbbot',
            'branding' => ['admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 701, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1', 'status' => 'active', 'data_limit_gb' => 50, 'expires_at' => now()->addDays(10),
        ])->fresh();
    }

    private function bracket(string $kind, int $min, int $price): void
    {
        TopUpTier::create(['tenant_id' => $this->tenant->id, 'kind' => $kind, 'min_qty' => $min, 'unit_price' => $price]);
    }

    public function test_with_no_brackets_the_flat_price_applies_at_every_quantity(): void
    {
        $this->assertSame(5000, TopUpPrice::perGbFor($this->tenant, 1, $this->account));
        $this->assertSame(500000, TopUpPrice::gbTotal($this->tenant, 100, $this->account));
        $this->assertSame(30000, TopUpPrice::daysTotal($this->tenant, 30, $this->account));
    }

    public function test_the_highest_bracket_at_or_below_the_quantity_prices_the_whole_purchase(): void
    {
        $this->bracket('gb', 20, 4500);
        $this->bracket('gb', 100, 3500);

        $this->assertSame(5000, TopUpPrice::perGbFor($this->tenant, 19, $this->account));
        $this->assertSame(4500, TopUpPrice::perGbFor($this->tenant, 20, $this->account), 'a bracket includes its own minimum');
        $this->assertSame(4500, TopUpPrice::perGbFor($this->tenant, 99, $this->account));
        $this->assertSame(350000, TopUpPrice::gbTotal($this->tenant, 100, $this->account));
        $this->assertSame(5000, TopUpPrice::perDayFor($this->tenant, 100, $this->account) * 5, 'the days price is a separate set: 1 000 flat');
    }

    public function test_a_servers_own_price_outranks_the_brackets(): void
    {
        $this->bracket('gb', 10, 1000);
        $this->account->panel->update(['price_per_gb' => 3000]);

        $this->assertSame(3000, TopUpPrice::perGbFor($this->tenant, 50, $this->account->fresh()));
    }

    public function test_the_screens_price_follows_the_bracket_for_the_buyer(): void
    {
        $this->bracket('gb', 50, 4000);
        $this->bracket('days', 30, 800);
        $screen = app(ServiceTopUpScreen::class);

        $this->assertSame(10 * 5000, $screen->volumePrice($this->tenant, $this->account, $this->user, 10));
        $this->assertSame(50 * 4000, $screen->volumePrice($this->tenant, $this->account, $this->user, 50));
        $this->assertSame(30 * 800, $screen->daysPrice($this->tenant, $this->account, $this->user, 30));
        $this->assertSame(10 * 1000, $screen->daysPrice($this->tenant, $this->account, $this->user, 10));
    }

    public function test_one_shops_brackets_never_price_another_shop(): void
    {
        $this->bracket('gb', 1, 100);
        $other = Tenant::create([
            'slug' => 'tb2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:TB2', 'bot_username' => 'tb2bot', 'branding' => ['price_per_gb' => 7000],
        ]);

        $this->assertSame(7000, TopUpPrice::perGbFor($other, 500));
    }

    public function test_the_customer_screen_lists_the_brackets(): void
    {
        $this->bracket('gb', 50, 4000);

        $out = $this->tap("svctraffic:{$this->account->id}", 701);

        $this->assertStringContainsString('هر گیگ 4,000 تومان', $out);
        $this->assertStringContainsString('هر روز', $this->tap("svcaddtime:{$this->account->id}", 701), 'and the days screen still draws');
    }

    // ── the admin screen ────────────────────────────────────────────────

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_admin_adds_a_bracket_and_the_same_size_replaces_it(): void
    {
        $this->assertStringContainsString('admin:tptiers', $this->tap('admin:values'));

        $this->tap('tpbrkadd:gb');
        $this->type('50');
        $this->type('4000');
        $this->assertSame(1, TopUpTier::where('kind', 'gb')->count());
        $this->assertSame(4000, (int) TopUpTier::first()->unit_price);

        $this->tap('tpbrkadd:gb');
        $this->type('50');
        $this->type('3800');
        $this->assertSame(1, TopUpTier::where('kind', 'gb')->count(), 'one answer per size');
        $this->assertSame(3800, (int) TopUpTier::first()->unit_price);
        $this->assertSame(2, AuditLog::where('action', 'topup_tier.set')->count());
    }

    public function test_bad_input_is_refused_and_creates_nothing(): void
    {
        $this->tap('tpbrkadd:days');
        $this->type('0');
        $this->type('abc');
        $this->assertSame(0, TopUpTier::count());

        $this->type('30');
        $this->type('xyz');
        $this->assertSame(0, TopUpTier::count());
    }

    public function test_deleting_a_bracket_asks_first_and_then_removes_it(): void
    {
        $this->bracket('gb', 50, 4000);
        $id = TopUpTier::first()->id;

        $this->assertStringContainsString("tpbrkdelask:{$id}", $this->tap('admin:tptiers'));
        $this->assertSame(1, TopUpTier::count());

        $ask = $this->tap("tpbrkdelask:{$id}");
        $this->assertStringContainsString("tpbrkdel:{$id}", $ask);
        $this->assertSame(1, TopUpTier::count(), 'asking deletes nothing');

        $this->tap("tpbrkdel:{$id}");
        $this->assertSame(0, TopUpTier::count());
    }

    public function test_a_customer_cannot_manage_brackets_and_cannot_delete_another_shops(): void
    {
        $this->bracket('gb', 50, 4000);
        $id = TopUpTier::first()->id;

        $this->tap("tpbrkdel:{$id}", 701);
        $this->tap('tpbrkadd:gb', 701);
        $this->type('10', 701);
        $this->type('1', 701);

        $this->assertSame(1, TopUpTier::count());
        $this->assertSame(4000, (int) TopUpTier::first()->unit_price);
    }
}
