<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The alerts a reseller's OWN bot receives carry the owner's buttons — and inside that bot they led
 * to the reseller's main menu.
 *
 * Every sale in a reseller bot alerts its admins with «📦 سرویس» (`asvc:`) and «👤 مشتری» (`auser:`),
 * and the sync, metered and delivery alerts carry the same pair. Both screens are owner-only, so in a
 * reseller bot requireOwner() redirects to the reseller menu: the button «worked» and showed something
 * else entirely. The reseller's own view of the same customer is «👥 مشتریان من» (`rcuu:`), which is
 * where ReviewKeyboard already sends a reseller's receipt alert; a `notice:` tap in a reseller bot now
 * goes there too.
 */
class ResellerNoticeTargetsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 7310;

    private const RESELLER = 7320;

    private Tenant $sub;

    private BotUser $customer;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = Tenant::create([
            'slug' => 'rnt-parent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RNTP', 'bot_username' => 'rntparentbot', 'branding' => ['name' => 'P', 'admin_ids' => [self::OWNER]],
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'rnt-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $parent->id,
            'bot_token' => '2:RNTS', 'bot_username' => 'rntsubbot', 'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        Reseller::create([
            'bot_user_id' => $owner->id, 'parent_tenant_id' => $parent->id, 'tenant_id' => $this->sub->id,
            'tier' => 'normal', 'credit' => 0, 'status' => 'active',
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);

        $this->customer = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9301, 'first_name' => 'Nima']);
        $order = Order::create(['tenant_id' => $this->sub->id, 'bot_user_id' => $this->customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 100_000, 'currency' => 'IRT', 'meta' => []]);
        $this->account = Account::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $this->customer->id, 'order_id' => $order->id,
            'external_id' => 'nima_vpn', 'status' => 'active', 'data_limit_gb' => 50, 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(10),
        ]);
    }

    private function tap(string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->sub->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::RESELLER, 'is_bot' => false, 'first_name' => 'R'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => self::RESELLER, 'type' => 'private'], 'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'B']],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_customer_button_on_a_sale_alert_opens_the_resellers_customer_card(): void
    {
        $out = $this->tap("notice:auser:{$this->customer->id}");

        $this->assertStringContainsString("rcusvc:{$this->customer->id}", $out, 'the reseller\'s own card of that customer');
    }

    public function test_the_service_button_opens_that_customers_services(): void
    {
        $out = $this->tap("notice:asvc:{$this->account->id}");

        $this->assertStringContainsString('nima_vpn', $out, 'the services list, with the one the alert is about');
    }

    public function test_the_resend_button_lands_on_the_customer_rather_than_the_main_menu(): void
    {
        $out = $this->tap("notice:asvcsend:{$this->account->id}");

        $this->assertStringContainsString('nima_vpn', $out);
    }

    public function test_the_message_button_opens_the_resellers_own_message_step(): void
    {
        $this->tap("notice:ausmsg:{$this->customer->id}");

        $this->assertSame("rcumsg:{$this->customer->id}", BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::RESELLER)->first()->meta['awaiting'] ?? null);
    }

    /** A service id from another shop maps to nothing of this reseller's: no card is drawn for it. */
    public function test_a_service_id_from_another_shop_does_not_open_anything(): void
    {
        $parentId = (int) $this->sub->parent_tenant_id;
        $theirs = BotUser::where('tenant_id', $parentId)->first();
        $order = Order::create(['tenant_id' => $parentId, 'bot_user_id' => $theirs->id, 'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => []]);
        $foreign = Account::create([
            'tenant_id' => $parentId, 'bot_user_id' => $theirs->id, 'order_id' => $order->id,
            'external_id' => 'parent_vpn', 'status' => 'active', 'data_limit_gb' => 50, 'used_traffic_bytes' => 0,
        ]);

        $out = $this->tap("notice:asvc:{$foreign->id}");

        $this->assertStringNotContainsString('parent_vpn', $out);
    }
}
