<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ConfigDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Choosing a config, instead of being sent all of them.
 *
 * Every config used to arrive as its own QR photo, so a panel offering eight inbounds delivered
 * eight photo messages in a row and buried the menu the customer came from. Worse, they are
 * indistinguishable at a glance: the customer was told «کانفیگ ۳ از ۸» and had no way to know which
 * of those was the one on the CDN they needed.
 *
 * The names were in the links the whole time. Every v2ray-family URI carries its display name in
 * the «#» fragment — it is what the customer's own app shows — so the picker can say «CDN XHTTP»
 * and let them tap the one they want.
 */
class ConfigPickerTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function account(array $configs, string $mode = 'configs'): Account
    {
        $n = ++$this->n;

        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:D{$n}", 'bot_username' => "delbot{$n}",
            'branding' => ['name' => 'Shop', 'delivery_mode' => $mode],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8100 + $n, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "ali_{$n}",
            'subscription_url' => null, 'configs' => $configs,
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(7), 'status' => 'active',
        ]);
    }

    /** @return array{0:list<string>, 1:int} bodies sent, and how many were photos */
    private function deliver(Account $account): array
    {
        $bot = Nutgram::fake();
        ConfigDelivery::send($bot, (int) $account->botUser->telegram_id, $account);

        $bodies = [];
        $photos = 0;

        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $uri = (string) $r['request']->getUri();
            $bodies[] = urldecode(TelegramRequests::raw($r['request']));
            if (str_contains($uri, 'sendPhoto')) {
                $photos++;
            }
        }

        return [$bodies, $photos];
    }

    private const NAMED = [
        'vless://uuid@a.example:443?type=xhttp#CDN%20XHTTP',
        'vless://uuid@b.example:443?type=xhttp#CDN%20XHTTP%20MTN',
        'vless://uuid@c.example:443?type=ws#Direct%20WS',
    ];

    // ── The list ────────────────────────────────────────────────────────

    public function test_several_configs_arrive_as_one_list_not_a_pile_of_photos(): void
    {
        [$bodies, $photos] = $this->deliver($this->account(self::NAMED));

        $this->assertSame(0, $photos, 'the picker must not send a photo per config');
        $all = implode("\n", $bodies);
        $this->assertStringContainsString('CDN XHTTP', $all);
        $this->assertStringContainsString('Direct WS', $all);
    }

    public function test_each_config_gets_its_own_button(): void
    {
        $account = $this->account(self::NAMED);

        [$bodies] = $this->deliver($account);
        $all = implode("\n", $bodies);

        foreach ([0, 1, 2] as $i) {
            $this->assertStringContainsString("svccfg:{$account->id}:{$i}", $all);
        }
    }

    public function test_a_single_config_is_sent_straight_out_with_no_list_to_choose_from(): void
    {
        // A menu of one is a tap that asks nothing.
        [$bodies, $photos] = $this->deliver($this->account(['vless://uuid@a.example:443#Only']));

        $this->assertSame(1, $photos);
        $this->assertStringNotContainsString('svccfg:', implode("\n", $bodies));
    }

    // ── The names ───────────────────────────────────────────────────────

    public function test_the_name_comes_from_the_fragment_the_panel_wrote(): void
    {
        $this->assertSame('CDN XHTTP', ConfigDelivery::label(self::NAMED[0], 0));
        $this->assertSame('CDN XHTTP MTN', ConfigDelivery::label(self::NAMED[1], 1));
    }

    public function test_a_nameless_config_is_still_selectable(): void
    {
        // Blank would be an unlabelled button — present, tappable and meaningless.
        $this->assertSame('کانفیگ 3', ConfigDelivery::label('vless://uuid@a.example:443', 2));
        $this->assertSame('کانفیگ 1', ConfigDelivery::label('vless://uuid@a.example:443#', 0));
    }

    public function test_a_name_carrying_a_newline_cannot_break_the_message(): void
    {
        // The fragment is panel-supplied and percent-decoded here, so it can carry anything a panel
        // admin typed. A newline in a button label breaks the whole markup.
        $label = ConfigDelivery::label('vless://uuid@a.example:443#Bad%0AName', 0);

        $this->assertStringNotContainsString("\n", $label);
        $this->assertStringContainsString('Bad', $label);
    }

    // ── Sending the one they picked ─────────────────────────────────────

    public function test_the_chosen_config_is_the_one_that_arrives(): void
    {
        $account = $this->account(self::NAMED);
        $bot = Nutgram::fake();

        $this->assertTrue(ConfigDelivery::sendOne($bot, 8100, $account, 1));

        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $sent .= urldecode(TelegramRequests::raw($r['request']));
            }
        }

        $this->assertStringContainsString('b.example', $sent);
        $this->assertStringNotContainsString('c.example', $sent);
    }

    public function test_a_config_remark_containing_html_does_not_kill_the_delivery(): void
    {
        // The caption's title is the config's own URI fragment — the remark whoever runs the panel
        // typed on that inbound. «آلمان <VIP>» is an ordinary thing for an operator to write, and the
        // caption is sent with HTML parse mode: Telegram REJECTS a message whose entities it cannot
        // parse, so an unescaped `<` did not garble the caption, it killed the send. That send is the
        // one that hands a paying customer their config, and the failure presented as provisioning
        // breaking on the one panel whose remarks happened to contain a bracket.
        $account = $this->account(['vless://uuid@a.example:443#'.rawurlencode('آلمان <VIP> & Co')]);
        $bot = Nutgram::fake();

        $this->assertTrue(ConfigDelivery::sendOne($bot, 8100, $account, 0));

        // The RAW wire body, deliberately not urldecoded: inside the `<code>` block the config
        // travels percent-encoded (`%3CVIP%3E`), which is already safe, and decoding it here would
        // manufacture the very `<` this test is looking for.
        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $sent .= TelegramRequests::raw($r['request']);
            }
        }

        $this->assertStringContainsString('&lt;VIP&gt;', $sent, 'the remark arrives escaped');
        $this->assertStringContainsString('&amp; Co', $sent, 'and so does an ampersand');
        $this->assertStringNotContainsString('<VIP>', $sent, 'never as markup Telegram would refuse');
        $this->assertStringContainsString('آلمان', $sent, 'while still being readable');
    }

    public function test_an_index_that_does_not_exist_sends_nothing(): void
    {
        // The index arrives from callback data, which is whatever the sender chose to send.
        $account = $this->account(self::NAMED);
        $bot = Nutgram::fake();

        $this->assertFalse(ConfigDelivery::sendOne($bot, 8100, $account, 99));
        $this->assertFalse(ConfigDelivery::sendOne($bot, 8100, $account, -1));
        $this->assertSame([], $bot->getRequestHistory());
    }

    public function test_one_customer_cannot_fetch_another_customers_config(): void
    {
        // The account id travels in the callback data, which is whatever the sender chose to send.
        // The guard is the ownership scope on account(), not the button — without it, editing a
        // number in a callback reads somebody else's credentials.
        // BOTH IN ONE TENANT. Written first with two tenants, where the tenant scope blocked the
        // read and the ownership scope was never reached — the test passed with that scope deleted,
        // which is to say it proved nothing.
        $mine = $this->account(self::NAMED);
        $neighbour = BotUser::create([
            'tenant_id' => $mine->tenant_id, 'telegram_id' => 9999, 'first_name' => 'N',
        ]);
        $theirs = Account::create([
            'tenant_id' => $mine->tenant_id, 'bot_user_id' => $neighbour->id, 'panel_id' => $mine->panel_id,
            'order_id' => $mine->order_id, 'external_id' => 'neighbour',
            'configs' => ['vless://uuid@secret.example:443#Theirs'], 'status' => 'active',
        ]);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $mine->tenant);
        $h = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(['update_id' => random_int(1, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => "svccfg:{$theirs->id}:0",
            'from' => ['id' => (int) $mine->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000,
                'chat' => ['id' => (int) $mine->botUser->telegram_id, 'type' => 'private'],
                'from' => ['id' => (int) $mine->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C']],
        ]], Update::class));

        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $sent .= urldecode(TelegramRequests::raw($r['request']));
            }
        }

        $this->assertStringNotContainsString('secret.example', $sent);
        $this->assertStringContainsString('سرویس یافت نشد', $sent);
    }
}
