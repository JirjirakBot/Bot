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
class FullBotCrawlTest extends TestCase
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

    public function test_the_admin_walk_from_the_root(): void
    {
        $this->assertClean($this->crawl(['admin:menu'], self::ADMIN), 60, 40);
    }

    public function test_the_customer_walk_from_the_menu(): void
    {
        $this->assertClean($this->crawl(['menu:main'], self::CUSTOMER), 15);
    }

    /**
     * A reseller's own bot, walked as the reseller (its admin): every screen of its admin panel, with the
     * parent shop's customers, tickets, codes and money sitting in the same database. None of it may
     * be drawn — a reseller administers their own shop, never the one above it.
     */
    public function test_a_reseller_bots_admin_walk_never_shows_the_parent_shops_data(): void
    {
        $sub = Tenant::where('slug', 'fullcrawl-sub')->first();
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'ResAdmin']);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8950, 'first_name' => 'OwnCustomer']);

        $r = $this->crawl(['admin:menu'], self::RESELLER, $sub, self::PARENT_MARKERS);
        $this->assertClean($r, 15);
    }

    /**
     * Forced browsing: every button the shop's admin was ever offered, replayed by somebody who was
     * never offered it — the reseller's own bot (a different shop, ids and all), and an ordinary
     * customer. A callback is just a string anyone can edit, so the screen behind it has to refuse on
     * its own, and nothing of the parent shop's may come back in the answer.
     */
    public function test_replaying_the_admins_buttons_as_a_reseller_bot_or_a_customer_leaks_nothing(): void
    {
        $sub = Tenant::where('slug', 'fullcrawl-sub')->first();
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'ResAdmin']);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'SubCustomer']);

        $walk = $this->crawl(['admin:menu'], self::ADMIN);
        $taps = array_values(array_filter($walk['visited'], fn (string $d) => preg_match('/\d/', $d) === 1 || str_starts_with($d, 'admin:')));
        $this->assertGreaterThan(200, count($taps));
        $taps = array_slice($taps, 0, 600);   // breadth-first: the doors nearest the root, which is where ids are first handed out

        $leaks = [];
        foreach ([[$sub, self::RESELLER, 'reseller bot admin'], [$this->tenant, self::CUSTOMER, 'customer'], [$sub, self::CUSTOMER, 'sub-bot customer']] as [$tenant, $who, $label]) {
            foreach ($taps as $data) {
                try {
                    $calls = $this->tap($tenant, $data, $who);
                } catch (Throwable $e) {
                    $leaks[] = "{$label} ← {$data}: threw ".get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 160);

                    continue;
                }
                $shown = '';
                foreach ($calls as $c) {
                    $shown .= ' '.($c['params']['text'] ?? $c['params']['caption'] ?? '');
                    foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                        foreach ((array) $row as $b) {
                            $shown .= ' '.($b['text'] ?? '');
                        }
                    }
                }
                foreach (self::PARENT_MARKERS as $marker) {
                    if (str_contains($shown, $marker)) {
                        $leaks[] = "{$label} ← {$data} shows «{$marker}»";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($leaks)), "Forced browsing got through:\n".implode("\n", array_slice(array_unique($leaks), 0, 40)));
    }

    public function test_the_reseller_walk_from_the_menu(): void
    {
        $this->assertClean($this->crawl(['menu:main'], self::RESELLER), 10);
    }

    private function assertClean(array $r, int $minTaps, int $minSteps = 0): void
    {
        $this->assertSame([], $r['errors'], "Taps that threw:\n".implode("\n", $r['errors']));
        $this->assertSame([], $r['leaks'], "Another shop's data shown:\n".implode("\n", $r['leaks']));
        $this->assertSame([], $r['unhandled'], "Buttons no handler is registered for:\n".implode("\n", $r['unhandled']));
        $this->assertSame([], $r['silent'], "Taps nobody answered:\n".implode("\n", $r['silent']));
        $this->assertSame([], $r['stale'], "Fresh buttons that answered «not found»:\n".implode("\n", $r['stale']));
        $this->assertGreaterThan($minTaps, $r['taps'], 'the walk actually walked');
        $this->assertGreaterThanOrEqual($minSteps, count($r['steps']), 'the walk reached typed steps');
    }

    /**
     * Carry a wizard on past its first question: answer with something plausible, and every NEW kind
     * of step it reaches gets the same wrong answers. Second and third questions are where the
     * half-built state lives, and where a first-step-only walk is blind.
     */
    private function followWizard(Tenant $as, int $from, array $meta, array &$r): void
    {
        $plausible = ['5', 'test', '100'];
        $seen = [strtok((string) $meta['awaiting'], ':') => true];
        for ($depth = 0; $depth < 5; $depth++) {
            $answer = $plausible[$depth % 3];
            try {
                $this->say($as, $answer, $from);
            } catch (Throwable $e) {
                $r['errors'][] = "«{$meta['awaiting']}» ← «{$answer}» (step {$depth}): ".get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 200);

                return;
            }
            $now = BotUser::where('telegram_id', $from)->value('meta');
            $now = is_string($now) ? json_decode($now, true) : $now;
            $key = strtok((string) ($now['awaiting'] ?? ''), ':');
            if ($key === '' || $key === false || isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $r['steps'][$key] ??= true;
            foreach (self::WRONG_ANSWERS as $input) {
                BotUser::where('telegram_id', $from)->update(['meta' => json_encode($now)]);
                try {
                    $this->say($as, $input, $from);
                } catch (Throwable $e) {
                    $r['errors'][] = "«{$meta['awaiting']}» then «{$key}» ← ".json_encode($input, JSON_UNESCAPED_UNICODE).': '.get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 200);
                }
            }
            BotUser::where('telegram_id', $from)->update(['meta' => json_encode($now)]);
        }
    }

    /** @return array{steps:array<string,bool>,taps:int,errors:list<string>,silent:list<string>,stale:list<string>,unhandled:list<string>,leaks:list<string>} */
    private function crawl(array $starts, int $from, ?Tenant $as = null, array $forbidden = []): array
    {
        $as ??= $this->tenant;
        $queue = array_map(fn (string $s) => [$s, '(start)'], $starts);
        $seen = array_fill_keys($starts, true);
        $r = ['taps' => 0, 'errors' => [], 'silent' => [], 'stale' => [], 'unhandled' => [], 'leaks' => [], 'steps' => [], 'visited' => []];

        while ($queue !== [] && $r['taps'] < self::MAX_TAPS) {
            [$data, $parent] = array_shift($queue);
            $r['taps']++;
            $r['visited'][] = $data;

            try {
                $calls = $this->tap($as, $data, $from);
            } catch (Throwable $e) {
                $r['errors'][] = "{$data} (from {$parent}): ".get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 220);

                continue;
            }

            if ($calls === []) {
                $r['silent'][] = "{$data} (from {$parent})";

                continue;
            }

            // The tap opened a typed step. Answer it wrong, the ways a person does, from the very state
            // the bot just armed (its payload and wizard bag included), and put the state back each time.
            $meta = BotUser::where('telegram_id', $from)->value('meta');
            $meta = is_string($meta) ? json_decode($meta, true) : $meta;
            // Once per kind of step (the part before the first colon): the same step armed for another
            // plan or another panel runs the same code.
            if (is_array($meta) && ! empty($meta['awaiting']) && ! isset($r['steps'][strtok((string) $meta['awaiting'], ':')])) {
                $r['steps'][strtok((string) $meta['awaiting'], ':')] = true;
                foreach (self::WRONG_ANSWERS as $input) {
                    BotUser::where('telegram_id', $from)->update(['meta' => json_encode($meta)]);
                    try {
                        $this->say($as, $input, $from);
                    } catch (Throwable $e) {
                        $r['errors'][] = "{$data} → «{$meta['awaiting']}» ← ".json_encode($input, JSON_UNESCAPED_UNICODE).': '.get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 200);
                    }
                }
                BotUser::where('telegram_id', $from)->update(['meta' => json_encode($meta)]);
                $this->followWizard($as, $from, $meta, $r);
                BotUser::where('telegram_id', $from)->update(['meta' => json_encode($meta)]);
            }

            foreach ($calls as $c) {
                $shown = (string) ($c['params']['text'] ?? $c['params']['caption'] ?? '');
                foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $krow) {
                    foreach ((array) $krow as $kb) {
                        $shown .= ' '.($kb['text'] ?? '');
                    }
                }
                foreach ($forbidden as $secret) {
                    if (str_contains($shown, $secret)) {
                        $r['leaks'][] = "{$data} (from {$parent}) shows «{$secret}»";
                    }
                }
                // A callback nothing is registered for falls through to the generic «/start» answer.
                if ($c['method'] === 'sendMessage' && str_contains((string) ($c['params']['text'] ?? ''), 'برای شروع دستور')) {
                    $r['unhandled'][] = "{$data} (from {$parent})";
                }
                if ($c['method'] === 'answerCallbackQuery' && preg_match('/پیدا نشد|قدیمی|دیگر وجود ندارد|وجود ندارد/u', (string) ($c['params']['text'] ?? '')) === 1) {
                    $r['stale'][] = "{$data} (from {$parent}): ".($c['params']['text'] ?? '');
                }
                foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                    foreach ((array) $row as $b) {
                        $next = $b['callback_data'] ?? null;
                        if ($next === null || isset($seen[$next]) || preg_match(getenv('CRAWL_SKIP') ?: self::SKIP, $next) === 1) {
                            continue;
                        }
                        $seen[$next] = true;
                        $queue[] = [$next, $data];
                    }
                }
            }
        }

        if (getenv('CRAWL_DUMP')) {
            file_put_contents(getenv('CRAWL_DUMP').'-'.$from.'.json', json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        foreach (['errors', 'silent', 'stale', 'unhandled', 'leaks'] as $k) {
            $r[$k] = array_values(array_unique($r[$k]));
        }

        return $r;
    }
}
