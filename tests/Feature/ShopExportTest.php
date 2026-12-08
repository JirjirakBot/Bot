<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\TextRouter;
use App\Bot\Screens\ShopExportScreen;
use App\Jobs\ShopExportJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\InfoBlock;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Services\PricingService;
use App\Services\ShopExport\ExportFiles;
use App\Services\ShopExport\ExportGate;
use App\Services\ShopExport\ExportPackager;
use App\Services\ShopExport\ExportSchema;
use App\Services\ShopExport\ShopExporter;
use App\Support\BroadcastReach;
use App\Support\Num;
use App\Support\PanelOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;
use ZipArchive;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\GiftCode;
use App\Models\ManualConfig;
use App\Models\PanelTransferRule;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\PriceTier;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\RefundRequest;
use App\Models\ReplacementRequest;
use App\Models\ScheduledBroadcast;
use App\Models\Ticket;
use App\Models\UserGroup;
use App\Models\WalletTransaction;

/**
 * «📦 خروجی کامل اطلاعات» — the shop's own data, out of the bot, without its secrets or our schema.
 *
 * The fixture plants a known value in every place a secret lives (bot token, webhook
 * secret, panel login/token/URL, gateway merchant key, supplier API key, reseller web password and
 * API token, staff password hash, receipt path and file ids, VPN configs) and every test that builds
 * a real ZIP scans each byte of it for all of them.
 */
class ShopExportTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7001;

    private const SCOPED = 7002;

    private const CUSTOMER = 7101;

    private const INVITER = 7102;

    private const RESELLER = 7201;

    private const RESELLER_CUSTOMER = 7301;

    private const SECRETS = [
        'bot_token' => '777111:SECRET-BOT-TOKEN-aaaa',
        'webhook' => 'SECRET-WEBHOOK-bbbb',
        'panel_pass' => 'SECRET-PANEL-PASS-dddd',
        'panel_token' => 'SECRET-PANEL-TOKEN-eeee',
        'panel_user' => 'secret-panel-login-ffff',
        'panel_host' => 'secret-admin-host-gggg.example.com',
        'merchant' => 'SECRET-MERCHANT-hhhh',
        'supplier' => 'SECRET-SUPPLIER-KEY-iiii',
        'reseller_pass' => 'SECRET-RESELLER-PASS-jjjj',
        'reseller_api' => 'SECRET-RESELLER-API-kkkk',
        'reseller_hook' => 'SECRET-RESELLER-HOOK-llll',
        'receipt' => 'SECRET-RECEIPT-FILE-mmmm',
        'receipt_fid' => 'SECRET-RECEIPT-FID-nnnn',
        'ticket_fid' => 'SECRET-TICKET-FID-oooo',
        'config' => 'SECRET-VLESS-UUID-pppp',
        'sub_token' => 'SECRETSUBTOKENqqqq',
        'nested' => 'SECRET-NESTED-KEY-rrrr',
        'url_pass' => 'SECRETURLPASSssss',
        'provision' => 'SECRET-PROVISION-tttt',
        'admin_pass' => 'SECRET-ADMIN-PASS-uuuu',
        // Planted by enrich(), in the tables the export grew into.
        'supplier_url_key' => 'SECRETURLKEYwwww',
        'config_fid' => 'SECRET-CONFIG-FID-xxxx',
        'attach_path' => 'SECRET-ATTACH-PATH-yyyy',
        'broadcast_fid' => 'SECRET-BCAST-FID-zzzz',
        'business' => 'SECRET-BUSINESS-CONN-1111',
        'remember' => 'SECRET-REMEMBER-2222',
        'audit_ip' => '203.0.113.77',
        'form_fid' => 'SECRET-FORM-FID-3333',
        'welcome_fid' => 'SECRET-WELCOME-FID-4444',
        'supplier_error' => 'SECRET-SUPPLIER-ERROR-5555',
        'placement_key' => 'SECRET-PLACEMENT-KEY-6666',
    ];

    private Nutgram $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        File::deleteDirectory(ExportFiles::root());
        parent::tearDown();
    }

        /** A reseller of `$parent`, with their own white-label bot and one customer who bought there. */
    private function resellerBot(Tenant $parent, Plan $plan): Tenant
    {
        $person = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'نماینده']);
        $reseller = Reseller::create([
            'bot_user_id' => $person->id, 'parent_tenant_id' => $parent->id, 'tier' => 'advanced', 'credit' => -50000,
            'credit_ceiling' => 200000, 'discount_percent' => 20, 'status' => 'active',
            'email' => 'r@example.com', 'password' => self::SECRETS['reseller_pass'],
            'panel_token' => self::SECRETS['reseller_api'], 'webhook_secret' => self::SECRETS['reseller_hook'],
        ]);
        $bot = Tenant::create([
            'slug' => 'rbot', 'name' => 'RBot', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id,
            'bot_token' => '888222:RESELLER-BOT-TOKEN', 'bot_username' => 'resellerbot',
            'branding' => ['admin_ids' => [self::RESELLER], 'name' => 'فروشگاه نماینده'],
        ]);
        $reseller->update(['tenant_id' => $bot->id]);

        BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => self::RESELLER, 'first_name' => 'نماینده']);
        $customer = BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => self::RESELLER_CUSTOMER, 'first_name' => 'مشتری نماینده']);
        $order = Order::create([
            'tenant_id' => $bot->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'reseller_id' => $reseller->id,
            'type' => 'new', 'status' => 'active', 'amount' => 230000,
            'meta' => ['reseller_charged' => true, 'reseller_cost' => 120000],
        ]);
        ResellerTransaction::create(['reseller_id' => $reseller->id, 'amount' => -120000, 'type' => 'purchase', 'balance_after' => -50000,
            'reference_type' => (new Order)->getMorphClass(), 'reference_id' => $order->id]);

        return $bot;
    }

    // ── building and reading ────────────────────────────────────────────

    /** @return array{0:array, 1:string} the build result and its directory */
    private function build(Tenant $tenant, int $fileBytes = 10_000_000): array
    {
        $dir = ExportFiles::tenantDir($tenant->id).'/test-'.bin2hex(random_bytes(3));

        return [app(ShopExporter::class)->build($tenant, $dir, $fileBytes), $dir];
    }

    /** @return list<array<string,mixed>> */
    private function records(string $dir, string $section): array
    {
        $out = [];
        foreach (glob("{$dir}/{$section}{,-*}.json", GLOB_BRACE) ?: [] as $file) {
            $doc = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            array_push($out, ...$doc['records']);
        }

        return $out;
    }

    private function document(string $dir, string $name): array
    {
        return json_decode((string) file_get_contents("{$dir}/{$name}.json"), true, flags: JSON_THROW_ON_ERROR)[$name];
    }

    /** @return list<array{name:string, caption:string, bytes:string}> every document the job uploaded */
    private function uploads(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_ends_with($r['request']->getUri()->getPath(), 'sendDocument')) {
                continue;
            }
            $request = $r['request'];
            preg_match('/boundary=(.+)$/', $request->getHeaderLine('Content-Type'), $b);
            $doc = ['name' => '', 'caption' => '', 'bytes' => ''];
            foreach (explode('--'.$b[1], (string) $request->getBody()) as $part) {
                if (preg_match('/name="document"; filename="([^"]+)".*?\r\n\r\n(.*)\r\n$/s', $part, $m)) {
                    $doc['name'] = $m[1];
                    $doc['bytes'] = $m[2];
                } elseif (preg_match('/name="caption".*?\r\n\r\n(.*)\r\n$/s', $part, $m)) {
                    $doc['caption'] = $m[1];
                }
            }
            $out[] = $doc;
        }

        return $out;
    }

    /** @return array<string,string> entry name => contents */
    private function unzip(string $bytes, ?string $password = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'the upload is a valid ZIP');
        if ($password !== null) {
            $zip->setPassword($password);
        }
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $out;
    }

    private function runJob(Tenant $tenant, ?string $password = null): void
    {
        [$owner] = ExportGate::begin($tenant->id);
        $this->assertNotNull($owner);
        (new ShopExportJob($tenant->id, self::OWNER, 55, $owner, $password))->handle(app(ShopExporter::class), app(ExportPackager::class));
    }

    private function sentText(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request']) && ! str_ends_with($r['request']->getUri()->getPath(), 'sendDocument')) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    // ── shape ───────────────────────────────────────────────────────────

    /**
     * The owner's server arrangement and who blocked the bot both leave with the shop: the servers in
     * the order customers see them, with the position spelled out, and each customer's block date.
     */
    public function test_the_server_order_and_the_blocked_mark_are_exported(): void
    {
        [$tenant] = $this->shop();
        $second = Panel::create(['tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'هلند', 'base_url' => 'https://h2.example.com']);
        PanelOrder::moveTo($second, 1);
        BroadcastReach::unreachable($tenant->id, [self::CUSTOMER]);
        [, $dir] = $this->build($tenant);

        $servers = $this->document($dir, 'catalog')['servers'];
        $this->assertSame('هلند', $servers[0]['name']);
        $this->assertSame([1, 2], array_column($servers, 'position'));

        $customer = collect($this->records($dir, 'customers'))->firstWhere('telegram_id', self::CUSTOMER);
        $this->assertNotNull($customer['blocked_bot_at']);
        $this->assertNull(collect($this->records($dir, 'customers'))->firstWhere('telegram_id', self::INVITER)['blocked_bot_at']);
    }

    public function test_every_section_has_its_documented_shape_and_points_by_public_identifiers(): void
    {
        [$tenant] = $this->shop();
        [$built, $dir] = $this->build($tenant);

        foreach (ExportSchema::sectionsFor(false) as $section) {
            $this->assertArrayHasKey($section, $built['sections']);
            foreach ($this->records($dir, $section) as $row) {
                $this->assertSame(array_keys(ExportSchema::fields($section)), array_keys($row), "{$section} drifted from its schema");
            }
        }

        $customer = collect($this->records($dir, 'customers'))->firstWhere('telegram_id', self::CUSTOMER);
        $this->assertSame('989121112233', $customer['phone']);
        $this->assertSame('وی‌آی‌پی', $customer['group']);
        $this->assertSame(45000, $customer['wallet_balance']);
        $this->assertSame(self::INVITER, $customer['inviter_telegram_id']);
        $this->assertTrue($customer['is_trusted']);

        $order = $this->records($dir, 'orders')[0];
        $service = $this->records($dir, 'services')[0];
        $payment = $this->records($dir, 'payments')[0];
        $this->assertSame($order['tracking_code'], $service['order_tracking_code']);
        $this->assertSame($order['tracking_code'], $payment['order_tracking_code']);
        $this->assertSame('buy', $order['kind']);
        $this->assertNull($order['cost'], 'a shop is not shown a wholesale cost it never paid');
        $this->assertSame('maryam_42', $service['username']);
        $this->assertSame('https://sub.example.com/s/maryam', $service['subscription_link']);
        $this->assertSame(5.0, (float) $service['used_gb']);
        $this->assertStringContainsString('آلمان', $service['server']);

        $catalog = $this->document($dir, 'catalog');
        $this->assertSame($service['plan_ref'], $catalog['plans'][0]['ref'], 'a service points at its plan by the same ref the catalog uses');
        $this->assertMatchesRegularExpression('/^P-[0-9a-f]{10}$/', $catalog['plans'][0]['ref']);
        $this->assertSame(150000, $catalog['plans'][0]['reseller_price']);
        $this->assertSame(['🇩🇪 فرانکفورت'], $catalog['plans'][0]['servers']);
        $this->assertSame('متن تحویل طلایی', $catalog['plans'][0]['activation_text']);
        $this->assertSame($catalog['plans'][0]['ref'], $catalog['info_blocks'][0]['plan_ref']);

        $ticket = $this->records($dir, 'tickets')[0];
        $this->assertSame(['shared', 'internal'], array_column($ticket['messages'], 'visibility'), 'the staff note is included, and marked internal');
        $this->assertSame('💚', $ticket['messages'][0]['staff_reaction']);
        $this->assertSame(['type' => 'photo', 'name' => 'shot.jpg', 'mime' => null, 'size' => null], $ticket['messages'][0]['attachment']);

        $this->assertSame(self::INVITER, $this->records($dir, 'referrals')[0]['inviter_telegram_id']);
        $this->assertSame(10000, $this->records($dir, 'referral_rewards')[0]['amount']);
        $this->assertSame('طلایی ۳۰ روزه', $this->records($dir, 'raffles')[0]['prizes'][0]['plan']);
        $this->assertSame(['🖥 آلمان'], $this->records($dir, 'discount_codes')[0]['servers']);

        $settings = $this->document($dir, 'settings');
        $this->assertSame([['number' => '6037991234567890', 'holder' => 'علی رضایی', 'group' => null, 'section' => null, 'active' => true]], $settings['card_to_card'], 'the shop\'s own card is its content');
        $this->assertSame('چطور وصل شوم؟', $settings['faq'][0]['q']);
        $this->assertSame(['days' => 1], $settings['trial'], 'a credential-shaped key nested in a setting is stripped');
        $this->assertSame('https://site.example.com/p', $settings['custom_menu_buttons'][0]['value'], 'credentials in a URL are stripped');
    }

    /** No `id`, no `*_id` — only Telegram ids, which are public. Walks every value of every file. */
    public function test_no_internal_database_id_is_exported(): void
    {
        [$tenant] = $this->shop();
        [, $dir] = $this->build($tenant);

        $offending = [];
        $walk = function (mixed $value, string $path) use (&$walk, &$offending) {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $item) {
                if (is_string($key) && ($key === 'id' || (str_ends_with($key, '_id') && ! str_ends_with($key, 'telegram_id')) || str_ends_with($key, '_ids'))) {
                    $offending[] = "{$path}.{$key}";
                }
                $walk($item, "{$path}.{$key}");
            }
        };
        foreach (glob("{$dir}/*.json") as $file) {
            $walk(json_decode((string) file_get_contents($file), true), basename($file));
        }

        $this->assertSame([], $offending);
    }

    // ── secrets ─────────────────────────────────────────────────────────

    public function test_no_secret_reaches_any_byte_of_the_zip(): void
    {
        [$tenant] = $this->shop();
        $this->resellerBot($tenant, Plan::first());

        $this->runJob($tenant);

        $uploads = $this->uploads();
        $this->assertCount(1, $uploads);
        $files = $this->unzip($uploads[0]['bytes']);
        $this->assertArrayHasKey('manifest.json', $files);
        $this->assertArrayHasKey('README.txt', $files);
        $this->assertArrayHasKey('resellers.json', $files);
        $all = implode("\n", $files).$uploads[0]['caption'];

        // Hashes are secrets too: the plaintext never reaches them, the stored hash must not leave.
        $hashes = [
            'reseller_hash' => (string) Reseller::first()->getAttributes()['password'],
            'admin_hash' => (string) TenantAdmin::first()->getAttributes()['password'],
        ];
        foreach (self::SECRETS + $hashes as $what => $secret) {
            $this->assertStringNotContainsString($secret, $all, "the {$what} secret leaked into the export");
        }
        $this->assertStringContainsString('3333333', $all, 'the owner\'s own server cost is their business data (a reseller never sees it)');
        $this->assertStringContainsString('6037991234567890', $all, 'but the card customers are shown is');
    }

    // ── isolation ───────────────────────────────────────────────────────

    public function test_another_shops_rows_never_appear(): void
    {
        [$tenant] = $this->shop();
        [$other] = $this->shop('other', 'otherbot');
        $stranger = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 999001, 'first_name' => 'STRANGER-CUSTOMER']);
        Order::create(['tenant_id' => $other->id, 'bot_user_id' => $stranger->id, 'type' => 'new', 'status' => 'paid', 'amount' => 987654, 'discount_code' => 'STRANGERCODE']);
        DiscountCode::create(['tenant_id' => $other->id, 'code' => 'STRANGERCODE', 'type' => 'fixed', 'value' => 1]);
        Plan::where('tenant_id', $other->id)->update(['name' => 'STRANGER-PLAN']);

        [$built, $dir] = $this->build($tenant);
        $all = implode("\n", array_map('file_get_contents', glob("{$dir}/*")));

        foreach (['STRANGER-CUSTOMER', '999001', '987654', 'STRANGERCODE', 'STRANGER-PLAN'] as $marker) {
            $this->assertStringNotContainsString($marker, $all);
        }
        $this->assertSame(4, $built['sections']['customers']['records'], 'owner, scoped admin, inviter and customer — this shop\'s four');
        $this->assertSame(1, $built['sections']['orders']['records']);
    }

    public function test_a_reseller_bot_exports_its_own_customers_with_its_wholesale_cost_and_nothing_of_the_parent(): void
    {
        [$parent, $plan] = $this->shop();
        $bot = $this->resellerBot($parent, $plan);

        [$built, $dir] = $this->build($bot->fresh());

        $this->assertArrayNotHasKey('resellers', $built['sections'], 'a reseller bot has no resellers of its own to list');
        $this->assertFileDoesNotExist("{$dir}/resellers.json");

        $customers = array_column($this->records($dir, 'customers'), 'telegram_id');
        sort($customers);
        $this->assertSame([self::RESELLER, self::RESELLER_CUSTOMER], $customers);

        $orders = $this->records($dir, 'orders');
        $this->assertCount(1, $orders);
        $this->assertSame(230000, $orders[0]['amount']);
        $this->assertSame(120000, $orders[0]['cost'], 'its cost is the wholesale its credit paid');
        $this->assertSame([], $this->records($dir, 'services'));
        $this->assertSame([], $this->records($dir, 'payments'));

        $catalog = $this->document($dir, 'catalog');
        $this->assertCount(1, $catalog['plans'], 'the plans it sells are its parent\'s');
        $this->assertNull($catalog['plans'][0]['reseller_price'], 'never the parent\'s base wholesale figure');
        $this->assertSame(150000, $catalog['plans'][0]['wholesale_cost'], 'what its credit pays for the plan (the typed reseller price)');
        $this->assertSame([], $catalog['servers'], 'the parent\'s servers are not its to list');
        $this->assertSame([], $catalog['plans'][0]['group_prices']);

        $all = implode("\n", array_map('file_get_contents', glob("{$dir}/*")));
        foreach ([(string) self::CUSTOMER, '989121112233', 'مریم', 'OFF10', 'GIFT50', '3333333', 'وصل نمی‌شود'] as $parentOnly) {
            // Whole tokens only: «7101» inside a timestamp or another id is not the parent's customer.
            $this->assertDoesNotMatchRegularExpression('/(?<![0-9])'.preg_quote($parentOnly, '/').'(?![0-9])/u', $all, "the parent's «{$parentOnly}» reached the reseller's export");
        }
        $this->assertSame('فروشگاه نماینده', $this->document($dir, 'settings')['shop_name']);
        $this->assertStringNotContainsString('6037991234567890', $all, 'nor the parent\'s card');
    }

    // ── files ───────────────────────────────────────────────────────────

    public function test_the_csv_copies_open_in_excel(): void
    {
        [$tenant] = $this->shop();
        [, $dir] = $this->build($tenant);

        foreach (['customers', 'services', 'orders', 'payments', 'wallet_transactions'] as $section) {
            $csv = (string) file_get_contents("{$dir}/{$section}.csv");
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, "{$section}.csv has no BOM — Excel would garble the Persian");
            $this->assertSame(array_keys(ExportSchema::fields($section)), str_getcsv(strtok(substr($csv, 3), "\n"), ',', '"', ''));
        }

        $customers = (string) file_get_contents("{$dir}/customers.csv");
        $this->assertStringContainsString('مریم', $customers);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $customers, 'a formula in a note is neutralised');
        $this->assertFileDoesNotExist("{$dir}/tickets.csv", 'only the tabular sections get a CSV');
    }

    public function test_a_large_export_is_split_into_parts_that_each_open_on_their_own(): void
    {
        [$tenant, , $customer] = $this->shop();
        for ($i = 0; $i < 400; $i++) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 800000 + $i, 'first_name' => 'مشتری '.bin2hex(random_bytes(24))]);
        }
        config(['backup.shop_export.part_bytes' => 40_000, 'backup.shop_export.file_bytes' => 8_000]);

        $this->runJob($tenant);

        $uploads = $this->uploads();
        $of = count($uploads);
        $this->assertGreaterThan(1, $of, 'a tiny part limit splits the export');

        $telegramIds = [];
        foreach ($uploads as $i => $upload) {
            $files = $this->unzip($upload['bytes']);
            $manifest = json_decode($files['manifest.json'], true);
            $this->assertSame(['number' => $i + 1, 'of' => $of], array_intersect_key($manifest['part'], ['number' => 1, 'of' => 1]));
            $this->assertStringContainsString('بخش '.Num::persian((string) ($i + 1)).' از '.Num::persian((string) $of), $upload['caption']);
            $this->assertStringContainsString('از '.$of, $files['README.txt']);
            $this->assertSame(404, $manifest['sections']['customers']['records']);
            $this->assertStringEndsWith("of{$of}.zip", $upload['name']);
            $this->assertLessThanOrEqual(40_000, strlen($upload['bytes']), 'every part stays under the upload limit');

            foreach ($files as $name => $contents) {
                if (preg_match('/^customers(-\d+)?\.json$/', $name)) {
                    array_push($telegramIds, ...array_column(json_decode($contents, true)['records'], 'telegram_id'));
                }
            }
        }

        $this->assertCount(404, $telegramIds, 'every customer is in exactly one part');
        $this->assertCount(404, array_unique($telegramIds));
    }

    // ── the job ─────────────────────────────────────────────────────────

    public function test_the_job_sends_the_zip_edits_the_status_message_and_leaves_nothing_on_disk(): void
    {
        [$tenant] = $this->shop();
        $this->runJob($tenant);

        $this->assertCount(1, $this->uploads());
        $this->assertStringContainsString('shopbot-export-', $this->uploads()[0]['name']);
        $this->assertStringContainsString('خروجی آماده شد', $this->sentText());
        $this->assertStringContainsString('"message_id":55', $this->sentText(), 'the ⏳ message is the one edited');
        $this->assertSame([], glob(ExportFiles::tenantDir($tenant->id).'/*') ?: []);
        $this->assertFalse(ExportGate::running($tenant->id), 'the lock is released');
        $this->assertSame(1, AuditLog::where('action', 'shop.export')->count());
        // Asked for by a person, so it is theirs: the admin is the actor, not just the destination.
        $row = AuditLog::where('action', 'shop.export')->sole();
        $this->assertSame(self::OWNER, (int) $row->actor_id);
        $this->assertSame(self::OWNER, $row->changes['chat_id']);
        $this->assertFalse($row->changes['automatic']);
    }

    public function test_a_failed_export_tells_the_owner_releases_the_lock_and_cleans_up(): void
    {
        [$tenant] = $this->shop();
        $this->app->instance(ShopExporter::class, new class(app(PricingService::class)) extends ShopExporter
        {
            public function build(Tenant $tenant, string $dir, int $fileBytes): array
            {
                mkdir($dir, 0700, true);
                file_put_contents("{$dir}/customers.json", 'half-written');

                throw new RuntimeException('disk exploded');
            }
        });

        $this->runJob($tenant);

        $this->assertSame([], $this->uploads());
        $this->assertStringContainsString('ساخت خروجی ناموفق بود', $this->sentText());
        $this->assertStringNotContainsString('disk exploded', $this->sentText(), 'the owner reads Persian, not the exception');
        $this->assertSame([], glob(ExportFiles::tenantDir($tenant->id).'/*') ?: [], 'the half-written run is deleted');
        $this->assertFalse(ExportGate::running($tenant->id));
        $this->assertSame(0, ExportGate::cooldownLeft($tenant->id), 'a failure does not cost the owner their hour');
    }

    public function test_a_password_encrypts_every_entry_with_aes256(): void
    {
        if (! ExportPackager::supportsEncryption()) {
            $this->markTestSkipped('This PHP build cannot write AES-256 zips.');
        }
        [$tenant] = $this->shop();

        $this->runJob($tenant, 'correct horse battery');

        $bytes = $this->uploads()[0]['bytes'];
        $path = tempnam(sys_get_temp_dir(), 'enc');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $zip->open($path);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($i)['encryption_method'], $zip->getNameIndex($i).' is not encrypted');
        }
        $this->assertFalse($zip->getFromName('customers.json'), 'unreadable without the password');
        $zip->close();
        @unlink($path);

        $this->assertStringContainsString('مریم', $this->unzip($bytes, 'correct horse battery')['customers.json']);
        $this->assertStringNotContainsString('correct horse battery', $this->sentText().$this->uploads()[0]['caption']);
    }

    // ── the screen ──────────────────────────────────────────────────────

    public function test_the_owner_reaches_it_from_settings_and_search(): void
    {
        [$tenant] = $this->shop();

        $this->tap($tenant, 'admin:tools', self::OWNER);
        $this->assertButton('admin:dataexport');

        $this->tap($tenant, 'admin:dataexport', self::OWNER);
        $this->assertStringContainsString('خروجی کامل اطلاعات', $this->screenText());
        $this->assertStringContainsString('توکن ربات', $this->screenText(), 'the screen says what is left out');
        $this->assertButton('dxask');

        $this->tap($tenant, 'dxask', self::OWNER);
        $this->assertButton('dxgo');
        $this->assertButton('admin:dataexport');

        $found = array_column(AdminMap::search('بکاپ json', fn () => true), 'cb');
        $this->assertContains('admin:dataexport', $found);
    }

    public function test_only_a_full_owner_may_export(): void
    {
        Queue::fake();
        [$tenant] = $this->shop();

        foreach ([self::SCOPED, self::CUSTOMER] as $who) {
            $this->tap($tenant, 'admin:dataexport', $who);
            $this->assertStringNotContainsString('ساخت خروجی', $this->screenText());
            $this->tap($tenant, 'dxgo', $who);
        }

        Queue::assertNothingPushed();
        $this->assertFalse(ExportGate::running($tenant->id));
    }

    public function test_the_reseller_opens_their_own_export_from_their_menu(): void
    {
        Queue::fake();
        [$parent, $plan] = $this->shop();
        $bot = $this->resellerBot($parent, $plan);

        $this->tap($bot, 'rgrp:settings', self::RESELLER);
        $this->assertButton('admin:dataexport');

        $this->tap($bot, 'dxgo', self::RESELLER);
        Queue::assertPushed(ShopExportJob::class, fn (ShopExportJob $job) => $job->tenantId === $bot->id && $job->chatId === self::RESELLER);
    }

    public function test_one_export_an_hour_and_a_double_tap_starts_one(): void
    {
        Queue::fake();
        [$tenant] = $this->shop();

        $this->tap($tenant, 'dxgo', self::OWNER);
        $this->assertStringContainsString('در حال آماده‌سازی', $this->screenText());

        // The job never ran (the queue is faked), so the lock is still held: a second tap is a double tap.
        $this->tap($tenant, 'dxgo', self::OWNER);
        $this->assertStringContainsString('در حال ساخت', $this->alerts());
        Queue::assertPushed(ShopExportJob::class, 1);

        // The run finishes; the hour still stands.
        $job = Queue::pushed(ShopExportJob::class)->first();
        ExportGate::release($tenant->id, $job->lockOwner);
        $this->tap($tenant, 'dxgo', self::OWNER);
        $this->assertStringContainsString('هر ساعت یک خروجی', $this->alerts());
        Queue::assertPushed(ShopExportJob::class, 1);

        $this->travel(61)->minutes();
        $this->tap($tenant, 'dxgo', self::OWNER);
        Queue::assertPushed(ShopExportJob::class, 2);
        $this->assertSame(2, AuditLog::where('action', 'shop.export.requested')->count(), 'each started run is audited, a refused tap is not');
    }

    /** The lock on its own, with the hour already over: a run still going blocks the next one. */
    public function test_a_running_export_blocks_another_even_when_the_hour_is_up(): void
    {
        Queue::fake();
        [$tenant] = $this->shop();
        [$owner] = ExportGate::begin($tenant->id);
        ExportGate::forgiveCooldown($tenant->id);

        $this->tap($tenant, 'dxgo', self::OWNER);

        $this->assertStringContainsString('در حال ساخت', $this->alerts());
        Queue::assertNothingPushed();

        ExportGate::release($tenant->id, $owner);
        $this->tap($tenant, 'dxgo', self::OWNER);
        Queue::assertPushed(ShopExportJob::class, 1);
    }

    public function test_the_password_step_takes_the_password_deletes_it_and_never_stores_it(): void
    {
        if (! ExportPackager::supportsEncryption()) {
            $this->markTestSkipped('This PHP build cannot write AES-256 zips.');
        }
        Queue::fake();
        [$tenant] = $this->shop();
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();

        $this->tap($tenant, 'dxask', self::OWNER);
        $this->assertButton('dxpass');
        $this->tap($tenant, 'dxpass', self::OWNER);
        $this->assertArmed($owner, 'dxpassword');
        $this->assertButton('dxgo', 'the step offers «بدون رمز»');
        $this->assertButton('cancel');

        $this->say($tenant, 'short', self::OWNER);
        $this->assertStringContainsString('بین', $this->screenText());
        $this->assertArmed($owner, 'dxpassword');
        Queue::assertNothingPushed();

        $calls = $this->say($tenant, 'my secret phrase 42', self::OWNER);

        $this->assertContains('deleteMessage', array_column($calls, 'method'), 'the message carrying the password is deleted');
        Queue::assertPushed(ShopExportJob::class, fn (ShopExportJob $job) => $job->password === 'my secret phrase 42');
        $this->assertStringContainsString('در حال آماده‌سازی', $this->screenText());
        $this->assertStringNotContainsString('my secret phrase 42', json_encode($this->allCalls, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('my secret phrase 42', json_encode($owner->fresh()->meta, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('my secret phrase 42', json_encode(AuditLog::all()->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertNull($owner->fresh()->meta['awaiting'] ?? null);
    }

    public function test_cancel_on_the_password_step_returns_to_the_export_screen(): void
    {
        Queue::fake();
        [$tenant] = $this->shop();
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
        $owner->update(['meta' => ['awaiting' => 'dxpassword']]);

        $this->cancelWizard($tenant, self::OWNER);

        $this->assertNoWizard($owner);
        $this->assertStringContainsString('خروجی کامل اطلاعات', $this->screenText());
        Queue::assertNothingPushed();
    }

        public function test_every_section_the_export_grew_into_carries_its_rows(): void
    {
        [$tenant, $plan, $customer] = $this->shop();
        $this->enrich($tenant, $plan, $customer);

        [$built, $dir] = $this->build($tenant->fresh());

        foreach (ExportSchema::sectionsFor(false) as $section) {
            foreach ($this->records($dir, $section) as $row) {
                $this->assertSame(array_keys(ExportSchema::fields($section)), array_keys($row), "{$section} drifted from its schema");
            }
        }
        foreach (['manual_configs', 'refund_requests', 'replacement_requests', 'discount_redemptions', 'gift_redemptions',
            'cashback_rules', 'cashback_rewards', 'feedback', 'scheduled_broadcasts', 'admins', 'activity_log'] as $section) {
            $this->assertGreaterThan(0, $built['sections'][$section]['records'], "{$section} is empty");
        }

        $order = $this->records($dir, 'orders')[0];
        $this->assertSame(220000, $order['base_amount']);
        $this->assertSame('maryam_42', $order['service_username']);
        $this->assertSame(0.5, $order['extra_gb']);
        $this->assertSame(['mode' => 'other', 'username' => 'friend', 'telegram_id' => 5550001], $order['recipient']);
        $this->assertSame('a@b.c', $order['form_answers'][0]['value']);
        $this->assertNull($order['form_answers'][1]['value'], 'a file answer is a Telegram handle; its name is what travels');
        $this->assertSame('id.jpg', $order['form_answers'][1]['file_name']);

        $service = $this->records($dir, 'services')[0];
        $this->assertSame(0.5, $service['volume_gb'], 'half a gigabyte stays half a gigabyte');
        $this->assertSame('گوشی مامان', $service['name']);
        $this->assertSame('رمز وای‌فای خانه', $service['personal_note']);
        $this->assertTrue($service['auto_renew']);

        $stock = $this->records($dir, 'manual_configs')[0];
        $this->assertSame('vless://stock-item@9.9.9.9:443#stock', $stock['content'], 'the stock IS the owner\'s product');
        $this->assertSame($stock['ref'], $this->records($dir, 'replacement_requests')[0]['item_ref']);

        $this->assertSame('OFF10', $this->records($dir, 'discount_redemptions')[0]['code']);
        $this->assertSame('GIFT50', $this->records($dir, 'gift_redemptions')[0]['code']);
        $this->assertSame($this->records($dir, 'cashback_rules')[0]['ref'], $this->records($dir, 'cashback_rewards')[0]['rule_ref']);
        $this->assertSame('maryam_42', $this->records($dir, 'feedback')[0]['service_username']);
        $this->assertTrue($this->records($dir, 'scheduled_broadcasts')[0]['has_photo']);

        $admins = collect($this->records($dir, 'admins'))->keyBy('telegram_id');
        $this->assertSame('full', $admins[self::OWNER]['access']);
        $this->assertSame('owner', $admins[self::OWNER]['web_login']);
        $this->assertSame(['settings'], $admins[self::SCOPED]['scopes']);
        $this->assertSame('scoped', $admins[self::SCOPED]['access']);

        $log = $this->records($dir, 'activity_log')[0];
        $this->assertSame(['plan.updated', 'telegram', self::OWNER, 'plan'], [$log['action'], $log['actor'], $log['actor_telegram_id'], $log['subject']]);
        $this->assertSame(['price' => 200000], $log['changes'], 'a row id inside the changes is scrubbed');

        $catalog = $this->document($dir, 'catalog');
        $this->assertSame('ایمیل شما', $catalog['order_form_fields'][0]['label']);
        $this->assertSame($catalog['plans'][0]['ref'], $catalog['order_form_fields'][0]['plan_ref']);
        $this->assertSame(1500, $catalog['price_tiers'][0]['price_per_gb']);
        $this->assertSame(0.5, $catalog['server_transfers'][0]['volume_ratio']);
        $this->assertSame(3333333, $catalog['servers'][0]['monthly_cost']);

        $settings = $this->document($dir, 'settings');
        $this->assertSame(['threshold' => 7], $settings['other']['brand_new_setting'], 'a setting nobody listed yet still leaves with the shop');
        $this->assertSame(['low_stock' => 3], $settings['other']['notify']);
        foreach (array_keys(ExportSchema::BRANDING_EXCLUDED) as $key) {
            $this->assertArrayNotHasKey($key, $settings['other']);
        }
    }

    public function test_the_grown_export_still_carries_no_secret_and_no_row_id(): void
    {
        [$tenant, $plan, $customer] = $this->shop();
        $this->enrich($tenant, $plan, $customer);

        $this->runJob($tenant->fresh());

        $files = $this->unzip($this->uploads()[0]['bytes']);
        $all = implode("\n", $files);
        foreach (self::SECRETS as $what => $secret) {
            $this->assertStringNotContainsString($secret, $all, "the {$what} secret leaked into the export");
        }
        $this->assertStringContainsString('vless://stock-item@9.9.9.9:443#stock', $all);
        $this->assertStringContainsString('manual_configs.json', $files['README.txt'], 'the README warns about the stock file');

        $offending = [];
        $walk = function (mixed $value, string $path) use (&$walk, &$offending) {
            foreach (is_array($value) ? $value : [] as $key => $item) {
                if (is_string($key) && ($key === 'id' || (str_ends_with($key, '_id') && ! str_ends_with($key, 'telegram_id')) || str_ends_with($key, '_ids'))) {
                    $offending[] = "{$path}.{$key}";
                }
                $walk($item, "{$path}.{$key}");
            }
        };
        foreach ($files as $name => $contents) {
            if (str_ends_with($name, '.json') && $name !== 'manifest.json') {
                $walk(json_decode($contents, true), $name);
            }
        }
        $this->assertSame([], $offending);
    }

            /** PlanField is tenant-scoped; the parent's questions have to be read across the scope from a reseller's bot. */
    public function test_a_reseller_bot_exports_the_order_form_its_customers_are_asked(): void
    {
        [$parent, $plan] = $this->shop();
        $bot = $this->resellerBot($parent, $plan);
        PlanField::create(['tenant_id' => $parent->id, 'plan_id' => $plan->id, 'key' => 'uid', 'label' => 'آیدی بازی', 'type' => 'text']);

        [, $dir] = $this->build($bot->fresh());

        $this->assertSame(['آیدی بازی'], array_column($this->document($dir, 'catalog')['order_form_fields'], 'label'));
    }

    public function test_the_activity_log_covers_the_last_twelve_months_only(): void
    {
        [$tenant] = $this->shop();
        AuditLog::record($tenant->id, 'recent.thing', self::OWNER);
        $old = AuditLog::create(['tenant_id' => $tenant->id, 'action' => 'ancient.thing']);
        $old->forceFill(['created_at' => now()->subMonths(13)])->save();

        [, $dir] = $this->build($tenant);

        $this->assertSame(['recent.thing'], array_column($this->records($dir, 'activity_log'), 'action'));
    }

    // ── bug review ──────────────────────────────────────────────────────

    /**
     * A 45 MB part does not upload in the bot's default 30-second HTTP timeout over a slow or proxied
     * link — every large export died at the first part. Each upload gets a timeout sized to its file.
     */
    public function test_each_part_is_uploaded_with_a_timeout_sized_to_its_file(): void
    {
        [$tenant] = $this->shop();
        config(['services.telegram.timeout' => 30]);

        $this->runJob($tenant);

        $uploads = array_values(array_filter($this->sender->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_ends_with($r['request']->getUri()->getPath(), 'sendDocument')));
        $this->assertCount(1, $uploads);
        $this->assertSame(ShopExportJob::uploadTimeout(45 * 1024 * 1024), 420);
        $this->assertGreaterThanOrEqual(ShopExportJob::uploadTimeout(1), (int) ($uploads[0]['options']['timeout'] ?? 0),
            'the upload carries its own timeout, not the 30-second default');
        $this->assertGreaterThan(30, (int) ($uploads[0]['options']['timeout'] ?? 0));
    }

    /**
     * Horizon killing the worker (a timeout, a deploy) skips handle()'s `finally`. failed() is all that
     * runs, and it used to leave the whole customer list on disk until the next day's sweep and the
     * owner looking at «⏳ در حال آماده‌سازی…» for ever.
     */
    public function test_a_killed_run_deletes_its_files_and_tells_the_owner(): void
    {
        [$tenant] = $this->shop();
        [$owner] = ExportGate::begin($tenant->id);
        $job = new ShopExportJob($tenant->id, self::OWNER, 55, $owner);
        mkdir($job->runDir(), 0700, true);
        file_put_contents($job->runDir().'/customers.json', '{"phone":"989121112233"}');

        $job->failed(new TimeoutExceededException('timed out'));

        $this->assertDirectoryDoesNotExist($job->runDir());
        $this->assertFalse(ExportGate::running($tenant->id));
        $this->assertSame(0, ExportGate::cooldownLeft($tenant->id));
        $this->assertStringContainsString('ساخت خروجی ناموفق بود', $this->sentText());
        $this->assertStringContainsString('"message_id":55', $this->sentText(), 'the ⏳ message is the one corrected');
    }

    /** The lock must outlive the job, and the job must finish before Redis hands it to another worker. */
    public function test_the_lock_the_job_timeout_and_the_queue_agree(): void
    {
        $job = new ShopExportJob(1, 1, null, 'x');

        $this->assertSame('bulk', $job->queue);
        $this->assertArrayHasKey('bulk', config('horizon.defaults'), 'nothing would ever run the export');
        $this->assertContains('bulk', (array) config('horizon.defaults.bulk.queue'));
        $this->assertGreaterThan($job->timeout, ExportGate::LOCK_SECONDS, 'a killed worker\'s lock expires on its own');
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), $job->timeout, 'else Redis re-reserves a running export');
        $this->assertGreaterThanOrEqual(3 * ShopExportJob::uploadTimeout(45 * 1024 * 1024), $job->timeout, 'room to upload three full parts');
    }

    /** A failed upload of part 2 of 3 says which parts DID arrive, rather than «nothing was sent». */
    public function test_a_failure_midway_through_the_parts_says_how_many_arrived(): void
    {
        [$tenant] = $this->shop();
        for ($i = 0; $i < 400; $i++) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 800000 + $i, 'first_name' => 'مشتری '.bin2hex(random_bytes(24))]);
        }
        config(['backup.shop_export.part_bytes' => 40_000, 'backup.shop_export.file_bytes' => 8_000]);
        $this->sender->willReceive(['message_id' => 901, 'date' => time(), 'chat' => ['id' => self::OWNER, 'type' => 'private']]);
        $this->sender->willReceive(['error' => 'x'], ok: false);

        $this->runJob($tenant);

        $text = $this->sentText();
        $this->assertStringContainsString('ساخت خروجی ناموفق بود', $text);
        $this->assertStringContainsString('بخش ۱', $text, 'the owner is told part 1 arrived and the rest did not');
        $this->assertSame([], glob(ExportFiles::tenantDir($tenant->id).'/*') ?: []);
        $this->assertFalse(ExportGate::running($tenant->id));
    }

    /** A password reaching a stack trace reaches the log: the first 15 characters of it, at least. */
    public function test_the_password_never_appears_in_a_stack_trace(): void
    {
        try {
            (new ExportPackager)->pack('/nonexistent/export/dir', [], 'x', 100_000, fn () => ['a.txt' => 'b'], 'hunter2-correct-horse');
            $this->fail('packing into a missing directory must throw');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('hunter2', $e->getTraceAsString());
        }

        foreach ([[ShopExportScreen::class, 'savePassword', 'text'], [TextRouter::class, 'route', 'text']] as [$class, $method, $param]) {
            $p = collect((new \ReflectionMethod($class, $method))->getParameters())->firstWhere('name', $param);
            $this->assertNotEmpty($p->getAttributes(\SensitiveParameter::class), "{$class}::{$method}(\${$param}) carries a typed password");
        }
    }

    /**
     * «۱۲۳۴۵۶۷۸» typed on a phone is not «12345678» typed into 7-Zip on a PC, and zip tools disagree
     * on how a non-ASCII password is encoded. Such a password produced a file its owner could not open.
     */
    public function test_a_password_that_zip_tools_cannot_agree_on_is_refused(): void
    {
        if (! ExportPackager::supportsEncryption()) {
            $this->markTestSkipped('This PHP build cannot write AES-256 zips.');
        }
        Queue::fake();
        [$tenant] = $this->shop();
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
        $owner->update(['meta' => ['awaiting' => 'dxpassword']]);

        foreach (['۱۲۳۴۵۶۷۸۹', 'رمزعبورمن۱۲'] as $password) {
            $this->say($tenant, $password, self::OWNER);
            $this->assertStringContainsString('انگلیسی', $this->screenText());
            $this->assertArmed($owner, 'dxpassword');
        }
        Queue::assertNothingPushed();

        $this->say($tenant, 'Plain ASCII pass 1!', self::OWNER);
        Queue::assertPushed(ShopExportJob::class, 1);
    }

    /** A service on a multi-location panel used to cost one query each — 100 000 of them for a big shop. */
    public function test_service_locations_are_resolved_without_a_query_per_service(): void
    {
        [$tenant, , $customer] = $this->shop();
        $panel = Panel::where('tenant_id', $tenant->id)->first();
        Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'آمستردام', 'flag' => '🇳🇱', 'external_ref' => 'in-7']);
        for ($i = 0; $i < 200; $i++) {
            Account::create(['tenant_id' => $tenant->id, 'order_id' => Order::where('tenant_id', $tenant->id)->value('id'), 'bot_user_id' => $customer->id, 'panel_id' => $panel->id, 'external_id' => "multi_{$i}",
                'status' => 'active', 'location_refs' => ['in-7', 'gone-1']]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        [, $dir] = $this->build($tenant);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $service = collect($this->records($dir, 'services'))->firstWhere('username', 'multi_0');
        $this->assertSame('🇳🇱 آمستردام، gone-1 (در پنل نیست)', $service['location']);
        $this->assertLessThan(150, $queries, "the whole export ran {$queries} queries");
    }

    public function test_a_shop_with_nothing_in_it_exports_every_section_empty(): void
    {
        $tenant = Tenant::create(['slug' => 'bare', 'name' => 'Bare', 'type' => 'seller', 'status' => 'active', 'bot_token' => '1:x', 'bot_username' => 'barebot']);

        $this->runJob($tenant);

        $files = $this->unzip($this->uploads()[0]['bytes']);
        $manifest = json_decode($files['manifest.json'], true);
        foreach (ExportSchema::sectionsFor(false) as $section) {
            $this->assertSame(0, $manifest['sections'][$section]['records'], "{$section} should be empty");
            $this->assertSame([], json_decode($files["{$section}.json"], true)['records']);
        }
        $this->assertSame([], json_decode($files['settings.json'], true)['settings']['card_to_card']);
    }

    /** A paused card («⏸») is exported as paused — in whatever spelling the stored flag took. */
    public function test_paused_cards_are_exported_as_paused(): void
    {
        $tenant = Tenant::create(['slug' => 'paused', 'name' => 'P', 'type' => 'seller', 'status' => 'active', 'bot_token' => '1:p', 'bot_username' => 'pausedbot',
            'payment_config' => ['card' => ['cards' => [
                ['number' => '6037991122334455', 'holder' => 'A', 'active' => false],
                ['number' => '6219861012345673', 'holder' => 'B', 'active' => 'false'],
                ['number' => '5022291012345672', 'holder' => 'C'],
            ]]]]);

        [, $dir] = $this->build($tenant);

        $this->assertSame([false, false, true], array_column($this->document($dir, 'settings')['card_to_card'], 'active'));
    }

    /**
     * Old rows outlive what they point at: a deleted plan (orders.plan_id goes null), a deleted server
     * named in a code's JSON, a deleted customer named in an order's meta. None may crash the export.
     */
    public function test_rows_whose_plan_server_or_customer_is_gone_still_export(): void
    {
        [$tenant, $plan] = $this->shop();
        $order = Order::where('tenant_id', $tenant->id)->first();
        $gone = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7999, 'first_name' => 'رفته']);
        $order->update(['meta' => ['account_id' => 999999, 'location_id' => 999999]]);
        $doomed = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'حذفی', 'base_url' => 'https://d.example.com']);
        DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'OLDSRV', 'type' => 'fixed', 'value' => 1, 'panel_ids' => [$doomed->id], 'plan_id' => $plan->id]);
        $doomed->delete();
        $gone->delete();
        $plan->delete();

        [$built, $dir] = $this->build($tenant);

        $row = $this->records($dir, 'orders')[0];
        $this->assertSame([null, null, null, null], [$row['plan'], $row['plan_ref'], $row['service_username'], $row['location']]);
        $this->assertSame([], collect($this->records($dir, 'discount_codes'))->firstWhere('code', 'OLDSRV')['servers']);
        $this->assertSame('📦 پلن حذف‌شده', $this->records($dir, 'raffles')[0]['prizes'][0]['label']);
        $this->assertSame([], $this->document($dir, 'catalog')['plans']);
    }

    public function test_premium_emoji_huge_text_and_formulas_survive_json_and_csv(): void
    {
        [$tenant, , $customer] = $this->shop();
        $emoji = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji> ویژه';
        InfoBlock::create(['tenant_id' => $tenant->id, 'type' => 'note', 'title' => $emoji, 'body' => str_repeat('متن طولانی ', 20_000)]);
        $customer->update(['first_name' => '@SUM(A1:A9)', 'meta' => ['admin_note' => "خط اول\nخط دوم \"نقل\""]]);

        [, $dir] = $this->build($tenant);

        $blocks = $this->document($dir, 'catalog')['info_blocks'];
        $this->assertSame($emoji, $blocks[1]['title'], 'the premium emoji tag is kept whole');
        $this->assertSame(220_000, mb_strlen($blocks[1]['body']));
        $rows = [];
        $csv = new \SplFileObject("{$dir}/customers.csv");
        $csv->setFlags(\SplFileObject::READ_CSV);
        $csv->setCsvControl(',', '"', '');
        $header = null;
        foreach ($csv as $row) {
            $header ??= array_map(fn ($c) => preg_replace('/^\x{FEFF}/u', '', (string) $c), $row);
            if (($row[0] ?? '') === (string) self::CUSTOMER) {
                $rows[] = $row;
            }
        }
        $this->assertSame("'@SUM(A1:A9)", $rows[0][1], 'a formula in a name is neutralised');
        // By name, not position: a column added to the export must not move the one under test.
        $note = array_search('admin_note', $header, true);
        $this->assertNotFalse($note, 'the customers sheet has an admin_note column');
        $this->assertSame("خط اول\nخط دوم \"نقل\"", $rows[0][$note], 'a multi-line note with quotes round-trips');
        $this->assertSame((string) self::CUSTOMER, $rows[0][0], 'a numeric id is left alone');
    }

    /** Late on a Tehran evening it is already tomorrow — the Jalali stamp and every date follow Tehran, not UTC. */
    public function test_dates_are_tehran_time_and_the_jalali_stamp_is_tehran_too(): void
    {
        $this->travelTo(Carbon::parse('2026-09-29 22:00:00', 'UTC'));
        [$tenant] = $this->shop();

        $this->runJob($tenant);

        $files = $this->unzip($this->uploads()[0]['bytes']);
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertSame('1405/07/08 01:30', $manifest['generated_at_jalali']);
        $this->assertStringEndsWith('+03:30', $manifest['generated_at']);
        $this->assertStringStartsWith('2026-09-30T01:30', json_decode($files['orders.json'], true)['records'][0]['created_at']);
    }

    // ── housekeeping ────────────────────────────────────────────────────

    public function test_the_purge_command_removes_only_runs_older_than_a_day(): void
    {
        $old = ExportFiles::tenantDir(41).'/20260901-0000-aaaa';
        $new = ExportFiles::tenantDir(42).'/20260929-0000-bbbb';
        foreach ([$old, $new] as $dir) {
            mkdir($dir, 0700, true);
            file_put_contents("{$dir}/customers.json", '{}');
        }
        touch($old, time() - 25 * 3600);

        $this->artisan('bot:purge-exports')->assertSuccessful();

        $this->assertDirectoryDoesNotExist($old);
        $this->assertDirectoryDoesNotExist(ExportFiles::tenantDir(41), 'an emptied shop folder goes too');
        $this->assertFileExists("{$new}/customers.json");
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{0:Tenant, 1:Plan, 2:BotUser} */
    // ── the tables the export grew into ─────────────────────────────────

    /** One row in every table the first version of the export left out, with a secret wherever one can live. */
    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{0:Tenant, 1:Plan, 2:BotUser} */
    private function shop(string $slug = 'shop', string $botUsername = 'shopbot'): array
    {
        // The second shop's unique columns need their own values; its secrets are still secrets.
        $own = $slug === 'shop' ? '' : '-'.$slug;
        $t = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::SECRETS['bot_token'], 'bot_username' => $botUsername,
            'webhook_secret' => self::SECRETS['webhook'].$own,
            'branding' => [
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['settings']],
                'name' => 'فروشگاه تست',
                'faqs' => [['q' => 'چطور وصل شوم؟', 'a' => 'با برنامهٔ v2rayNG']],
                'texts' => ['welcome' => 'سلام به فروشگاه'],
                'trial' => ['days' => 1, 'api_key' => self::SECRETS['nested']],
                'custom_menu_buttons' => [['label' => 'سایت', 'value' => 'https://admin:'.self::SECRETS['url_pass'].'@site.example.com/p']],
            ],
            'payment_config' => [
                'card' => ['cards' => [['number' => '6037991234567890', 'holder' => 'علی رضایی']]],
                'gateway' => ['driver' => 'zarinpal', 'merchant_id' => self::SECRETS['merchant']],
            ],
        ]);

        $group = UserGroup::create(['tenant_id' => $t->id, 'name' => 'وی‌آی‌پی', 'discount_percent' => 10]);
        $panel = Panel::create([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => 'https://'.self::SECRETS['panel_user'].':x@'.self::SECRETS['panel_host'].':2053/path',
            'username' => self::SECRETS['panel_user'], 'password' => self::SECRETS['panel_pass'], 'token' => self::SECRETS['panel_token'],
            'monthly_cost' => 3_333_333,
        ]);
        $location = Location::create(['tenant_id' => $t->id, 'panel_id' => $panel->id, 'name' => 'فرانکفورت', 'flag' => '🇩🇪']);
        $cat = Category::create(['tenant_id' => $t->id, 'name' => 'ماهانه']);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $cat->id, 'name' => 'طلایی ۳۰ روزه', 'duration_days' => 30,
            'data_limit_gb' => 50, 'price_retail' => 200000, 'price_reseller' => 150000, 'activation_text' => 'متن تحویل طلایی',
        ]);
        $plan->locations()->attach($location->id);
        InfoBlock::create(['tenant_id' => $t->id, 'plan_id' => $plan->id, 'type' => 'note', 'title' => 'توجه', 'body' => 'برای آیفون']);
        TenantAdmin::create(['tenant_id' => $t->id, 'telegram_id' => self::OWNER, 'username' => 'owner'.$own, 'password' => self::SECRETS['admin_pass']]);

        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::SCOPED, 'first_name' => 'Scoped']);
        $inviter = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::INVITER, 'first_name' => 'Inviter']);
        $customer = BotUser::create([
            'tenant_id' => $t->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'مریم', 'username' => 'maryam',
            'phone' => '989121112233', 'group_id' => $group->id, 'referrer_id' => $inviter->id,
            'meta' => ['admin_note' => '=HYPERLINK("x")'],
        ]);
        $customer->forceFill(['wallet_balance' => 45000, 'is_trusted' => true])->save();

        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 200000, 'discount_code' => 'OFF10',
        ]);
        Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => 200000, 'status' => 'confirmed',
            'receipt_path' => 'receipts/'.self::SECRETS['receipt'].'.jpg', 'receipt_hash' => 'abc',
            'payload' => ['file_id' => self::SECRETS['receipt_fid']], 'external_ref' => self::SECRETS['receipt_fid'],
        ]);
        Account::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'bot_user_id' => $customer->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'external_id' => 'maryam_42', 'status' => 'active', 'data_limit_gb' => 50,
            'used_traffic_bytes' => 5 * 1073741824, 'expires_at' => now()->addDays(20),
            'subscription_url' => 'https://sub.example.com/s/maryam', 'sub_token' => self::SECRETS['sub_token'].$own,
            'configs' => ['vless://'.self::SECRETS['config'].'@1.2.3.4:443'],
        ]);
        WalletTransaction::create([
            'tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'amount' => 45000, 'type' => 'topup', 'balance_after' => 45000,
            'reference_type' => (new Order)->getMorphClass(), 'reference_id' => $order->id, 'description' => 'شارژ',
        ]);
        WalletTransaction::create([
            'tenant_id' => $t->id, 'bot_user_id' => $inviter->id, 'amount' => 10000, 'type' => 'commission', 'balance_after' => 10000,
            'description' => 'Referral',
        ]);
        DiscountCode::create(['tenant_id' => $t->id, 'code' => 'OFF10', 'type' => 'percent', 'value' => 10, 'plan_id' => $plan->id, 'group_id' => $group->id, 'panel_ids' => [$panel->id]]);
        GiftCode::create(['tenant_id' => $t->id, 'code' => 'GIFT50', 'amount' => 50000]);

        $ticket = Ticket::create(['tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'subject' => 'وصل نمی‌شود', 'status' => 'open']);
        $ticket->post('user', 'سلام، وصل نمی‌شود', ['attachment_type' => 'photo', 'attachment_file_id' => self::SECRETS['ticket_fid'], 'attachment_name' => 'shot.jpg'])->update(['staff_reaction' => '💚']);
        $ticket->note(self::OWNER, 'این مشتری قبلاً هم رسید جعلی فرستاده');


        $raffle = Raffle::create(['tenant_id' => $t->id, 'title' => 'قرعهٔ پاییز', 'status' => 'open', 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => $plan->id]]]);
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $customer->id]);

        return [$t, $plan, $customer];
    }

    // ── the tables the export grew into ─────────────────────────────────

    /** One row in every table the first version of the export left out, with a secret wherever one can live. */
    private function enrich(Tenant $t, Plan $plan, BotUser $customer): void
    {
        $order = Order::where('tenant_id', $t->id)->first();
        $account = Account::where('tenant_id', $t->id)->first();
        $payment = Payment::where('tenant_id', $t->id)->first();
        $panel = Panel::where('tenant_id', $t->id)->first();

        $order->update(['meta' => [
            'base_amount' => 220000, 'account_id' => $account->id, 'family_qty' => 3, 'add_gb' => 0.5,
            'gift_recipient_id' => BotUser::where('tenant_id', $t->id)->where('telegram_id', self::INVITER)->value('id'),
            'gift_recipient_label' => 'Inviter', 'gift_message' => 'تولدت مبارک',
            'recipient' => ['mode' => 'other', 'username' => 'friend', 'user_id' => 5550001],
            'answers' => [
                ['key' => 'email', 'label' => 'ایمیل', 'type' => 'email', 'value' => 'a@b.c'],
                ['key' => 'shot', 'label' => 'عکس', 'type' => 'file', 'value' => self::SECRETS['form_fid'], 'file_name' => 'id.jpg'],
            ],
        ]]);
        $account->update(['meta' => ['label' => 'گوشی مامان', 'note' => 'رمز وای‌فای خانه', 'auto_renew' => true], 'data_limit_gb' => 0.5]);

        $t->update(['branding' => array_merge($t->branding, [
            'business' => ['id' => self::SECRETS['business'], 'user_id' => self::OWNER],
            'welcome_photo' => self::SECRETS['welcome_fid'],
            'notify' => ['low_stock' => 3],
            'brand_new_setting' => ['threshold' => 7],
        ])]);

        $item = ManualConfig::create([
            'tenant_id' => $t->id, 'plan_id' => $plan->id, 'config' => 'vless://stock-item@9.9.9.9:443#stock',
            'title' => 'کانفیگ انبار', 'file_id' => self::SECRETS['config_fid'], 'file_name' => 'stock.conf',
        ]);
        RefundRequest::create(['tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'account_id' => $account->id,
            'status' => 'pending', 'reason' => 'کار نمی‌کند', 'amount' => 50000]);
        ReplacementRequest::create(['tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'account_id' => $account->id,
            'manual_config_id' => $item->id, 'status' => 'pending', 'reason' => 'قطع شد']);

        DB::table('discount_code_redemptions')->insert(['discount_code_id' => DiscountCode::where('tenant_id', $t->id)->value('id'),
            'bot_user_id' => $customer->id, 'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('gift_code_redemptions')->insert(['gift_code_id' => GiftCode::where('tenant_id', $t->id)->value('id'),
            'bot_user_id' => $customer->id, 'created_at' => now(), 'updated_at' => now()]);
        $rule = PaymentCashbackRule::create(['tenant_id' => $t->id, 'name' => 'کش‌بک کارت', 'rail' => 'card', 'reward_type' => 'percent', 'reward_value' => 5, 'is_active' => true]);
        PaymentCashbackRedemption::create(['tenant_id' => $t->id, 'rule_id' => $rule->id, 'payment_id' => $payment->id, 'order_id' => $order->id,
            'bot_user_id' => $customer->id, 'reward_amount' => 10000]);
        Feedback::create(['tenant_id' => $t->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'account_ref' => 'maryam_42', 'kind' => 'csat', 'score' => 5]);
        ScheduledBroadcast::create(['tenant_id' => $t->id, 'segment' => 'all', 'message' => 'تخفیف یلدا', 'send_at' => now()->addDay(),
            'photo' => self::SECRETS['broadcast_fid'], 'admin_chat_id' => self::OWNER]);
        TenantAdmin::where('tenant_id', $t->id)->update(['remember_token' => self::SECRETS['remember'], 'name' => 'مدیر']);
        PlanField::create(['tenant_id' => $t->id, 'plan_id' => $plan->id, 'key' => 'email', 'label' => 'ایمیل شما', 'type' => 'email', 'is_required' => true]);
        PriceTier::create(['tenant_id' => $t->id, 'panel_type' => '3x-ui', 'min_gb' => 100, 'price_per_gb' => 1500, 'price_per_day' => 300]);
        $panel2 = Panel::create(['tenant_id' => $t->id, 'type' => 'marzban', 'name' => 'هلند', 'base_url' => 'https://h.example.com']);
        PanelTransferRule::create(['tenant_id' => $t->id, 'from_panel_id' => $panel->id, 'to_panel_id' => $panel2->id, 'allowed' => true, 'volume_ratio' => 0.5, 'time_ratio' => 1]);
        AuditLog::create(['tenant_id' => $t->id, 'actor_type' => 'telegram', 'actor_id' => self::OWNER, 'action' => 'plan.updated',
            'subject_type' => Plan::class, 'subject_id' => $plan->id, 'changes' => ['price' => 200000, 'plan_id' => $plan->id], 'ip' => self::SECRETS['audit_ip']]);
    }
}
