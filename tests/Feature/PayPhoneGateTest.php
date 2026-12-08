<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\PhoneGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📱 احراز شماره» at the moment money moves: an invoice that predates the rule (or one whose door was
 * never walked through) must not take a payment from a customer who still owes the number.
 */
class PayPhoneGateTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 5561;

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::BUYER, 'type' => 'private'],
                'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C']],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function world(array $sections, array $meta, string $type): array
    {
        $tenant = Tenant::create([
            'slug' => 'ppg'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PPG'.random_int(1, 99999), 'bot_username' => 'ppgbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900], PhoneGate::KEY => $sections],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true, 'require_phone' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => $type, 'status' => 'pending',
            'amount' => 250000, 'currency' => 'IRT', 'meta' => $meta,
        ]);

        return [$tenant, $user, $order];
    }

    public function test_an_old_topup_invoice_cannot_be_paid_without_the_number(): void
    {
        [$tenant, $user, $order] = $this->world(['topup'], ['wallet_topup' => true], 'topup');

        $out = $this->tap($tenant, "pay:{$order->id}:card");

        $this->assertStringContainsString('request_contact', $out);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());

        $user->update(['phone' => '+989121234567']);
        $this->tap($tenant, "pay:{$order->id}:card");
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
    }

    public function test_a_renewal_invoice_follows_the_renew_section_and_other_sections_do_not_block_it(): void
    {
        [$tenant, , $order] = $this->world(['renew'], [], 'renew');

        $this->assertStringContainsString('request_contact', $this->tap($tenant, "pay:{$order->id}:card"));
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());

        $tenant->update(['branding' => array_merge($tenant->branding, [PhoneGate::KEY => ['topup']])]);
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, "pay:{$order->id}:card"));
    }
}
