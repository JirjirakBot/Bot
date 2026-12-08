<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📤 ارسال دوبارهٔ کانفیگ» on the «⚠️ سرویس ساخته شد ولی تحویل نشد» alert.
 *
 * Tapped in the ops group it posted «⏳ …» and nothing after it — «علامت ساعت شنی میاد اما بعدش دیگه
 * چیزی نمیاد که نتیجه چی شد». The resend reports with an alert, which a notification tap writes into
 * its anchor — unless the screen «answered» on its own, and the config it had just sent to the
 * CUSTOMER was counted as that answer. Only output to the tapper's own chat counts now.
 */
class ResendFromAlertTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9101;

    private const BUYER = 9202;

    private const GROUP = -100777;

    private Tenant $tenant;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'rsa'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RSA', 'bot_username' => 'rsabot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'delivery_mode' => 'sublink'],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Bahar']);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new', 'status' => 'active',
            'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id, 'delivery_failed' => true],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $order->id, 'external_id' => 'bahar_1',
            'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 20,
            'expires_at' => now()->addDays(3), 'status' => 'active',
        ]);
    }

    /** @return list<array{method:string, body:array}> every API call the tap made */
    private function tapInGroup(string $data): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 55, 'date' => 1000,
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup'],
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

    public function test_the_result_of_a_resend_from_the_alert_replaces_the_hourglass(): void
    {
        $calls = $this->tapInGroup("notice:asvcsend:{$this->account->id}");

        $toCustomer = array_filter($calls, fn ($c) => (string) ($c['body']['chat_id'] ?? '') === (string) self::BUYER);
        $this->assertNotEmpty($toCustomer, 'the config went to the customer');

        $anchorEdit = array_values(array_filter($calls, fn ($c) => $c['method'] === 'editMessageText'
            && (string) ($c['body']['chat_id'] ?? '') === (string) self::GROUP));
        $this->assertNotEmpty($anchorEdit, 'the «⏳ …» in the group is replaced, not left for ever');
        $this->assertStringContainsString('کانفیگ دوباره برای مشتری فرستاده شد', (string) end($anchorEdit)['body']['text']);

        $this->assertArrayNotHasKey('delivery_failed', $this->account->order->fresh()->meta ?? [], 'the «تحویل نشد» stamp is cleared');
    }

    /** A screen that DOES draw in the tapper's chat still counts as having answered — no double write. */
    public function test_a_screen_that_draws_in_the_tappers_chat_keeps_its_own_screen(): void
    {
        $calls = $this->tapInGroup("notice:asvc:{$this->account->id}");

        $groupEdits = array_filter($calls, fn ($c) => $c['method'] === 'editMessageText'
            && (string) ($c['body']['chat_id'] ?? '') === (string) self::GROUP);
        $this->assertCount(1, $groupEdits, 'the service card is drawn once on the anchor, not overwritten by an alert');
    }
}
