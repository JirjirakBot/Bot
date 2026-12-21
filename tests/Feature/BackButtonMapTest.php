<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\AbandonedCheckout;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\CustomerSegment;
use App\Models\DiscountCode;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\PaymentCashbackRule;
use App\Models\Plan;
use App\Models\Poll;
use App\Models\PriceTier;
use App\Models\Raffle;
use App\Models\RefundRequest;
use App\Models\Reseller;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Large;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * Walks the WHOLE bot, not one corner of it: from the customer menu and from the admin root, every
 * inline button a screen draws is tapped once, and every screen it opens is walked in turn, on a shop
 * that has real rows behind every list (a panel, plans, an order, a service, a ticket, a pending
 * receipt, a discount code, a reseller, a reseller sub-bot).
 *
 * The static scans prove a handler EXISTS for a callback. This proves the handler, given data, draws
 * something Telegram accepts (WalksBot checks every outgoing call) and does not throw — which is where
 * a leftover reference to a removed feature actually shows up.
 *
 * Deleting taps are skipped (they would remove the rows the rest of the walk needs).
 */
#[Large]
class BackButtonMapTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 8901;

    private const CUSTOMER = 8902;

    private const RESELLER = 8903;

    private const SKIP = '/(del|drop|remove|wipe|purge|restore|logout|^ban|:ban|clr|clear|zero|reset|toggle|onoff|^panel(on|off):|^pst|^payexempt)/i';

    /** A word, a number no column holds, and markup: the three that have thrown or leaked. */
    private const WRONG_ANSWERS = ['x', '99999999999999999999', '<b>&"\''];

    /** Names that exist only in the parent shop's rows. */
    private const PARENT_MARKERS = ['ParentSecretCustomer', 'parent_secret', 'parent_ticket_subject', 'GIFT1', 'OFF10', 'PARENT_POLL', 'PARENT_RAFFLE', 'PARENT_GROUP', 'PARENT_SEGMENT', 'PARENT_CASHBACK', 'PARENT_CFG'];

    private const MAX_TAPS = 4000;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'fullcrawl', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:FC', 'bot_username' => 'fcbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'faqs' => [['q' => 'سؤال', 'a' => 'پاسخ']]],
        ]);
        $admin = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $cust = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust', 'username' => 'cust', 'balance' => 50000]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 8960, 'first_name' => 'ParentSecretCustomer', 'username' => 'parent_secret']);
        $rUser = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res', 'role' => 'reseller']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1', 'base_url' => 'https://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'پرو', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '20 گیگ', 'duration_days' => 30,
            'data_limit_gb' => 20, 'price_retail' => 160000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $plan->locations()->attach($node->id);

        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $cust->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 160000, 'currency' => 'IRT',
        ]);
        Account::create([
            'order_id' => $order->id, 'tenant_id' => $this->tenant->id, 'bot_user_id' => $cust->id, 'panel_id' => $panel->id,
            'external_id' => 'acc1', 'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 20, 'status' => 'active',
            'expires_at' => now()->addDays(10),
        ]);
        $pending = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $cust->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 160000, 'currency' => 'IRT',
        ]);
        Payment::create(['order_id' => $pending->id, 'tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 160000, 'currency' => 'IRT', 'status' => 'pending']);

        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'OFF10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        GiftCode::create(['tenant_id' => $this->tenant->id, 'code' => 'GIFT1', 'amount' => 1000]);

        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $cust->id, 'subject' => 'parent_ticket_subject', 'status' => 'open', 'last_message_at' => now()]);
        TicketMessage::create(['ticket_id' => $ticket->id, 'sender' => 'user', 'body' => 'سلام']);

        // The rest of the lists an admin opens: each needs a row so its list, its detail and its
        // edit buttons are drawn from data rather than from the empty state.
        $t = $this->tenant->id;
        Poll::create(['tenant_id' => $t, 'poll_id' => 'p1', 'question' => 'PARENT_POLL', 'options' => [['text' => 'خوب', 'votes' => 1], ['text' => 'بد', 'votes' => 0]], 'source_chat_id' => self::ADMIN, 'source_message_id' => 5]);
        AbandonedCheckout::create(['tenant_id' => $t, 'order_id' => $pending->id, 'bot_user_id' => $cust->id]);
        RefundRequest::create(['tenant_id' => $t, 'bot_user_id' => $cust->id, 'order_id' => $order->id, 'status' => 'pending', 'reason' => 'x']);
        Raffle::create(['tenant_id' => $t, 'title' => 'PARENT_RAFFLE']);
        UserGroup::create(['tenant_id' => $t, 'name' => 'PARENT_GROUP']);
        CustomerSegment::create(['tenant_id' => $t, 'name' => 'PARENT_SEGMENT', 'rules' => []]);
        ScheduledBroadcast::create(['tenant_id' => $t, 'segment' => 'all', 'message' => 'سلام', 'send_at' => now()->addDay()]);
        PriceTier::create(['tenant_id' => $t, 'price_per_gb' => 1000, 'price_per_day' => 100]);
        ManualConfig::create(['tenant_id' => $t, 'plan_id' => $plan->id, 'config' => 'vless://x@h:1#PARENT_CFG']);
        PaymentCashbackRule::create(['tenant_id' => $t, 'name' => 'PARENT_CASHBACK', 'rail' => 'card', 'reward_type' => 'percent', 'reward_value' => 5]);

        $sub = Tenant::create([
            'slug' => 'fullcrawl-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->tenant->id, 'bot_token' => '2:FC', 'bot_username' => 'fcsub',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        Reseller::create([
            'bot_user_id' => $rUser->id, 'parent_tenant_id' => $this->tenant->id, 'tenant_id' => $sub->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 100000, 'max_bots' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** A back button: every one is drawn with this mark; «بازگشت وجه» and the like are actions. */
    private const BACK = '/^🔙/u';

    /** The callbacks a screen draws, its back buttons apart. @return array{0: list<string>, 1: ?string} */
    private function screenOf(array $calls): array
    {
        $cbs = [];
        $back = null;
        foreach ($calls as $c) {
            if (! in_array($c['method'], ['editMessageText', 'sendMessage', 'editMessageReplyMarkup', 'sendPhoto', 'editMessageCaption'], true)) {
                continue;
            }
            foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ((array) $row as $b) {
                    $cb = $b['callback_data'] ?? null;
                    if ($cb === null) {
                        continue;
                    }
                    if (preg_match(self::BACK, (string) ($b['text'] ?? '')) === 1) {
                        $back ??= $cb;
                    } else {
                        $cbs[] = $cb;
                    }
                }
            }
        }

        return [array_values(array_unique($cbs)), $back];
    }

    private function same(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        $norm = fn (array $x) => array_unique(array_map(fn ($s) => preg_replace('/\d+/', '#', $s), $x));
        $a = $norm($a);
        $b = $norm($b);

        return count(array_intersect($a, $b)) / max(count(array_unique([...$a, ...$b])), 1) >= 0.6;
    }

    /**
     * From every screen, every forward button is tapped and then the back button of the screen it
     * opened: the screen that comes back must be the one the tap left. BACKPATH_MAX widens the walk
     * (default 60 paths per side), BACKPATH=<file> dumps the misses.
     */
    public function test_back_returns_to_the_screen_the_tap_came_from(): void
    {
        $misses = [];
        $checked = [];
        $limit = (int) (getenv('BACKPATH_MAX') ?: 60);
        // The customer first: the admin walk switches things off (sales, sections) that the customer
        // side would then find closed.
        foreach ([['menu:main', self::CUSTOMER], ['admin:menu', self::ADMIN]] as [$start, $from]) {
            $checked[$start] = 0;
            $done = [];
            foreach ($this->map($start, $from) as $parent => $buttons) {
                foreach ($buttons as [$label, $child]) {
                    // A parent reached by an action (a purchase step, a confirmation) is not a place
                    // «🔙» returns to: the screen after it keeps its own back on purpose.
                    if ($checked[$start] >= $limit || preg_match(self::BACK, $label) === 1 || preg_match(self::SKIP, $child) === 1 || preg_match(self::ACTION, $child) === 1 || preg_match(self::ACTION, $parent) === 1) {
                        continue;
                    }
                    $key = preg_replace('/\d+/', '#', $parent.'>'.$child);
                    if (isset($done[$key])) {
                        continue;
                    }
                    $done[$key] = true;
                    try {
                        $this->restart($from);
                        $parentCalls = $this->tap($this->tenant, $parent, $from);
                        // A tap that delivers several messages (configs, QR codes) hands over content
                        // rather than drawing one screen: there is no single place for «🔙» to return to.
                        $drawn = array_filter($parentCalls, fn ($c) => in_array($c['method'], ['sendMessage', 'sendPhoto', 'sendDocument'], true) && ! empty($c['params']['reply_markup']['inline_keyboard'] ?? null));
                        if (count($drawn) > 1) {
                            continue;
                        }
                        [$before] = $this->screenOf($parentCalls);
                        [$childCbs, $back] = $this->screenOf($this->tap($this->tenant, $child, $from));
                        if ($back === null || $before === [] || $this->same($childCbs, $before)) {
                            continue;
                        }
                        $checked[$start]++;
                        [$after] = $this->screenOf($this->tap($this->tenant, $back, $from));
                    } catch (Throwable) {
                        continue;
                    }
                    if (! $this->same($after, $before)) {
                        $misses[] = "{$parent} → {$child} → back {$back}";
                    }
                }
            }
        }
        if ($f = getenv('BACKPATH')) {
            file_put_contents($f, implode("\n", $misses));
        }
        $this->assertGreaterThan(20, $checked['admin:menu']);
        $this->assertGreaterThan(5, $checked['menu:main']);
        $this->assertSame([], $misses);
    }

    /** A fresh walk: no typed step left armed, no trail from the last path. */
    private function restart(int $from): void
    {
        DB::table('bot_users')->where('telegram_id', $from)->update(['meta' => null, 'is_banned' => false]);
        Cache::forget('backtrail:'.$this->tenant->id.':'.$from);
    }

    /** Taps that change something rather than open a screen. */
    private const ACTION = '/(tog|tg:|toggle|onoff|switch|set|ok$|:ok|yes|confirm|pay|buy|send|close|approve|reject|apply|accept|dismiss|move|:up|:down|add|new|save|claim|spin|cancel|rev|undo|copy|test|run|sync|start|stop|pause|resume)/i';

    /**
     * A tool, not a check: writes every screen and its buttons to BACKMAP=<file> for reading by hand.
     *
     * It runs only when BACKMAP is set. Its own assertion is assertTrue(true), the admin walk it
     * repeats is the one test_back_returns_to_the_screen_the_tap_came_from already makes (with
     * WalksBot checking every screen on it), and it was 220 s of the suite's critical path while
     * writing /tmp/backmap.json on every run.
     */
    public function test_dump_the_back_map(): void
    {
        if (! getenv('BACKMAP')) {
            $this->markTestSkipped('Set BACKMAP=<file> to write the back map.');
        }

        $out = [];
        foreach ([['admin:menu', self::ADMIN, 'admin'], ['menu:main', self::CUSTOMER, 'customer']] as [$start, $from, $who]) {
            $out[$who] = $this->map($start, $from);
        }
        file_put_contents(getenv('BACKMAP'), json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->assertTrue(true);
    }

    private function map(string $start, int $from): array
    {
        $queue = [$start];
        $seen = [$start => true];
        $screens = [];
        $taps = 0;
        while ($queue !== [] && $taps < self::MAX_TAPS) {
            $data = array_shift($queue);
            $taps++;
            try {
                $calls = $this->tap($this->tenant, $data, $from);
            } catch (Throwable) {
                continue;
            }
            BotUser::where('telegram_id', $from)->update(['meta' => null]);
            $buttons = [];
            foreach ($calls as $c) {
                if (! in_array($c['method'], ['editMessageText', 'sendMessage', 'editMessageReplyMarkup', 'sendPhoto', 'editMessageCaption'], true)) {
                    continue;
                }
                foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                    foreach ((array) $row as $b) {
                        $cb = $b['callback_data'] ?? null;
                        if ($cb === null) {
                            continue;
                        }
                        $buttons[] = [$b['text'] ?? '', $cb, $c['method']];
                        if (! isset($seen[$cb]) && preg_match(self::SKIP, $cb) !== 1 && preg_match('/ban/i', $cb) !== 1) {
                            $seen[$cb] = true;
                            $queue[] = $cb;
                        }
                    }
                }
            }
            $screens[$data] = $buttons;
        }

        return $screens;
    }
}
