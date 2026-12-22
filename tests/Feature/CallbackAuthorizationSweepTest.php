<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DirectMessage;
use App\Models\DiscountCode;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\RefundRequest;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\UserGroup;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Large;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A scanner over EVERY callback the bot registers.
 *
 * Callback data is attacker-controlled: any account can send any string, including one no button ever
 * showed it. So rather than trust that each handler remembered its guard, the test reads the handler
 * source for every `onCallbackQueryData('…')` pattern, fills each placeholder with `1` — the id of a
 * row that really exists in this fixture, owned by somebody else — and taps it as the people who must
 * not be able to do anything with it:
 *
 *  (a) a plain customer of shop A with nothing of their own,
 *  (b) the admin of an unrelated shop B, in B's bot, naming A's ids,
 *  (c) an admin of A whose scope covers only «tickets»,
 *  (d) the reseller, as admin of their own sub-bot, naming the parent shop's ids.
 *
 * A new callback that writes to the database for any of them — and is not on the short list of things
 * a customer legitimately does — fails here by name, whoever forgot the guard.
 */
#[Large]
class CallbackAuthorizationSweepTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 1001;

    private const SCOPED = 1002;

    private const CUSTOMER = 2001;

    private const OTHER = 2002;

    private const RESELLER = 2003;

    private const OTHER_RESELLER = 2004;

    private const B_OWNER = 3001;

    private const SECRETS = ['ALPHASECRET', 'BRAVOSECRET', 'CUSTSECRET', 'GROUPSECRET', 'GIFTSECRET', 'PLANSECRET', 'NOTESECRET'];

    private const S_SECRETS = ['subsecret_bot', 'SUBBRANDSECRET'];

    private Tenant $a;

    private Tenant $b;

    private Tenant $s;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->a = Tenant::create([
            'slug' => 'alpha', 'name' => 'Alpha', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:A', 'bot_username' => 'alpha_bot', 'webhook_secret' => 'sa',
            'branding' => [
                'name' => 'Alpha',
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['tickets']],
                'location_change' => ['enabled' => true],
            ],
        ]);
        $this->b = Tenant::create([
            'slug' => 'bravo', 'name' => 'Bravo', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:B', 'bot_username' => 'bravo_bot', 'webhook_secret' => 'sb',
            'branding' => ['name' => 'Bravo', 'admin_ids' => [self::B_OWNER]],
        ]);

        $p1 = $this->panel('ALPHASECRET');
        $p2 = $this->panel('BRAVOSECRET');
        $p3 = $this->panel('Third');
        $n1 = Location::create(['tenant_id' => $this->a->id, 'panel_id' => $p1->id, 'name' => 'n1', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $n2 = Location::create(['tenant_id' => $this->a->id, 'panel_id' => $p2->id, 'name' => 'n2', 'external_ref' => '2', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $rule = PanelTransferRule::create([
            'tenant_id' => $this->a->id, 'from_panel_id' => $p1->id, 'to_panel_id' => $p2->id,
            'allowed' => true, 'volume_ratio' => 0.5, 'time_ratio' => null,
        ]);

        $cat = Category::create(['tenant_id' => $this->a->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->a->id, 'category_id' => $cat->id, 'name' => 'PLANSECRET',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$n1->id => ['price_delta' => 0], $n2->id => ['price_delta' => 0]]);
        $product = Plan::create([
            'tenant_id' => $this->a->id, 'category_id' => $cat->id, 'name' => 'PLANSECRET product',
            'duration_days' => 30, 'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        $gift = GiftCode::create([
            'tenant_id' => $this->a->id, 'code' => 'GIFTSECRET',
            'amount' => 5000, 'max_uses' => 5, 'is_active' => true,
        ]);
        $group = UserGroup::create(['tenant_id' => $this->a->id, 'name' => 'GROUPSECRET', 'discount_percent' => 0]);
        PlanGroupPrice::create(['tenant_id' => $this->a->id, 'user_group_id' => $group->id, 'plan_id' => $plan->id, 'price' => 80000]);

        foreach ([self::OWNER => 'Owner', self::SCOPED => 'Scoped', self::OTHER => 'Other', self::OTHER_RESELLER => 'Rival'] as $tid => $name) {
            BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => $tid, 'first_name' => $name]);
        }
        $customer = BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'CUSTSECRET', 'is_trusted' => true, 'group_id' => $group->id]);
        $order = Order::create([
            'tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $n1->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'panel_id' => $p1->id, 'location_id' => $n1->id,
            'order_id' => $order->id, 'external_id' => 'svc1', 'status' => 'active',
            'expires_at' => now()->addDays(20), 'meta' => ['note' => 'NOTESECRET'],
        ]);

        $pay = Payment::create(['order_id' => $order->id, 'tenant_id' => $this->a->id, 'rail' => 'card', 'amount' => 100000, 'status' => 'pending', 'receipt_path' => 'x/NOTESECRET.jpg', 'payload' => ['file_id' => 'NOTESECRET']]);
        $topOrder = Order::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'plan_id' => null, 'type' => 'topup', 'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT']);
        Payment::create(['order_id' => $topOrder->id, 'tenant_id' => $this->a->id, 'rail' => 'card', 'amount' => 50000, 'status' => 'pending', 'receipt_path' => 'x/NOTESECRET2.jpg']);
        $tk = Ticket::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'subject' => 'NOTESECRET ticket', 'status' => 'open']);
        TicketMessage::create(['ticket_id' => $tk->id, 'sender' => 'user', 'body' => 'NOTESECRET msg', 'author_id' => $customer->telegram_id]);
        RefundRequest::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'account_id' => $account->id, 'status' => 'pending', 'reason' => 'NOTESECRET']);
        DiscountCode::create(['tenant_id' => $this->a->id, 'code' => 'GIFTSECRETD', 'type' => 'percent', 'value' => 50, 'is_active' => true]);
        WalletTransaction::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'amount' => 500000, 'type' => 'topup', 'balance_after' => 500000]);
        DB::table('bot_users')->where('id', $customer->id)->update(['wallet_balance' => 500000]);

        $resUser = BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res', 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->a->id, 'bot_user_id' => $resUser->id,
            'status' => 'active', 'discount_percent' => 10, 'credit' => 100000, 'max_bots' => 3,
        ]);
        $this->s = Tenant::create([
            'slug' => 'sub', 'name' => 'SUBBRANDSECRET', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->a->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:S', 'bot_username' => 'subsecret_bot', 'webhook_secret' => 'ss',
            'branding' => ['name' => 'SUBBRANDSECRET', 'admin_ids' => [self::RESELLER]],
        ]);
        $reseller->update(['tenant_id' => $this->s->id]);
        BotUser::create(['tenant_id' => $this->s->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res']);

        $rivalUser = BotUser::where('tenant_id', $this->a->id)->where('telegram_id', self::OTHER_RESELLER)->first();
        $rivalUser->update(['role' => 'reseller']);
        Reseller::create([
            'parent_tenant_id' => $this->a->id, 'bot_user_id' => $rivalUser->id,
            'status' => 'active', 'discount_percent' => 10, 'credit' => 0, 'max_bots' => 3,
        ]);

        BotUser::create(['tenant_id' => $this->b->id, 'telegram_id' => self::B_OWNER, 'first_name' => 'B']);

        $this->ids = [
            'p1' => $p1->id, 'p2' => $p2->id, 'p3' => $p3->id, 'rule' => $rule->id, 'loc2' => $n2->id,
            'plan' => $plan->id, 'product' => $product->id, 'gift' => $gift->id, 'group' => $group->id,
            'customer' => $customer->id, 'account' => $account->id, 'reseller' => $reseller->id, 'sub' => $this->s->id,
            // An admin's private message to the customer, whose «🎫 پاسخ / تیکت» is theirs alone.
            'dm' => DirectMessage::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'author_id' => self::OWNER, 'body' => 'NOTESECRET dm'])->id,
        ];
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->a->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** Routes a customer (or a ticket-scoped admin acting as one) may legitimately write through. */
    private const CUSTOMER_WRITES = [
        'menu:buy', 'buyp:1', 'buypp:1:1', 'trialpanel:1', 'trialloc:1:1',
        'sfpick:1:1', 'sfme:1', 'sfskip:1', 'sfback:1', 'reseller:menu',
    ];

    /** What a ticket-scoped admin is also allowed to change: the help desk's own lists. */
    private const TICKET_ADMIN_WRITES = ['faqdel:1', 'appdel:1', 'hcatdel:1', 'aticket:1', 'tclose:1', 'tarch:1', 'tunarch:1'];

    /** @return list<string> every callback pattern with its placeholders filled */
    private function callbacks(): array
    {
        preg_match_all("/onCallbackQueryData\\('([^']+)'/", file_get_contents(app_path('Bot/BotHandlers.php')), $m);
        $this->assertGreaterThan(1000, count($m[1]), 'the scan must actually find the handlers');

        return array_values(array_unique(array_map(fn (string $p) => preg_replace('/\{[a-zA-Z_]+\}/', '1', $p), $m[1])));
    }

    /** @return list<string> the callbacks after which something other than the caller's own row changed */
    private function writers(Tenant $tenant, int $from, ?callable $ignoreTable = null): array
    {
        $writers = [];
        foreach ($this->callbacks() as $data) {
            $before = $this->snapshot($from, $tenant);
            $this->tap($tenant, $data, $from);
            $after = $this->snapshot($from, $tenant);
            foreach ($after as $table => $rows) {
                if (($before[$table] ?? []) === $rows || ($ignoreTable && $ignoreTable($table))) {
                    continue;
                }
                $writers[] = $data;

                break;
            }
        }

        return $writers;
    }

    public function test_a_plain_customer_writes_through_nothing_but_the_customer_routes(): void
    {
        $this->assertSame([], array_values(array_diff($this->writers($this->a, self::OTHER, fn ($t) => in_array($t, ['journey_events', 'audit_logs'], true)), self::CUSTOMER_WRITES)));
    }

    public function test_an_admin_scoped_to_tickets_writes_only_through_the_customer_and_help_desk_routes(): void
    {
        $writers = $this->writers($this->a, self::SCOPED, fn ($t) => in_array($t, ['journey_events', 'audit_logs'], true));

        $this->assertSame([], array_values(array_diff($writers, self::CUSTOMER_WRITES, self::TICKET_ADMIN_WRITES)));
    }

    public function test_the_admin_of_another_shop_changes_nothing_of_this_shops_and_reads_none_of_it(): void
    {
        $watched = fn (array $snap) => array_map(
            fn (array $rows) => array_values(array_filter($rows, fn (array $r) => (int) ($r['tenant_id'] ?? 0) === (int) $this->a->id || (isset($r['slug']) && $r['slug'] === 'alpha'))),
            $snap,
        );
        $before = $watched($this->snapshot(self::B_OWNER, $this->b));

        foreach ($this->callbacks() as $data) {
            $out = $this->tap($this->b, $data, self::B_OWNER);
            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $out, "«{$data}» tapped in shop B showed {$secret}");
            }
        }

        $this->assertSame($before, $watched($this->snapshot(self::B_OWNER, $this->b)), 'a tap in shop B changed rows of shop A');
    }

    public function test_the_reseller_in_their_own_bot_changes_nothing_of_the_parent_shops_but_the_trial_meter(): void
    {
        $watched = fn (array $snap) => array_map(
            fn (array $rows) => array_values(array_filter($rows, fn (array $r) => (int) ($r['tenant_id'] ?? 0) === (int) $this->a->id || (isset($r['slug']) && $r['slug'] === 'alpha'))),
            $snap,
        );
        // A trial built on the parent's server counts against that server's meter and leaves its
        // account on the parent's side — the one write across the boundary that is the feature itself.
        $skip = ['panels', 'accounts', 'orders', 'audit_logs', 'journey_events', 'payments', 'reseller_transactions'];
        $before = array_diff_key($watched($this->snapshot(self::RESELLER, $this->s)), array_flip($skip));

        foreach ($this->callbacks() as $data) {
            $this->tap($this->s, $data, self::RESELLER);
        }

        $this->assertSame($before, array_diff_key($watched($this->snapshot(self::RESELLER, $this->s)), array_flip($skip)), 'a tap in the reseller bot changed the parent shop');
    }

    /** The scan has teeth: the shop's own owner, tapping the same strings, does write. */
    public function test_the_shops_own_owner_does_write_so_the_scan_is_not_blind(): void
    {
        $this->assertContains('lotterytoggle', $this->writers($this->a, self::OWNER, fn ($t) => in_array($t, ['journey_events', 'audit_logs'], true)));
    }

    /**
     * Every table, minus the caller's own bot_users row (their screen trail and armed step are
     * theirs to change) and columns that only record that something was looked at.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function snapshot(int $callerTid, ?Tenant $callerTenant = null): array
    {
        $callerTenant ??= $this->a;
        $skip = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'telescope_entries', 'rate_limits'];
        $volatile = ['updated_at', 'last_seen_at', 'last_active_at', 'last_interaction_at', 'seen_at'];

        $out = [];
        // Through the schema builder rather than sqlite_master, so the same snapshot runs on MySQL.
        $tables = Schema::getTableListing(schemaQualified: false);
        sort($tables);

        foreach ($tables as $table) {
            if (in_array($table, $skip, true) || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            $rows = DB::table($table)->get()->map(fn ($r) => (array) $r)
                ->reject(fn (array $r) => $table === 'bot_users'
                    && (int) $r['telegram_id'] === $callerTid && (int) $r['tenant_id'] === (int) $callerTenant->id)
                ->map(fn (array $r) => array_diff_key($r, array_flip($volatile)))
                ->values()->all();
            $out[$table] = $rows;
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        return $this->send($tenant, [
            'callback_query' => [
                'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => random_int(1, 99999), 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ]);
    }

    private function type(Tenant $tenant, string $text, int $from): string
    {
        return $this->send($tenant, [
            'message' => [
                'message_id' => random_int(1, 99999), 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'text' => $text,
            ],
        ]);
    }

    private function send(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body = TelegramRequests::raw($r['request']);
                $json = json_decode($body, true);
                $out .= ($json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : urldecode($body))."\n";
            }
        }

        return $out;
    }
}
