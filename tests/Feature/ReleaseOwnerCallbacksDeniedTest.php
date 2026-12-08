<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Support\GlobalDiscount;
use App\Support\ResellerPricing;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Release v2.22.0 sweep: every owner / reseller-only callback added by the gap branches does nothing for a plain
 * customer, and the follow-up text a customer types cannot answer a prompt that was never armed for them.
 */
class ReleaseOwnerCallbacksDeniedTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 980;

    private const CUSTOMER = 981;

    protected function setUp(): void
    {
        parent::setUp();
        $fake = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(string $type): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $type.uniqid(), 'name' => 'Shop', 'type' => $type, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:REL'.uniqid(), 'bot_username' => 'relbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        foreach ([self::OWNER, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'U']);
        }

        return $tenant;
    }

    private function fire(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $chat = ['id' => $from, 'type' => 'private'];
        $user = ['id' => $from, 'is_bot' => false, 'first_name' => 'U'];
        $payload = ['update_id' => random_int(1000, 999999), 'callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $user,
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => $chat, 'from' => $user]]];
        $bot->processUpdate($hydrator->hydrate($payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function say(Tenant $tenant, string $text, int $from): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $chat = ['id' => $from, 'type' => 'private'];
        $user = ['id' => $from, 'is_bot' => false, 'first_name' => 'U'];
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'message' => ['message_id' => random_int(2, 99999), 'date' => 1000, 'text' => $text, 'chat' => $chat, 'from' => $user]], Update::class));
    }

    public function test_a_customer_of_a_reseller_bot_cannot_use_the_pricing_screens(): void
    {
        $sub = $this->shop('reseller');
        $before = $sub->fresh()->branding;

        foreach (['rprice', 'rprice:pan', 'rprice:ct', 'rprice:lc', 'rpvm:0', 'rpask:pan:1', 'rpask:vmd:0', 'rpask:vmp:1', 'rpclr:ct:0', 'rpclr:lc:0', 'rpclr:vmp:1'] as $data) {
            $out = $this->fire($sub, $data, self::CUSTOMER);
            $this->assertStringNotContainsString('rpask:', $out, $data);
        }
        foreach (['15', '99'] as $typed) {
            $this->say($sub, $typed, self::CUSTOMER);
        }

        $this->assertSame($before, $sub->fresh()->branding, 'nothing was written');
        $this->assertSame([], ResellerPricing::panelPercents($sub->fresh()));
        $this->assertSame(0.0, ResellerPricing::virtualDefault($sub->fresh()));
    }

    public function test_a_customer_cannot_open_discount_refund_or_value_screens_nor_change_a_sale(): void
    {
        $tenant = $this->shop('seller');
        $before = $tenant->fresh()->branding;
        $this->assertStringContainsString('discglobal', $this->fire($tenant, 'admin:discounts', self::OWNER), 'control: the owner does get the screen');
        $this->assertStringNotContainsString('discglobal', $this->fire($tenant, 'admin:discounts', self::CUSTOMER));

        foreach (['discnew', 'discglobal', 'admin:discounts', 'admin:refreq', 'refreq:1', 'refreqok:1', 'refreqfull:1', 'refreqnoask:1', 'refreqrj:1:late', 'setval:refund_request_days', 'setval:support', 'mfxset:1:USD', 'admin:tptiers', 'tpbrkadd:gb', 'aisupport', 'aisupknow', 'cfgfask'] as $data) {
            $this->fire($tenant, $data, self::CUSTOMER);
        }
        foreach (['50', '7', 'FREECODE'] as $typed) {
            $this->say($tenant, $typed, self::CUSTOMER);
        }

        $this->assertSame(0, DiscountCode::count());
        $this->assertSame(0, GlobalDiscount::percentFor($tenant->fresh()), 'no sale was switched on');
        $this->assertSame($before, $tenant->fresh()->branding);
    }
}
