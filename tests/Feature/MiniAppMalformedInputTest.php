<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The mini-app API given a list where it expects a word.
 *
 * Every field arrives from a client we do not write — a JSON body is a JSON body, and `id: [1]` or
 * `amount: {"a":1}` costs an attacker nothing. `qr` and `sublinks` were fixed for an array `id`; the
 * rest read their fields the same way: `find([...])` answers a Collection (truthy, not a model), and
 * `(string) [...]` is PHP's «Array to string conversion», which Laravel turns into an exception. Each
 * of those was a 500 with a stack trace in the log for a request that deserved a 4xx — and the
 * `initData` field one was a 500 on EVERY endpoint, before the signature was even looked at.
 */
class MiniAppMalformedInputTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:MALFORMED';

    private Tenant $tenant;

    private BotUser $user;

    private Account $account;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'mal', 'name' => 'Mal', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'malbot', 'branding' => ['admin_ids' => [999], 'transfer_limits' => ['enabled' => true]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($this->user, 100000, 'topup', 'seed');

        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(5),
        ]);
        $this->ticket = Ticket::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id,
            'subject' => 'hi', 'status' => 'open', 'last_message_at' => now(),
        ]);
        $this->ticket->post('user', 'hello');
    }

    private function initData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    public static function malformedFields(): array
    {
        return [
            'renew id' => ['renew', ['id' => [1]]],
            'service id' => ['service', ['id' => [1], 'op' => 'autorenew']],
            'service op' => ['service', ['id' => 'ACCOUNT', 'op' => ['delete']]],
            'service rename value' => ['service', ['id' => 'ACCOUNT', 'op' => 'rename', 'value' => ['x']]],
            'ticket id' => ['ticket', ['id' => [1]]],
            'ticketPoll id' => ['ticketPoll', ['id' => [1]]],
            'ticketReply id' => ['ticketReply', ['id' => [1], 'body' => 'x']],
            'ticketReply body' => ['ticketReply', ['id' => 'TICKET', 'body' => ['x']]],
            'ticketCreate body' => ['ticketCreate', ['body' => ['x']]],
            'ticketEdit body' => ['ticketEdit', ['message' => 1, 'body' => ['x']]],
            'ticketReact emoji' => ['ticketReact', ['message' => 1, 'emoji' => ['👍']]],
            'wallet op' => ['wallet', ['op' => ['gift']]],
            'wallet gift code' => ['wallet', ['op' => 'gift', 'code' => ['X']]],
            'wallet transfer to' => ['wallet', ['op' => 'transfer', 'to' => [1], 'amount' => '10']],
            'wallet transfer amount' => ['wallet', ['op' => 'transfer', 'to' => '1', 'amount' => [10]]],
            'topup amount' => ['topup', ['amount' => [50000]]],
            'rules version' => ['rules', ['version' => ['1']]],
            'services page' => ['services', ['page' => ['1']]],
            'buy plan' => ['buy', ['plan' => ['1'], 'panel' => ['1']]],
        ];
    }

    #[DataProvider('malformedFields')]
    public function test_a_list_in_a_scalar_field_is_a_client_error_not_a_500(string $path, array $body): void
    {
        array_walk_recursive($body, function (&$v) {
            $v = match ($v) {
                'ACCOUNT' => $this->account->id,
                'TICKET' => $this->ticket->id,
                default => $v,
            };
        });

        $response = $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData(4242)] + $body);

        $this->assertLessThan(500, $response->status(), "{$path} answered {$response->status()}");
    }

    public static function malformedInitData(): array
    {
        return [
            'initData as a list' => [['x']],
            'a list inside the initData' => ['hash=abc&a[]=1&auth_date=1'],
            'user as a list inside the initData' => ['hash=abc&user[]=1'],
            'user id as an object' => ['hash=abc&user='.rawurlencode('{"id":{"a":1}}')],
        ];
    }

    #[DataProvider('malformedInitData')]
    public function test_a_malformed_init_data_is_refused_not_a_500(mixed $initData): void
    {
        foreach (['me', 'catalog', 'buy', 'tickets'] as $path) {
            $response = $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $initData]);

            $this->assertSame(401, $response->status(), "{$path} answered {$response->status()}");
        }
    }

    /**
     * A Persian keyboard types «۵۰۰۰۰», and `inputmode="numeric"` does not change that. The amount and
     * recipient were stripped with a byte-wise `\D`, which deletes a Persian digit whole — every
     * top-up and transfer typed on one read as 0 and was refused as «مبلغ نامعتبر».
     */
    public function test_persian_digits_are_read_in_the_top_up_and_transfer_amounts(): void
    {
        $friend = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4343]);

        $this->postJson("/app/{$this->tenant->slug}/api/topup", ['initData' => $this->initData(4242), 'amount' => '۵۰۰۰۰'])
            ->assertOk()->assertJson(['redirect' => true]);

        $this->postJson("/app/{$this->tenant->slug}/api/wallet", [
            'initData' => $this->initData(4242), 'op' => 'transfer', 'to' => '۴۳۴۳', 'amount' => '۱۰۰۰',
        ])->assertOk();

        $this->assertSame(1000, (int) $friend->fresh()->wallet_balance);
    }

    /**
     * The mini app's gift redeem reads a typed code the way the bot does (GiftClaim::find), and the
     * wallet credit rides inside the claim: a credit that throws answers 503 and leaves the use unspent.
     */
    public function test_a_gift_code_typed_with_persian_digits_redeems_and_a_failed_credit_spends_nothing(): void
    {
        $card = GiftCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'NOWRUZ1404', 'amount' => 5000,
            'max_uses' => 10, 'used_count' => 0, 'is_active' => true,
        ]);
        $redeem = fn () => $this->postJson("/app/{$this->tenant->slug}/api/wallet", [
            'initData' => $this->initData(4242), 'op' => 'gift', 'code' => "\u{200F}nowruz۱۴۰۴",
        ]);

        $this->app->instance(WalletService::class, new class extends WalletService
        {
            public function credit(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null): WalletTransaction
            {
                throw new \RuntimeException('ledger down');
            }
        });
        $redeem()->assertStatus(503);
        $this->assertSame(0, (int) $card->fresh()->used_count);
        $this->assertSame(100000, (int) $this->user->fresh()->wallet_balance);

        $this->app->forgetInstance(WalletService::class);
        $redeem()->assertOk()->assertJson(['ok' => true, 'amount' => 5000]);
        $this->assertSame(1, (int) $card->fresh()->used_count);
        $this->assertSame(105000, (int) $this->user->fresh()->wallet_balance);
    }

    public function test_the_well_formed_requests_still_work(): void
    {
        $this->postJson("/app/{$this->tenant->slug}/api/service", ['initData' => $this->initData(4242), 'id' => $this->account->id, 'op' => 'autorenew'])
            ->assertOk()->assertJson(['autoRenew' => true]);
        $this->postJson("/app/{$this->tenant->slug}/api/ticket", ['initData' => $this->initData(4242), 'id' => $this->ticket->id])
            ->assertOk()->assertJson(['id' => $this->ticket->id]);
    }

    public function test_the_mini_apps_auto_renew_switch_refuses_a_server_that_does_not_renew(): void
    {
        $this->account->panel->update(['meta' => ['no_renew' => true]]);

        $this->postJson("/app/{$this->tenant->slug}/api/service", ['initData' => $this->initData(4242), 'id' => $this->account->id, 'op' => 'autorenew'])
            ->assertStatus(422);
        $this->assertFalse((bool) ($this->account->fresh()->meta['auto_renew'] ?? false), 'the mini app switched it on where the bot refuses');
    }

    /**
     * No value from the server is spliced into an inline event handler.
     *
     * esc() makes text safe for HTML, and an `onclick` attribute is HTML that the browser decodes and
     * then runs as JavaScript — so `onclick="miniOpenUrl('${esc(a.url)}')"` let an app link holding a
     * `'` (the help wizard only asks that it start with «http») close the string and run its own
     * script, on the origin every shop's mini app shares. Values ride in data-* attributes instead.
     */
    public function test_no_server_value_is_spliced_into_an_inline_handler(): void
    {
        $files = glob(resource_path('js/miniapp-v2/flow-*.js')) ?: [];
        $this->assertNotEmpty($files, 'no flow files to scan');

        foreach ($files as $file) {
            $js = (string) file_get_contents($file);
            // An inline handler (`onclick="…"`) is HTML the browser decodes and then RUNS: a server value in one is script
            // injection. The v2 flows have none at all — controls are data-act / data-go attributes with the value in data-*.
            $this->assertDoesNotMatchRegularExpression('/[\s\'"`]on[a-z]+\s*=\s*["\\\\\']/', $js, basename($file).' builds an inline event handler');
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="[^"]*\$\{/', $js, basename($file).' splices a value into an inline handler');
            // …and no value rides in an attribute unescaped: data-* values go through esc().
            $this->assertDoesNotMatchRegularExpression('/data-[a-z-]+="\s*\+\s*(?!esc\(|fmt\.|[a-z]+\.id\b|p\.id|id\b|i\b|d\b|x\.id|pl\.id|l\.id|c\.id|s\.id|String\()[a-zA-Z_.]*(?:name|title|url|label|text|error|code)\b/', $js, basename($file).' puts a server string in an attribute unescaped');
        }
    }

    /**
     * A long ticket from the app still reaches the staff.
     *
     * The textarea has no limit, and the alert carried the whole body under its header: past
     * Telegram's 4096 characters the sendMessage is refused, the channel and every admin DM with it,
     * and a ticket nobody was told about is a customer who believes they were heard. The thread keeps
     * every word; only the alert is shortened.
     */
    public function test_a_long_ticket_still_alerts_the_staff_within_telegrams_limit(): void
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();

        try {
            $body = str_repeat('سلام دنیا ', 600); // 6000 characters
            $this->postJson("/app/{$this->tenant->slug}/api/ticketCreate", ['initData' => $this->initData(4242), 'body' => $body])
                ->assertOk();

            $texts = [];
            foreach ($bot->getRequestHistory() as $r) {
                if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                    $texts[] = (string) (TelegramRequests::decode($r['request'])['text'] ?? '');
                }
            }
            $this->assertNotEmpty($texts, 'no alert was sent');
            foreach ($texts as $text) {
                $this->assertLessThanOrEqual(4096, mb_strlen($text));
            }
            $this->assertSame(trim(mb_substr(trim($body), 0, 2000)), Ticket::latest('id')->first()->messages()->first()->body);
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }
}
