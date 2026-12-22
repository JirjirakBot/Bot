<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\TenantResolver;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\User;
use App\Panels\PanelAdapterFactory;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Services\PaymentReviewService;
use App\Support\SqlDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramAnswers;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * The first hour of a brand-new install, driven the way scripts/install.sh drives it.
 *
 * Every other suite builds its shop by hand (a tenant with the exact switches and config the test
 * wants). A real install has none of that: the schema comes from the squashed migrations, the shop
 * comes from `bot:create-shop` with the values in PROCESS ENVIRONMENT variables (the installer never
 * passes them as arguments), and everything it has is the defaults — no switches stored, no payment
 * config, no panels, no plans. This is the state nothing else tests, and where a leftover reference to
 * a column or feature the open-source edition dropped, or a screen that assumed a row existed, shows up.
 */
class FreshInstallJourneyTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 555111;

    private const CUSTOMER = 7701;

    private const RESELLER = 7702;

    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const ENV = ['ADMIN_EMAIL', 'ADMIN_PASSWORD', 'SHOP_NAME', 'SHOP_ADMIN_ID', 'SHOP_BOT_TOKEN'];

    private Tenant $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $fake = Nutgram::fake();
        $fake->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'fresh_shop_bot']);
        BotFactory::fakeUsing(fn () => $fake);
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');

        // Exactly what install.sh hands `docker compose exec -e …`.
        putenv('ADMIN_EMAIL=owner@shop.example.com');
        putenv('ADMIN_PASSWORD=Sup3r-secret-pass-123');
        putenv('SHOP_NAME=فروشگاه من');
        putenv('SHOP_ADMIN_ID='.self::OWNER);
        putenv('SHOP_BOT_TOKEN='.self::TOKEN);

        $this->artisan('bot:create-admin', ['--email' => 'owner@shop.example.com'])->assertSuccessful();
        $this->artisan('bot:create-shop')->assertSuccessful();
        $this->shop = Tenant::root();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        foreach (self::ENV as $name) {
            putenv($name);
        }
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_the_installer_commands_leave_a_working_admin_and_a_connected_shop(): void
    {
        $this->assertSame(1, User::where('email', 'owner@shop.example.com')->count());
        $this->assertTrue(password_verify('Sup3r-secret-pass-123', (string) User::where('email', 'owner@shop.example.com')->value('password')));

        $this->assertNotNull($this->shop);
        $this->assertSame('فروشگاه من', $this->shop->name);
        $this->assertSame([self::OWNER], $this->shop->branding['admin_ids']);
        $this->assertSame('fresh_shop_bot', $this->shop->bot_username);

        // The webhook is found by its blind index — the column holding the secret is encrypted.
        $this->assertSame($this->shop->id, app(TenantResolver::class)->byWebhookSecret($this->shop->webhook_secret)?->id);
        $this->assertNotSame($this->shop->webhook_secret, $this->shop->getRawOriginal('webhook_secret'), 'the secret is not stored in the clear');

        // A re-run of the installer must keep the shop rather than fail or make a second one.
        $this->artisan('bot:create-shop')->expectsOutputToContain('already has its shop')->assertFailed();
        $this->assertSame(1, Tenant::whereNull('parent_tenant_id')->count());
    }

    public function test_a_customer_and_the_owner_can_walk_every_screen_of_a_bare_shop(): void
    {
        $this->say($this->shop, '/start', self::CUSTOMER);
        $this->assertNotNull($this->screen(), 'a stranger who sends /start gets a menu');
        $this->assertNotNull(BotUser::where('tenant_id', $this->shop->id)->where('telegram_id', self::CUSTOMER)->first());

        $this->say($this->shop, '/start', self::OWNER);
        $this->assertContains('admin:menu', $this->callbacks(), 'the owner named at install time is the shop admin');

        $this->assertSame([], $this->crawl('menu:main', self::CUSTOMER, 400));
        $this->assertSame([], $this->crawl('admin:menu', self::OWNER, 700));
    }

    public function test_a_card_to_card_purchase_and_a_wallet_top_up_on_the_installed_shop(): void
    {
        Queue::fake();
        $this->shop->update(['payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']]]);
        $panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => 'marzban', 'name' => 'P1', 'base_url' => 'https://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $cat = Category::create(['tenant_id' => $this->shop->id, 'name' => 'پرو', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => '20 گیگ', 'duration_days' => 30,
            'data_limit_gb' => 20, 'price_retail' => 160000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $plan->locations()->attach($node->id);

        $this->say($this->shop, '/start', self::CUSTOMER);
        $this->tap($this->shop, 'menu:buy', self::CUSTOMER);
        $this->assertNotEmpty($this->callbacks(), 'the buy menu draws the server list of a shop that has one');

        $customer = BotUser::where('tenant_id', $this->shop->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        // The purchase: an order, its card payment, the admin's approval.
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 160000, 'currency' => 'IRT',
        ]);
        $payment = Payment::create([
            'tenant_id' => $this->shop->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => 160000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'PHOTO', 'payload' => [],
        ]);
        $result = app(PaymentReviewService::class)->approve($payment, self::OWNER);
        $this->assertTrue($result['processed']);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        // A wallet top-up through the same door.
        $topup = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'pending',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);
        $topupPayment = Payment::create([
            'tenant_id' => $this->shop->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'PHOTO', 'payload' => [],
        ]);
        $before = (int) $customer->fresh()->wallet_balance;
        $result = app(PaymentReviewService::class)->approve($topupPayment, self::OWNER);
        $this->assertTrue($result['topup']);
        $this->assertSame($before + 50000, (int) $customer->fresh()->wallet_balance);
    }

    public function test_a_reseller_can_make_a_sub_bot_under_the_installed_shop(): void
    {
        $user = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara', 'role' => 'reseller']);
        Reseller::create([
            'parent_tenant_id' => $this->shop->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 100000, 'max_bots' => 5,
        ]);

        $this->tap($this->shop, 'resbotnew', self::RESELLER);
        BotFactory::fakeUsing(function () {
            $bot = Nutgram::fake();
            $bot->willReceive(TelegramAnswers::getMe(['id' => 4242, 'is_bot' => true, 'first_name' => 'Child', 'username' => 'sara_child_bot']));

            return $bot;
        });
        $this->say($this->shop, '700000:AAH'.str_repeat('x', 30), self::RESELLER);

        $child = Tenant::where('bot_username', 'sara_child_bot')->first();
        $this->assertNotNull($child, 'the sub-bot was created');
        $this->assertSame($this->shop->id, (int) $child->parent_tenant_id);
        $this->assertSame('reseller', $child->type);
        $this->assertNotSame('', (string) $child->webhook_secret);
        $this->assertSame(
            $child->id,
            app(TenantResolver::class)->byWebhookSecret($child->webhook_secret)?->id,
            'the sub-bot webhook resolves through the blind index',
        );
        $this->assertNotSame($this->shop->webhook_secret, $child->webhook_secret);
    }

    public function test_a_mirza_dump_imports_into_the_installed_shop(): void
    {
        $panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://mz.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $file = tempnam(sys_get_temp_dir(), 'fij').'.sql';
        file_put_contents($file, <<<'SQL'
        CREATE TABLE `user` (
          `id` varchar(500) DEFAULT NULL,
          `username` varchar(500) DEFAULT NULL,
          `number` varchar(500) DEFAULT NULL,
          `Balance` varchar(500) DEFAULT NULL,
          `agent` varchar(500) DEFAULT NULL,
          `affiliates` varchar(100) NOT NULL,
          `namecustom` varchar(500) DEFAULT NULL,
          `register` varchar(500) DEFAULT NULL,
          `hide_mini_app_instruction` varchar(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        INSERT INTO `user` VALUES ('9001','imported_one','','12000','f','0','none','1700000000','0'),('9002','imported_two','','0','f','9001','none','1700000100','0');
        CREATE TABLE `invoice` (
          `id_invoice` varchar(500) DEFAULT NULL,
          `id_user` varchar(500) DEFAULT NULL,
          `username` varchar(500) DEFAULT NULL,
          `Service_location` varchar(500) DEFAULT NULL,
          `time_sell` varchar(500) DEFAULT NULL,
          `name_product` varchar(500) DEFAULT NULL,
          `price_product` varchar(500) DEFAULT NULL,
          `Volume` varchar(500) DEFAULT NULL,
          `Service_time` varchar(500) DEFAULT NULL,
          `Status` varchar(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        INSERT INTO `invoice` VALUES ('inv1','9001','svc_one','S','1700000000','20GB','160000','20','30','active');
        SQL);

        try {
            $detected = SourceDetector::detect(new SqlDump($file));
            $report = (new ShopImport($this->shop->fresh(), $detected['source'], $detected['key'], ['S' => ['panel_id' => $panel->id, 'location_id' => null]]))->run();
        } finally {
            @unlink($file);
        }

        $this->assertIsArray($report);
        $one = BotUser::where('tenant_id', $this->shop->id)->where('telegram_id', 9001)->first();
        $this->assertNotNull($one, 'their customer came across');
        $this->assertSame(12000, (int) $one->wallet_balance, 'with their wallet');
        $two = BotUser::where('tenant_id', $this->shop->id)->where('telegram_id', 9002)->first();
        $this->assertSame($one->id, (int) $two?->referrer_id, 'and who invited whom');
        $this->assertSame(1, Account::where('tenant_id', $this->shop->id)->where('bot_user_id', $one->id)->count(), 'and their service');
        $this->assertSame(1, Account::where('tenant_id', $this->shop->id)->where('bot_user_id', $one->id)->count(), 'and their service');
    }

    /**
     * Breadth-first walk of every inline button reachable from $start, skipping the destructive ones.
     * A thrown exception, or a button nothing answers, is returned as a line.
     *
     * @return list<string>
     */
    private function crawl(string $start, int $from, int $max): array
    {
        $skip = '/(del|drop|remove|wipe|purge|restore|logout|^ban|:ban|clr|clear|zero|reset|toggle|onoff|^pst|^payexempt)/i';
        $queue = [$start];
        $seen = [$start => true];
        $problems = [];
        for ($taps = 0; $queue !== [] && $taps < $max; $taps++) {
            $data = array_shift($queue);
            try {
                $calls = $this->tap($this->shop, $data, $from);
            } catch (Throwable $e) {
                $problems[] = "{$data}: ".get_class($e).': '.mb_substr((string) strtok($e->getMessage(), "\n"), 0, 200);

                continue;
            }
            if ($calls === []) {
                $problems[] = "{$data}: nothing answered";

                continue;
            }
            foreach ($calls as $c) {
                foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                    foreach ((array) $row as $b) {
                        $next = $b['callback_data'] ?? null;
                        if ($next === null || isset($seen[$next]) || preg_match($skip, $next) === 1) {
                            continue;
                        }
                        $seen[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
        }
        $this->assertGreaterThan(5, count($seen), "the walk from {$start} reached somewhere");

        return array_values(array_unique($problems));
    }
}
