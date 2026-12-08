<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MiniAppBiometric;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The lost-phone path of the mini-app fingerprint: register() needs the OLD secret, so a customer on a new phone
 * is stuck on «biometric_required» until an admin clears it from the customer's card — confirmed, audited, and
 * never for another shop's customer or by a non-admin.
 */
class MiniAppBiometricAdminResetTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "bioreset{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "{$n}11111:AAaaBBbbCCccDDdd", 'bot_username' => "bioresetbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        MiniAppBiometric::register($tenant, $customer, null);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => ['message_id' => 77, 'date' => 1000, 'text' => 'screen', 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X']],
        ]], Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_card_offers_the_reset_only_for_a_registered_customer_and_asks_before_clearing(): void
    {
        $tenant = $this->shop();
        $id = $this->customer($tenant)->id;

        $this->assertStringContainsString("ausbioask:{$id}", $this->tap($tenant, "auser:{$id}"));

        $ask = $this->tap($tenant, "ausbioask:{$id}");
        $this->assertStringContainsString("ausbiodo:{$id}", $ask);
        $this->assertTrue(MiniAppBiometric::registered($this->customer($tenant)), 'asking changes nothing');

        $this->tap($tenant, "ausbiodo:{$id}");
        $this->assertFalse(MiniAppBiometric::registered($this->customer($tenant)));
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'miniapp.biometric_cleared')
            ->where('actor_id', self::ADMIN)->where('subject_id', $id)->exists());
        $this->assertStringNotContainsString('ausbioask', $this->tap($tenant, "auser:{$id}"), 'nothing left to reset');
    }

    public function test_a_customer_and_another_shops_admin_cannot_clear_a_secret(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $id = $this->customer($tenant)->id;

        $this->tap($tenant, "ausbiodo:{$id}", self::CUSTOMER);
        $this->assertTrue(MiniAppBiometric::registered($this->customer($tenant)), 'a customer cannot clear their own');

        $this->tap($other, "ausbiodo:{$id}");
        $this->assertTrue(MiniAppBiometric::registered($this->customer($tenant)), "another shop's admin finds no such customer");
        $this->assertSame(0, AuditLog::where('action', 'miniapp.biometric_cleared')->count());
    }
}
