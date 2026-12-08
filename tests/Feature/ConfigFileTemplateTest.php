<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\ConfigFile;
use App\Panels\PanelAdapterFactory;
use App\Support\ConfigDelivery;
use App\Support\ConfigFileTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📄 نام و توضیح فایل کانفیگ» — the shop's own filename and caption for delivered config files.
 */
class ConfigFileTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 8300;

    private const CUSTOMER = 8301;

    private const CONF = "[Interface]\nPrivateKey = x\n[Peer]\nPublicKey = y\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$configFiles = [new ConfigFile('wg-1.conf', self::CONF, 'WireGuard — Germany', 'wireguard')];
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$configFiles = [];
        parent::tearDown();
    }

    private function account(array $template = []): Account
    {
        $tenant = Tenant::create([
            'slug' => 'cft'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CFT', 'bot_username' => 'cftbot',
            'branding' => ['name' => 'MyShop', 'delivery_mode' => 'configs', 'admin_ids' => [self::OWNER]]
                + ($template === [] ? [] : [ConfigFileTemplate::KEY => $template]),
        ]);
        $owner = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => []]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'ali', 'configs' => [], 'subscription_url' => null,
            'data_limit_gb' => 1, 'expires_at' => now()->addDays(3), 'status' => 'active', 'meta' => ['label' => 'Home'],
        ]);
    }

    /** @return array{names: list<string>, captions: string} */
    private function deliver(Account $account): array
    {
        $bot = Nutgram::fake();
        ConfigDelivery::send($bot, self::CUSTOMER, $account->fresh()->load('tenant'));
        $names = [];
        $raw = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendDocument')) {
                $body = TelegramRequests::raw($r['request']);
                $raw .= $body;
                if (preg_match('/filename="([^"]+)"/', $body, $m)) {
                    $names[] = $m[1];
                }
            }
        }

        return ['names' => $names, 'captions' => (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $raw)];
    }

    public function test_with_no_template_the_panels_name_and_label_are_sent_unchanged(): void
    {
        $out = $this->deliver($this->account());

        $this->assertSame(['wg-1.conf'], $out['names']);
        $this->assertStringContainsString('WireGuard — Germany', $out['captions']);
    }

    public function test_a_template_renames_the_file_and_rewrites_the_caption_but_keeps_the_extension_and_content(): void
    {
        $account = $this->account(['filename' => 'shop-{id}', 'caption' => '{shop} — {name}']);

        $out = $this->deliver($account);

        $this->assertSame(['shop-'.$account->id.'.conf'], $out['names']);
        $this->assertStringContainsString('MyShop — Home', $out['captions']);
        $this->assertStringContainsString('[Interface]', $out['captions'], 'the file content is the panel\'s, untouched');
    }

    public function test_a_wireguard_name_is_cut_to_what_the_official_app_accepts_and_a_persian_name_falls_back(): void
    {
        $long = $this->deliver($this->account(['filename' => 'averyveryverylongtunnelname']));
        $this->assertSame(['averyveryverylo.conf'], $long['names']);

        $persian = $this->deliver($this->account(['filename' => 'فروشگاه من']));
        $this->assertSame(['wg-1.conf'], $persian['names'], 'nothing usable left, so the panel\'s name stays');
    }

    public function test_an_expanded_caption_is_capped_under_telegrams_limit(): void
    {
        $account = $this->account(['caption' => str_repeat('x', 100).'{name}'.str_repeat('y', 100)]);
        $file = new ConfigFile('wg-1.conf', self::CONF, 'L', 'wireguard');
        // Expand a caption that is only long once placeholders are substituted.
        $account->tenant->update(['branding' => array_merge($account->tenant->branding, [ConfigFileTemplate::KEY => ['caption' => str_repeat('{name}', 200)]])]);

        $out = ConfigFileTemplate::apply($file, $account->fresh()->load('tenant'));

        $this->assertLessThanOrEqual(ConfigFileTemplate::MAX_CAPTION, mb_strlen($out->label));
    }

    // ── the admin screen ────────────────────────────────────────────────

    private function fire(Tenant $tenant, array $payload, int $from): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $chat = ['id' => $from, 'type' => 'private'];
        $user = ['id' => $from, 'is_bot' => false, 'first_name' => 'U'];
        $payload = isset($payload['data'])
            ? ['callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => $payload['data'], 'from' => $user, 'message' => ['message_id' => 1, 'date' => 1000, 'chat' => $chat, 'from' => $user]]]
            : ['message' => ['message_id' => random_int(2, 99999), 'date' => 1000, 'text' => $payload['text'], 'chat' => $chat, 'from' => $user]];
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));
    }

    public function test_the_owner_sets_and_clears_the_template(): void
    {
        $tenant = $this->account()->tenant;

        $this->fire($tenant, ['data' => 'cfgfask:filename'], self::OWNER);
        $this->fire($tenant, ['text' => 'myshop-{id}'], self::OWNER);
        $this->assertSame('myshop-{id}', ConfigFileTemplate::filename($tenant->fresh()));

        $this->fire($tenant, ['data' => 'cfgfask:filename'], self::OWNER);
        $this->fire($tenant, ['text' => '-'], self::OWNER);
        $this->assertSame('', ConfigFileTemplate::filename($tenant->fresh()));
        $this->assertArrayNotHasKey(ConfigFileTemplate::KEY, $tenant->fresh()->branding, 'back to the stored default');
    }

    public function test_a_customer_cannot_set_the_template(): void
    {
        $tenant = $this->account()->tenant;

        $this->fire($tenant, ['data' => 'cfgfask:caption'], self::CUSTOMER);
        $this->fire($tenant, ['text' => 'hacked'], self::CUSTOMER);

        $this->assertSame('', ConfigFileTemplate::caption($tenant->fresh()));
    }
}
