<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «👤 حساب کاربری» — a compact card of who the customer is, reachable from the main menu, with the
 * history and invite link behind it (and none of the main menu's doors repeated).
 */
class AccountScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The mini-app button needs a public https base. Set here rather than inherited from .env:
        // a developer's .env has one and CI's (.env.example: http://localhost) does not, so these
        // passed locally and failed every CI run.
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
    }

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Sara', 'username' => 'sara_x']);
        $customer->forceFill(['wallet_balance' => 45000])->save();

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Sara', 'username' => 'sara_x'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Sara'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_main_menu_offers_the_account_and_the_mini_app_only_when_the_seller_turned_it_on(): void
    {
        $tenant = $this->shop();

        $menu = $this->tap($tenant, 'menu:main');

        $this->assertStringContainsString('menu:account', $menu);
        $this->assertStringNotContainsString('"web_app"', $menu, 'the chat menu button opens the app; the main-menu copy ships off');

        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'miniapp'));
        $this->assertStringContainsString('"web_app"', $this->tap($tenant->fresh(), 'menu:main'), 'the seller can turn it on');
    }

    public function test_the_account_card_says_who_the_customer_is(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::where('telegram_id', self::CUSTOMER)->first();
        foreach (['u1' => 'active', 'u2' => 'expired'] as $external => $status) {
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
                'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'panel_id' => null,
                'order_id' => $order->id, 'external_id' => $external, 'status' => $status,
            ]);
        }

        $out = $this->tap($tenant, 'menu:account');

        $this->assertStringContainsString('<code>'.self::CUSTOMER.'</code>', $out);
        $this->assertStringContainsString('Sara', $out);
        $this->assertStringContainsString('@sara_x', $out);
        $this->assertStringContainsString('45,000 تومان', $out);
        $this->assertStringContainsString('۲ (۱ فعال)', $out);
        $this->assertStringContainsString('https://t.me/shopbot?start='.self::CUSTOMER, $out, 'the invite link');
        // Its own content: history and wallet transactions — not the main menu's doors again.
        $this->assertSame(['🧾 سوابق خرید', '📜 تراکنش‌های کیف پول'], array_slice($this->labelsOf($out), 1, 2));
        $this->assertStringContainsString('menu:orders', $out);
        $this->assertStringContainsString('wallet:history', $out);
        foreach (['"web_app"', 'menu:wallet', 'menu:services'] as $repeated) {
            $this->assertStringNotContainsString($repeated, $out, "$repeated is on the main menu already");
        }
    }

    public function test_no_invite_link_when_the_shop_runs_no_referrals_and_no_mini_app_when_it_is_off(): void
    {
        $tenant = $this->shop(['main_menu_layout' => ['hidden' => ['invite', 'miniapp']]]);

        $out = $this->tap($tenant, 'menu:account');

        $this->assertStringNotContainsString('?start=', $out);
        $this->assertStringNotContainsString('"web_app"', $out);
    }

    /** @return list<string> the button labels of the card, in order */
    private function labelsOf(string $out): array
    {
        preg_match_all('/"text":"([^"]*)"/u', $out, $m);

        return array_map(fn (string $t) => json_decode('"'.$t.'"') ?? $t, $m[1]);
    }

    public function test_the_shop_can_switch_the_button_off(): void
    {
        $tenant = $this->shop(['main_menu_layout' => ['hidden' => ['account']]]);

        $this->assertStringNotContainsString('menu:account', $this->tap($tenant, 'menu:main'));
        $this->assertStringContainsString('غیرفعال', $this->tap($tenant, 'menu:account'), 'an old button is refused');
        $this->assertArrayHasKey('account', MainMenuLayout::BUTTONS);
    }

    /**
     * The card is HTML (the id is a <code>). The shop's own name for the button heads it, and a name
     * like «حساب & پروفایل» is not HTML: sent as-is, Telegram refuses the whole message.
     */
    public function test_a_renamed_button_with_markup_characters_heads_the_card_escaped(): void
    {
        $tenant = $this->shop(['menu_labels' => ['account' => '👤 حساب & <پروفایل>']]);

        $out = $this->tap($tenant, 'menu:account');

        $this->assertStringContainsString('حساب &amp; &lt;پروفایل&gt;', $out);
        $this->assertStringNotContainsString('حساب & <پروفایل>', $out);
        $this->assertStringContainsString('<code>'.self::CUSTOMER.'</code>', $out, 'its own markup stays markup');
    }
}
