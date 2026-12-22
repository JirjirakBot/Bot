<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📡 وضعیت سرویس‌ها» and «🐞 گزارش مشکل» on the support screen (restored, without the emergency-config
 * machinery): which servers answer, and a lightweight ticket in one prompt.
 */
class ServiceStatusAndReportTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 9301;

    private function shop(array $switches = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'st'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:ST'.random_int(1, 999999), 'bot_username' => 'stbot', 'switches' => $switches,
            'branding' => ['name' => 'Shop', 'admin_ids' => [1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function server(Tenant $tenant, string $name, string $status = 'active'): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name, 'base_url' => 'http://'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => $status, 'audience' => 'all',
        ]);
        Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true]);

        return $panel;
    }

    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, array_merge(['update_id' => random_int(1000, 99999)], $payload)));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::CUSTOMER, 'type' => 'private'], 'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C']],
        ]]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'], 'text' => $text,
        ]]);
    }

    public function test_the_support_screen_offers_both_buttons(): void
    {
        $body = $this->tap($this->shop(), 'menu:support');

        $this->assertStringContainsString('menu:serverstatus', $body);
        $this->assertStringContainsString('reportproblem', $body);
    }

    public function test_the_status_switch_hides_the_page_and_its_button(): void
    {
        $tenant = $this->shop(['service_status' => false]);

        $this->assertStringNotContainsString('menu:serverstatus', $this->tap($tenant, 'menu:support'));
        $this->assertStringContainsString('این بخش در حال حاضر فعال نیست', $this->tap($tenant, 'menu:serverstatus'), 'an old button answers too');
    }

    public function test_the_ticket_switch_takes_the_report_button_with_it(): void
    {
        $tenant = $this->shop(['support_tickets' => false]);

        $this->assertStringNotContainsString('reportproblem', $this->tap($tenant, 'menu:support'));
        $this->assertSame(0, Ticket::count());
        $this->tap($tenant, 'reportproblem');
        $this->assertNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? null, 'nothing was armed');
    }

    public function test_the_status_page_lists_servers_with_their_state_and_never_a_disabled_one(): void
    {
        $tenant = $this->shop();
        $this->server($tenant, 'آلمان');
        $this->server($tenant, 'هلند', 'unreachable');
        $this->server($tenant, 'مخفی', 'disabled');

        $body = $this->tap($tenant, 'menu:serverstatus');

        $this->assertStringContainsString('آلمان — 🟢 در دسترس', $body);
        $this->assertStringContainsString('هلند — 🔴 اختلال', $body);
        $this->assertStringNotContainsString('مخفی', $body);
        $this->assertStringContainsString('reportproblem', $body, 'and the way to report');
        $this->assertStringNotContainsString('emgreq', $body, 'no emergency-config machinery');
    }

    public function test_the_status_page_includes_servers_the_customer_already_uses_even_when_not_for_sale(): void
    {
        $tenant = $this->shop();
        $own = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'سرور من', 'base_url' => 'http://own.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = BotUser::where('telegram_id', self::CUSTOMER)->first();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => []]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'panel_id' => $own->id, 'external_id' => 'x',
            'sub_token' => 't', 'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 1,
        ]);

        $this->assertStringContainsString('سرور من', $this->tap($tenant, 'menu:serverstatus'));
    }

    public function test_a_report_is_one_prompt_one_message_and_files_a_report_ticket(): void
    {
        $tenant = $this->shop();

        $prompt = $this->tap($tenant, 'reportproblem');
        $this->assertStringContainsString('گزارش مشکل', $prompt);
        $this->assertSame('reportproblem', BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? null);
        $this->assertStringContainsString('لغو', $prompt, 'cancelable');

        $done = $this->say($tenant, 'سرویسم وصل نمی‌شود');

        $this->assertStringContainsString('گزارش شما ثبت شد', $done);
        $ticket = Ticket::firstOrFail();
        $this->assertSame('report', $ticket->category);
        $this->assertSame('سرویسم وصل نمی‌شود', $ticket->subject);
        $this->assertSame($tenant->id, (int) $ticket->tenant_id);
        $this->assertNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? null);
    }

    public function test_cancelling_a_report_returns_to_support_and_files_nothing(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'reportproblem');

        $out = $this->tap($tenant, 'cancel');

        $this->assertSame(0, Ticket::count());
        $this->assertStringContainsString('menu:serverstatus', $out, 'back on the support screen');
    }

    public function test_a_report_armed_before_the_queue_was_switched_off_files_nothing(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'reportproblem');
        $tenant->update(['switches' => ['support_tickets' => false]]);

        $this->say($tenant->fresh(), 'سلام');

        $this->assertSame(0, Ticket::count());
    }
}
