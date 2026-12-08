<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\ProvisionErrorText;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «💸 بازپرداخت خودکار هنگام پر بودن ظرفیت»: a paid NEW order that failed because every server is full
 * is handed back to the customer at once — only when the shop switched that on (default OFF), only
 * for that kind of failure, and exactly once.
 */
class CapacityAutoRefundTest extends TestCase
{
    use RefreshDatabase;

    private const FULL = 'No healthy node with free capacity available for plan #7';

    /** @return array{Tenant,BotUser,Order} */
    private function paidOrder(array $switches = [], array $order = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'cap'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:CAP', 'branding' => ['admin_ids' => [999]], 'switches' => $switches,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001]);
        $order = Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ], $order));
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return [$tenant, $user, $order];
    }

    private function provisionFails(Order $order, string $message = self::FULL): void
    {
        (new ProvisionAccountJob($order->id))->failed(new RuntimeException($message));
    }

    public function test_it_is_off_by_default_and_the_order_stays_recoverable(): void
    {
        [$tenant, $user, $order] = $this->paidOrder();

        $this->assertFalse(Switches::defaultFor(ProvisionAccountJob::CAPACITY_REFUND_SWITCH));
        $this->provisionFails($order);

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'nothing is returned unless the shop asked');
    }

    public function test_with_the_switch_on_a_full_server_refunds_the_customer(): void
    {
        [, $user, $order] = $this->paidOrder([ProvisionAccountJob::CAPACITY_REFUND_SWITCH => true]);

        $this->provisionFails($order);

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, AuditLog::where('action', 'provision.auto_refunded')->count());
    }

    public function test_the_refund_happens_once_however_often_the_failure_handler_runs(): void
    {
        [, $user, $order] = $this->paidOrder([ProvisionAccountJob::CAPACITY_REFUND_SWITCH => true]);

        $this->provisionFails($order);
        $this->provisionFails($order->fresh());
        ProvisionAccountJob::refundOrder($order->fresh());

        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->where('type', 'refund')->count());
        $this->assertSame(1, AuditLog::where('action', 'provision.auto_refunded')->count());
    }

    public function test_a_failure_that_is_not_capacity_is_never_refunded_automatically(): void
    {
        [, $user, $order] = $this->paidOrder([ProvisionAccountJob::CAPACITY_REFUND_SWITCH => true]);

        $this->provisionFails($order, 'Marzban: auth failed (HTTP 401)');

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_only_new_sales_are_refunded_this_way(): void
    {
        [, $user, $order] = $this->paidOrder([ProvisionAccountJob::CAPACITY_REFUND_SWITCH => true], ['type' => 'renew']);

        $this->provisionFails($order);

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_an_order_that_cost_nothing_has_nothing_to_return(): void
    {
        [, $user, $order] = $this->paidOrder([ProvisionAccountJob::CAPACITY_REFUND_SWITCH => true], ['amount' => 0]);

        $this->provisionFails($order);

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_capacity_classifier_is_narrow(): void
    {
        foreach ([
            self::FULL,
            'PasarGuard: wireguard core has no free addresses',
            'WGDashboard addPeer: configuration [wg0] has no free IP address left — widen its subnet.',
            'WGPanel create failed [node_capacity_exceeded]',
        ] as $raw) {
            $this->assertTrue(ProvisionErrorText::isCapacity($raw), $raw);
        }
        foreach (['', 'timed out', 'auth failed (HTTP 401)', 'Too Many Requests (HTTP 429)', 'user not found', 'no config left in pool'] as $raw) {
            $this->assertFalse(ProvisionErrorText::isCapacity($raw), $raw);
        }
    }

    public function test_the_owner_can_switch_it_on_from_the_bot_and_a_customer_cannot(): void
    {
        [$tenant] = $this->paidOrder();
        $tenant->update(['bot_username' => 'capbot']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'Admin']);

        $this->assertStringContainsString('admin:toggle:'.ProvisionAccountJob::CAPACITY_REFUND_SWITCH, $this->tap($tenant, 'admin:core', 999));

        $this->tap($tenant, 'admin:toggle:'.ProvisionAccountJob::CAPACITY_REFUND_SWITCH, 5001);
        $this->assertFalse(Switches::enabled($tenant->fresh(), ProvisionAccountJob::CAPACITY_REFUND_SWITCH));

        $this->tap($tenant, 'admin:toggle:'.ProvisionAccountJob::CAPACITY_REFUND_SWITCH, 999);
        $this->assertTrue(Switches::enabled($tenant->fresh(), ProvisionAccountJob::CAPACITY_REFUND_SWITCH));
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
