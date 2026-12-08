<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Support\ReferralLinks;
use App\Support\ReferralReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

class ReferralReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const SHARE = '📨 فرستادن لینک دعوت من';

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    public function test_seller_can_preview_before_enabling_and_toggle_only_their_store(): void
    {
        $shop = $this->shop(['referral_percent' => 10, 'referral_recurring_percent' => true]);
        $other = $this->shop(['referral_percent' => 23], 'otherstore');
        $seller = $this->user($shop, 900);
        $buyer = $this->user($shop, 501);
        $branding = $shop->branding;

        $screen = $this->tap($shop, $seller, 'admin:referral')[0];
        $this->assertStringContainsString('نمایش دعوت دوستان زیر رسید خرید و تمدید</b> · خاموش', $screen['text']);
        $this->assertStringContainsString('بعد از خرید یا تمدید موفق، مشتری می‌تونه لینک دعوت خودش رو از همون رسید برای دوستش بفرسته.', $screen['text']);
        $this->assertStringContainsString('هر بار هم که خرید کنه یا تمدید کنه، باز ۱۰٪ مبلغش رو می‌گیری.', $screen['text']);
        $this->assertSame('https://t.me/examplebot?start=900', $this->shareParameters($screen, lastRow: false)['url']);

        $this->tap($shop, $buyer, 'refreceipttoggle');
        $this->assertArrayNotHasKey(ReferralReceipt::SETTING, $shop->fresh()->branding);

        $this->tap($shop, $seller, 'refreceipttoggle');
        $this->assertSame($branding + [ReferralReceipt::SETTING => true], $shop->fresh()->branding);
        $this->assertArrayNotHasKey(ReferralReceipt::SETTING, $other->fresh()->branding);

        $otherBuyer = $this->user($other, 503);
        $this->pay($otherBuyer, $this->plan($other));
        $this->assertSame('✅ سرویس فعال شد', $this->receipt($otherBuyer, 'سرویس فعال شد')['text']);

        $this->tap($shop->fresh(), $seller, 'refreceipttoggle');
        $this->assertSame($branding + [ReferralReceipt::SETTING => false], $shop->fresh()->branding);
    }

    public function test_default_receipt_stays_plain_and_existing_commission_and_menu_still_work(): void
    {
        $shop = $this->shop(['referral_percent' => 10]);
        $referrer = $this->user($shop, 501);
        $buyer = $this->user($shop, 502, $referrer);

        $this->pay($buyer, $this->plan($shop));

        $receipt = $this->receipt($buyer, 'سرویس فعال شد');
        $this->assertSame('✅ سرویس فعال شد', $receipt['text']);
        $this->assertArrayNotHasKey('reply_markup', $receipt);
        $this->assertSame(16000, (int) $referrer->fresh()->wallet_balance);
        $this->assertDatabaseHas('wallet_transactions', ['bot_user_id' => $referrer->id, 'type' => 'commission', 'amount' => 16000]);

        $menu = $this->tap($shop, $buyer, 'menu:invite');
        $this->assertStringContainsString('https://t.me/examplebot?start=502', $menu[0]['text']);
    }

    public static function rewardModes(): array
    {
        return ['first purchase' => [false], 'all purchases and renewals' => [true]];
    }

    #[DataProvider('rewardModes')]
    public function test_purchase_and_renewal_show_one_invite_with_the_current_terms(bool $recurring): void
    {
        $shop = $this->shop([
            ReferralReceipt::SETTING => true,
            'referral_percent' => 10,
            'referral_recurring_percent' => $recurring,
            'referral_min_purchase' => 100000,
        ]);
        $buyer = $this->user($shop, 501);
        $other = $this->user($shop, 502);
        $plan = $this->plan($shop);
        $purchase = $this->pay($buyer, $plan);
        $service = Account::where('order_id', $purchase->id)->firstOrFail();
        $this->pay($buyer, $plan, 'renew', ['account_id' => $service->id]);
        $this->pay($other, $plan);

        $buy = $this->receipt($buyer, 'سرویس فعال شد');
        $renew = $this->receipt($buyer, 'با موفقیت تمدید شد');
        $min = "\nحداقل مبلغ برای پاداش ۱۰۰,۰۰۰ تومان است.";
        $block = $recurring
            ? "🎁 اگه دوستت با لینک تو خرید کنه، ۱۰٪ مبلغ خریدش به کیف پولت اضافه می‌شه.\nهر بار هم که خرید کنه یا تمدید کنه، باز ۱۰٪ مبلغش رو می‌گیری."
            : '🎁 از اولین خرید دوستت با لینک دعوت تو، ۱۰٪ مبلغ خریدش به کیف پولت اضافه می‌شه.';
        $this->assertSame("✅ سرویس فعال شد\n\n".$block.$min, $buy['text']);
        $this->assertStringEndsWith("\n\n".$block.$min, $renew['text']);
        $this->assertStringContainsString('تاریخ انقضای جدید', $renew['text']);
        $this->assertStringContainsString('svc:'.$service->id, $renew['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertStringContainsString('svclink:'.$service->id, $renew['reply_markup']['inline_keyboard'][0][1]['callback_data']);

        $share = $this->shareParameters($buy);
        $this->assertSame($share, $this->shareParameters($renew));
        $this->assertStringContainsString($share['url'], $this->tap($shop, $buyer, 'menu:invite')[0]['text']);
        $this->assertSame('https://t.me/examplebot?start=501', $share['url']);
        $this->assertSame('من از ExampleShop استفاده می‌کنم. اگه خواستی سرویس‌هاش رو ببینی، از لینک دعوت من وارد شو.', $share['text']);
        $this->assertSame('https://t.me/examplebot?start=502', $this->shareParameters($this->receipt($other, 'سرویس فعال شد'))['url']);
        $this->assertSame(3, Order::count());
        $this->assertSame(0, BotUser::whereNotNull('referrer_id')->count());
        $this->assertSame(0, WalletTransaction::count());
    }

    public static function suppressedInvites(): array
    {
        return [
            'no purchase reward' => [['referral_reward' => 0]],
            'invite menu disabled' => [['referral_percent' => 10, 'main_menu_layout' => ['hidden' => ['invite']]]],
            'invalid bot username' => [['referral_percent' => 10], 'invalid?handle'],
        ];
    }

    #[DataProvider('suppressedInvites')]
    public function test_no_invite_is_sent_without_an_available_reward_and_link(array $branding, string $handle = 'examplebot'): void
    {
        $shop = $this->shop([ReferralReceipt::SETTING => true] + $branding, $handle);
        $buyer = $this->user($shop, 501);
        $this->pay($buyer, $this->plan($shop));

        $receipt = $this->receipt($buyer, 'سرویس فعال شد');
        $this->assertSame('✅ سرویس فعال شد', $receipt['text']);
        $this->assertArrayNotHasKey('reply_markup', $receipt);
    }

    public function test_a_link_builder_exception_does_not_stop_delivery(): void
    {
        $shop = $this->shop([ReferralReceipt::SETTING => true, 'referral_percent' => 10]);
        $buyer = $this->user($shop, 501);
        $this->mock(ReferralLinks::class)->shouldReceive('forUser')->once()->andThrow(new RuntimeException('Invite link unavailable'));

        $order = $this->pay($buyer, $this->plan($shop));

        $this->assertSame('active', $order->fresh()->status);
        $this->assertSame('✅ سرویس فعال شد', $this->receipt($buyer, 'سرویس فعال شد')['text']);
        $this->assertArrayNotHasKey('reply_markup', $this->receipt($buyer, 'سرویس فعال شد'));
    }

    public function test_free_trial_and_wallet_topup_have_no_invite(): void
    {
        $shop = $this->shop([ReferralReceipt::SETTING => true, 'referral_percent' => 10]);
        $buyer = $this->user($shop, 501);
        $plan = $this->plan($shop);
        $this->pay($buyer, $plan, meta: ['trial' => true], amount: 0);
        $this->pay($buyer, $plan, 'topup', ['wallet_topup' => true]);

        $this->assertSame('✅ سرویس فعال شد', $this->receipt($buyer, 'سرویس فعال شد')['text']);
        $this->assertArrayNotHasKey('reply_markup', $this->receipt($buyer, 'کیف پول شما شارژ شد'));
    }

    private function shop(array $branding, string $handle = 'examplebot'): Tenant
    {
        return Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Store', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => $handle,
            'branding' => $branding + ['name' => 'ExampleShop', 'admin_ids' => [900]],
        ]);
    }

    private function user(Tenant $shop, int $telegramId, ?BotUser $referrer = null): BotUser
    {
        return BotUser::create([
            'tenant_id' => $shop->id, 'telegram_id' => $telegramId, 'first_name' => 'A', 'referrer_id' => $referrer?->id,
        ]);
    }

    private function plan(Tenant $shop): Plan
    {
        $category = Category::create(['tenant_id' => $shop->id, 'name' => 'Monthly', 'is_visible' => true]);
        $panel = Panel::create([
            'tenant_id' => $shop->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $shop->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $plan = Plan::create([
            'tenant_id' => $shop->id, 'category_id' => $category->id, 'name' => 'Monthly', 'activation_text' => '✅ سرویس فعال شد',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 160000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->attach($location, ['price_delta' => 0]);

        return $plan;
    }

    private function pay(BotUser $buyer, Plan $plan, string $type = 'new', array $meta = [], int $amount = 160000): Order
    {
        $order = Order::create([
            'tenant_id' => $buyer->tenant_id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => $type, 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT',
            'meta' => $meta + ['location_id' => $plan->locations()->firstOrFail()->id],
        ]);
        if ($amount > 0) {
            Payment::create(['tenant_id' => $buyer->tenant_id, 'order_id' => $order->id, 'rail' => 'card', 'status' => 'confirmed', 'amount' => $amount, 'currency' => 'IRT']);
        }
        app(OrderService::class)->markPaid($order);

        return $order;
    }

    private function receipt(BotUser $user, string $title): array
    {
        $messages = array_filter(array_map(TelegramRequests::decodeOf(...), $this->bot->getRequestHistory()),
            fn (array $data) => (int) ($data['chat_id'] ?? 0) === (int) $user->telegram_id && str_contains($data['text'] ?? '', $title));
        $this->assertCount(1, $messages);

        return reset($messages);
    }

    private function shareParameters(array $message, bool $lastRow = true): array
    {
        $rows = $message['reply_markup']['inline_keyboard'];
        $buttons = array_values(array_filter(array_merge(...$rows), fn (array $button) => $button['text'] === self::SHARE));
        $this->assertCount(1, $buttons);
        $button = $buttons[0];
        if ($lastRow) {
            $this->assertSame([$button], end($rows));
        }
        $this->assertArrayNotHasKey('callback_data', $button);
        $this->assertStringStartsWith('https://t.me/share/url?url=', $button['url']);
        $this->assertStringContainsString('%3Fstart%3D', $button['url']);
        parse_str(parse_url($button['url'], PHP_URL_QUERY), $params);
        $this->assertSame(['url', 'text'], array_keys($params));
        $this->assertStringNotContainsString('https://', $params['text']);

        return $params;
    }

    private function tap(Tenant $shop, BotUser $user, string $data): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $shop);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $from = ['id' => (int) $user->telegram_id, 'is_bot' => false, 'first_name' => 'A'];
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $from,
                'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from['id'], 'type' => 'private'], 'from' => $from],
            ],
        ], Update::class));

        return array_map(TelegramRequests::decodeOf(...), $bot->getRequestHistory());
    }
}
