<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🧹 حذف سرویس‌های تمام‌شده» in «سرویس‌های من», and a subscription link pasted into the chat.
 */
class CustomerServiceCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 8181;

    private const OTHER = 8282;

    private Tenant $tenant;

    private Panel $panel;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'clean', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '12345:CLEAN', 'bot_username' => 'cleanbot',
            'branding' => ['admin_ids' => [1]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);
    }

    private function service(BotUser $owner, string $status, array $attrs = []): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id,
            'type' => 'new', 'status' => 'active', 'amount' => 45000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'panel_id' => $this->panel->id,
            'order_id' => $order->id, 'external_id' => 'svc'.$order->id, 'data_limit_gb' => 10.0,
            'used_traffic_bytes' => 0, 'status' => $status,
            'expires_at' => $status === 'expired' ? now()->subDays(2) : now()->addDays(10),
        ], $attrs));
    }

    private function send(array $payload, int $from = self::BUYER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->send(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Ali'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::BUYER, 'type' => 'private'],
                'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Ali'],
            ],
        ]]);
    }

    private function say(string $text, int $from = self::BUYER): string
    {
        BotUser::firstOrCreate(['tenant_id' => $this->tenant->id, 'telegram_id' => $from], ['first_name' => 'U']);

        return $this->send(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
            'text' => $text,
        ]], $from);
    }

    // ── 🧹 bulk delete ──────────────────────────────────────────────────

    public function test_the_list_offers_the_cleanup_only_when_something_is_finished(): void
    {
        $this->service($this->buyer, 'active');
        $this->assertStringNotContainsString('svcclean', $this->tap('menu:services'));

        $this->service($this->buyer, 'expired');
        $this->service($this->buyer, 'limited');
        $out = $this->tap('menu:services');

        $this->assertStringContainsString('svcclean', $out);
        $this->assertStringContainsString('(۲)', $out);
    }

    public function test_it_deletes_expired_and_used_up_services_and_nothing_else(): void
    {
        $live = $this->service($this->buyer, 'active');
        $expired = $this->service($this->buyer, 'expired');
        $usedUp = $this->service($this->buyer, 'limited');
        $paused = $this->service($this->buyer, 'disabled');
        // Somebody else's finished service in the same shop.
        $stranger = $this->service(BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OTHER]), 'expired');

        $out = $this->tap('svccleanok');

        $this->assertNull(Account::find($expired->id));
        $this->assertNull(Account::find($usedUp->id));
        $this->assertNotNull(Account::find($live->id));
        $this->assertNotNull(Account::find($paused->id));
        $this->assertNotNull(Account::find($stranger->id));
        $this->assertStringContainsString('۲ سرویس حذف شد', $out);
    }

    /** A renewal paid for a finished service looks it up by id when it runs — it must survive. */
    public function test_a_service_with_a_renewal_waiting_is_kept(): void
    {
        $waiting = $this->service($this->buyer, 'expired');
        $renew = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 45000, 'currency' => 'IRT',
            'meta' => ['account_id' => $waiting->id],
        ]);
        Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $renew->id, 'rail' => 'card',
            'amount' => 45000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            'receipt_path' => 'AgACAgQAAxkBAAIB',
        ]);

        $out = $this->tap('svccleanok');

        $this->assertNotNull(Account::find($waiting->id));
        $this->assertStringContainsString('حذف نشد', $out);
    }

    public function test_with_nothing_finished_the_confirm_says_so(): void
    {
        $this->service($this->buyer, 'active');

        $this->assertStringContainsString('سرویس تمام‌شده‌ای ندارید', $this->tap('svcclean'));
    }

    // ── a pasted subscription link ──────────────────────────────────────

    public function test_my_own_link_opens_my_service(): void
    {
        $mine = $this->service($this->buyer, 'active', ['subscription_url' => 'https://sub.shop.test:2096/sub/Ab12Cd34Ef56Gh78']);

        $out = $this->say('https://sub.shop.test:2096/sub/Ab12Cd34Ef56Gh78');

        $this->assertStringContainsString("svcmore:{$mine->id}", $out, 'their own service card, with «⚙️ مدیریت سرویس»');
        $this->assertStringNotContainsString('اطلاعات لینک', $out);
    }

    public function test_someone_elses_link_shows_usage_and_nothing_to_manage(): void
    {
        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OTHER]);
        $theirs = $this->service($other, 'active', ['subscription_url' => 'https://sub.shop.test/sub/Zz98Yy76Xx54Ww32']);

        $out = $this->say('sub.shop.test/sub/Zz98Yy76Xx54Ww32');

        $this->assertStringContainsString('اطلاعات لینک', $out);
        $this->assertStringContainsString('حساب دیگری', $out);
        $this->assertStringNotContainsString("svcmore:{$theirs->id}", $out);
    }

    public function test_an_unknown_link_says_so_and_plain_text_is_answered_as_before(): void
    {
        $this->assertStringContainsString('پیدا نشد', $this->say('https://elsewhere.test/sub/Qq11Rr22Ss33Tt44'));
        $this->assertStringContainsString('/start', $this->say('سلام'));
    }
}
