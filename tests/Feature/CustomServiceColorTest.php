<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\CustomServiceName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Two seller questions from one evening:
 *  · «رنگ اینو چطور بزاریم» — the «🛠 سرویس دلخواه» button under the servers had no colour of its own;
 *  · «گزینه عیب‌یابی سرویس چطوری غیرفعال کنم» — the service doctor had no switch.
 */
class CustomServiceColorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9100;

    private const CUSTOMER = 9200;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'csdoc', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CSDOC', 'bot_username' => 'csdocbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['custom_service' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
        Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://de.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        return $tenant;
    }

    // ── the custom-build button's colour ────────────────────────────────

    public function test_the_owner_colours_the_custom_service_button_and_the_buy_menu_draws_it(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('"callback_data":"customcolor"', $this->tap($tenant, 'admin:tiers'));
        $this->assertStringContainsString('customcolorset:success', $this->tap($tenant, 'customcolor'));

        $this->tap($tenant, 'customcolorset:success');
        $this->assertSame('success', CustomServiceName::style($tenant->fresh()));
        $this->assertMatchesRegularExpression('/"style":"success","callback_data":"custom:start"/', $this->tap($tenant, 'menu:buy', self::CUSTOMER));

        $this->tap($tenant, 'customcolorset:none');
        $this->assertNull(CustomServiceName::style($tenant->fresh()), '«بدون رنگ» takes it back to Telegram\'s own');
        $this->assertDoesNotMatchRegularExpression('/"style":"[a-z]+","callback_data":"custom:start"/', $this->tap($tenant, 'menu:buy', self::CUSTOMER));
    }

    public function test_a_customer_cannot_colour_it_and_a_made_up_colour_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'customcolorset:success', self::CUSTOMER);
        $this->assertNull(CustomServiceName::style($tenant->fresh()));

        $this->tap($tenant, 'customcolorset:purple');
        $this->assertNull(CustomServiceName::style($tenant->fresh()));
    }

            // ── harness ─────────────────────────────────────────────────────────

    private function service(Tenant $tenant): Account
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $tenant->panels()->first()->id, 'external_id' => 'cust_1', 'sub_token' => 'tok1',
            'status' => 'active', 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(10),
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
