<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Every screen a NOTIFICATION button opens must leave something visible behind — never a bare «⏳ …».
 *
 * A `notice:{target}` tap posts an anchor and replays the tap against it (SyntheticTap). The screen's
 * answer is whatever it draws in the TAPPER's chat; a screen that only answers the callback, or that
 * draws somewhere else, left the anchor as a clock that never became anything — «علامت ساعت شنی میاد
 * اما بعدش دیگه چیزی نمیاد». SyntheticTap writes an alert into the anchor when that is all the screen
 * said; this walks every target the alerts actually carry and asserts each one ends with output in
 * the tapper's chat, in the commonest state (a real row) and in the stale one (a row that is gone).
 */
class NoticeTargetsLeaveAResultTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7301;

    private const BUYER = 7402;

    private Tenant $tenant;

    /** @var array<string,int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'ntr'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:NTR', 'bot_username' => 'ntrbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'delivery_mode' => 'sublink'],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Bahar', 'phone' => '09120000000']);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه ۲۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $order->id, 'external_id' => 'bahar_1',
            'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 20,
            'expires_at' => now()->addDays(3), 'status' => 'active',
        ]);

        $this->ids = ['account' => $account->id, 'user' => $buyer->id, 'panel' => $panel->id, 'plan' => $plan->id, 'order' => $order->id];
    }

    /**
     * Every `NoticeAction::button()` target an alert carries, with who receives that alert.
     * `{account}` & co. are filled from the fixture; `{gone}` is an id that matches nothing.
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function targets(): array
    {
        $admin = [
            'asvc:{account}', 'asvcsend:{account}', 'auser:{user}', 'ausmsg:{user}',
            'asvc:{gone}', 'asvcsend:{gone}', 'auser:{gone}', 'ausmsg:{gone}',
            'apanel:{panel}', 'apanel:{gone}', 'aplan:{plan}', 'pset:stock:{plan}', 'manualbulk:{plan}', 'manualp:{plan}',
            'admin:requests', 'admin:panels', 'admin:notifychannels',
            'admin:refreward', 'adminres:{gone}', 'aticket:{gone}', 'araf:{gone}',
            'provretry:{order}', 'provretry:{gone}', 'refreq:{gone}', 'rep:{gone}', 'rcuu:{gone}',
        ];
        $customer = [
            'svc:{account}', 'svclink:{account}', 'svcrenew:{account}', 'svctraffic:{account}', 'svcusers:{account}',
            'svc:{gone}', 'svclink:{gone}', 'svcrenew:{gone}', 'svctraffic:{gone}', 'svcusers:{gone}',
            'menu:buy', 'menu:main', 'menu:support', 'menu:orders', 'menu:wallet',
            'orderback:{order}', 'orderback:{gone}',
        ];

        $rows = [];
        foreach ($admin as $t) {
            $rows["admin {$t}"] = [$t, 'admin'];
        }
        foreach ($customer as $t) {
            $rows["customer {$t}"] = [$t, 'customer'];
        }

        return $rows;
    }

    #[DataProvider('targets')]
    public function test_a_notification_button_never_leaves_a_bare_hourglass(string $target, string $who): void
    {
        $data = strtr($target, [
            '{account}' => (string) $this->ids['account'], '{user}' => (string) $this->ids['user'],
            '{panel}' => (string) $this->ids['panel'], '{plan}' => (string) $this->ids['plan'],
            '{order}' => (string) $this->ids['order'], '{gone}' => '987654',
        ]);
        $chat = $who === 'admin' ? self::ADMIN : self::BUYER;

        $calls = $this->tap('notice:'.$data, $chat);

        $anchorAt = null;
        foreach ($calls as $i => $c) {
            if ($c['method'] === 'sendMessage' && ($c['body']['text'] ?? null) === '⏳ …') {
                $anchorAt = $i;
                break;
            }
        }
        $this->assertNotNull($anchorAt, 'the tap posted its anchor');

        $drawn = array_filter(array_slice($calls, $anchorAt + 1), fn ($c) => in_array($c['method'], ['sendMessage', 'editMessageText', 'sendPhoto', 'sendDocument', 'editMessageCaption'], true)
            && (string) ($c['body']['chat_id'] ?? $chat) === (string) $chat);

        $this->assertNotEmpty($drawn, "«{$data}» answered nothing visible in the tapper's chat — the «⏳ …» stays for ever. Calls: "
            .implode(', ', array_map(fn ($c) => $c['method'].'→'.($c['body']['chat_id'] ?? '?').':'.mb_substr((string) ($c['body']['text'] ?? ''), 0, 40), $calls)));

        // …and the hourglass itself never outlives the answer: either the screen drew ON it (an edit in
        // this chat), or it answered beside it and the anchor was deleted. «🔗 لینک و QR» used to send
        // the config as a new message and leave «⏳ …» sitting above it.
        $after = array_slice($calls, $anchorAt + 1);
        $edited = array_filter($after, fn ($c) => str_starts_with($c['method'], 'editMessage') && (string) ($c['body']['chat_id'] ?? $chat) === (string) $chat);
        $deleted = array_filter($after, fn ($c) => $c['method'] === 'deleteMessage' && (string) ($c['body']['chat_id'] ?? '') === (string) $chat);
        $this->assertTrue($edited !== [] || $deleted !== [], "«{$data}» left the «⏳ …» anchor untouched beside its answer");
    }

    /** @return list<array{method:string, body:array}> */
    private function tap(string $data, int $chat): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $chat, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 55, 'date' => 1000,
                'chat' => ['id' => $chat, 'type' => 'private'],
                'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
            ],
        ]], Update::class));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = ['method' => basename((string) $r['request']->getUri()), 'body' => TelegramRequests::decode($r['request']) ?: []];
            }
        }

        return $calls;
    }
}
