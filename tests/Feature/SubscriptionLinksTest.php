<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ClientApps;
use App\Support\ConfigDelivery;
use App\Support\CopyButton;
use App\Support\MiniApp;
use App\Support\Num;
use App\Support\SubscriptionLinks;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\TransferStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔗 همهٔ لینک‌های ساب», «📋 کپی همه کانفیگ‌ها», and the same two in the mini app.
 *
 * The list exists for the services that store no configs of their own — Sui and Marzneshin keep
 * `configs: []`, a shop on «فقط لینک اشتراک» hands out only the sub — whose customers had no way to
 * get a single config out of their subscription without asking support. So the subscription is read
 * on demand, and every way that read can go wrong (a slow panel, a 500, a Clash YAML, garbage) has to
 * come back as a sentence rather than an exception, because the person reading it is a customer.
 *
 * Ownership is tested with two customers of the SAME shop: a different tenant would be stopped by the
 * tenant scope before the ownership clause ran, and prove nothing about it.
 */
class SubscriptionLinksTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:SUBLINKS';

    private const OWNER = 7101;

    private const OTHER = 7102;

    private const SUB = 'https://sub.example.com/sub/abc123';

    private const LINKS = [
        'vless://11111111-1111-1111-1111-111111111111@a.example.com:443?type=ws&security=tls#%D8%A2%D9%84%D9%85%D8%A7%D9%86%20%F0%9F%87%A9%F0%9F%87%AA',
        'trojan://secret@b.example.com:443?security=tls#CDN%20MTN',
        'ss://YWVzLTI1Ni1nY206cGFzcw@c.example.com:8388#Direct',
    ];

    /** What the fake sub server answers, and how. Flipped per test — Http::fake stacks, so ONE closure. */
    private string $body = '';

    private int $status = 200;

    private bool $down = false;

    /** @var array<string,string> response headers the fake sends (Content-Encoding, for one) */
    private array $headers = [];

    /** Sees each request with the Guzzle options it was sent with — what curl would have been told. */
    private ?\Closure $probe = null;

    /** Requests that reached the fake — including the ones that "timed out", which Http::assertSent never records. */
    private int $hits = 0;

    private Tenant $tenant;

    private Account $account;

    private Account $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        $this->body = base64_encode(implode("\n", self::LINKS));

        Http::fake(function ($request, array $options) {
            $this->hits++;
            if ($this->probe) {
                ($this->probe)($request, $options);
            }
            if ($this->down) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response($this->body, $this->status, $this->headers);
        });

        $this->tenant = Tenant::create([
            'slug' => 'subshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'subshop_bot',
            'branding' => ['name' => 'Shop', 'install_apps' => ['v2rayng', 'foxray']],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 's-ui', 'name' => 'Sui',
            'base_url' => 'https://panel.example.com', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->account = $this->accountFor(self::OWNER, $panel, 'owner_1', ['configs' => []]);
        $this->foreign = $this->accountFor(self::OTHER, $panel, 'other_1', [
            'subscription_url' => 'https://sub.example.com/sub/OTHERSECRET',
            'configs' => ['vless://x@z.example.com:443#OTHERSECRET'],
        ]);
    }

    private function accountFor(int $telegramId, Panel $panel, string $externalId, array $attributes = []): Account
    {
        $user = BotUser::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'telegram_id' => $telegramId],
            ['first_name' => 'C'],
        );
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => $externalId, 'status' => 'active',
            'sub_token' => str_pad(str_replace('_', '', $externalId), 32, 'x'), 'subscription_url' => self::SUB,
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(10),
        ], $attributes));
    }

    // ── Decoding: every body shape a panel sends ────────────────────────

    public function test_a_base64_subscription_decodes_to_its_links_in_order(): void
    {
        $this->assertSame(self::LINKS, SubscriptionLinks::parse(base64_encode(implode("\n", self::LINKS))));
    }

    public function test_wrapped_url_safe_unpadded_base64_still_decodes(): void
    {
        // A body wrapped at 76 columns, in the URL-safe alphabet, with the padding stripped — each a
        // thing real sub servers emit, and each made the old strict decode answer «no configs».
        $text = implode("\n", self::LINKS)."\nvless://u@d.example.com:443?x=~~~#%3F%3F";
        $encoded = rtrim(strtr(base64_encode($text), '+/', '-_'), '=');

        $this->assertSame(
            [...self::LINKS, 'vless://u@d.example.com:443?x=~~~#%3F%3F'],
            SubscriptionLinks::parse(chunk_split($encoded, 76, "\n")),
        );
    }

    public function test_a_plain_text_subscription_keeps_its_links_and_drops_the_rest(): void
    {
        $body = "\u{FEFF}".self::LINKS[0]."\r\n\r\n# a comment\r\nhttps://panel.example.com/help\r\n"
            .self::LINKS[1]."\r\n".self::LINKS[0]."\r\nnaive+https://u:p@e.example.com:443#Naive\r\n";

        $this->assertSame(
            [self::LINKS[0], self::LINKS[1], 'naive+https://u:p@e.example.com:443#Naive'],
            SubscriptionLinks::parse($body),
            'BOM stripped, duplicates once, http(s) and prose dropped, naive+https kept',
        );
    }

    public function test_garbage_and_empty_bodies_are_errors_not_links(): void
    {
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_EMPTY], SubscriptionLinks::decode(''));
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_EMPTY], SubscriptionLinks::decode("  \n\t "));
        $this->assertSame(SubscriptionLinks::ERR_UNREADABLE, SubscriptionLinks::decode('<html><body>502 Bad Gateway</body></html>')['error']);
        $this->assertSame(SubscriptionLinks::ERR_UNREADABLE, SubscriptionLinks::decode('this is not a subscription!!')['error']);
        // Fits the base64 alphabet and decodes — to text with no scheme anywhere.
        $this->assertSame(SubscriptionLinks::ERR_UNREADABLE, SubscriptionLinks::decode(base64_encode('just some words'))['error']);
        // Fits the alphabet and decodes to bytes that are not text at all.
        $this->assertSame(SubscriptionLinks::ERR_UNREADABLE, SubscriptionLinks::decode(base64_encode(random_bytes(64)."\xff\xfe"))['error']);
    }

    public function test_clash_yaml_and_sing_box_json_are_recognised_rather_than_shown_as_garbage(): void
    {
        $yaml = "port: 7890\nproxies:\n  - name: DE\n    type: vless\n    server: a.example.com\n    url: https://x.example.com\n";
        $this->assertSame(SubscriptionLinks::ERR_CLASH, SubscriptionLinks::decode($yaml)['error']);
        $this->assertSame(SubscriptionLinks::ERR_CLASH, SubscriptionLinks::decode(base64_encode($yaml))['error']);

        $json = json_encode(['outbounds' => [['type' => 'vless', 'server' => 'a.example.com']]]);
        $this->assertSame(SubscriptionLinks::ERR_JSON, SubscriptionLinks::decode($json)['error']);

        $this->assertStringContainsString('Clash', SubscriptionLinks::message(SubscriptionLinks::ERR_CLASH));
    }

    public function test_a_huge_subscription_is_capped_and_an_absurd_one_refused(): void
    {
        $many = [];
        for ($i = 0; $i < SubscriptionLinks::MAX_LINKS + 100; $i++) {
            $many[] = "vless://u@h{$i}.example.com:443#n{$i}";
        }
        $this->assertCount(SubscriptionLinks::MAX_LINKS, SubscriptionLinks::parse(base64_encode(implode("\n", $many))));

        $this->body = str_repeat('A', SubscriptionLinks::MAX_BYTES + 1);
        $this->assertSame(SubscriptionLinks::ERR_TOO_LARGE, SubscriptionLinks::fetch(self::SUB, null)['error']);
    }

    public function test_remarks_are_decoded_including_unicode_and_vmess_names(): void
    {
        $this->assertSame('آلمان 🇩🇪', SubscriptionLinks::remark(self::LINKS[0]));
        $this->assertSame('آلمان 🇩🇪', ConfigDelivery::label(self::LINKS[0], 0));

        // vmess keeps its name in the base64 JSON, not a fragment.
        $vmess = 'vmess://'.base64_encode(json_encode(['v' => '2', 'ps' => 'هلند VIP', 'add' => 'n.example.com', 'port' => '443', 'id' => 'u'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('هلند VIP', ConfigDelivery::label($vmess, 0));

        // …and a broken vmess payload just falls back to the number.
        $this->assertSame('کانفیگ 4', ConfigDelivery::label('vmess://@@@not-base64', 3));
    }

    public function test_vpn_ui_connection_cards_are_dropped_but_a_real_trojan_survives(): void
    {
        $card = 'trojan://s@h.example.com:1194#acc-OpenVPN%20user=u%20pass=p';
        $real = 'trojan://s@h.example.com:443#Real%20Trojan';

        $this->assertSame([$real], SubscriptionLinks::withoutConnectionCards([$card, $real]));
    }

    // ── Fetching: the panel misbehaving ─────────────────────────────────

    public function test_a_timeout_and_a_500_come_back_as_reasons_never_as_exceptions(): void
    {
        $this->down = true;
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_UNAVAILABLE], SubscriptionLinks::fetch(self::SUB, null));

        $this->down = false;
        $this->status = 500;
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_HTTP], SubscriptionLinks::fetch(self::SUB, null));
    }

    public function test_the_list_is_cached_per_account_and_a_new_link_is_a_new_read(): void
    {
        $first = SubscriptionLinks::forAccount($this->account);
        $second = SubscriptionLinks::forAccount($this->account->fresh());

        $this->assertSame(self::LINKS, $first['links']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);

        // A revoke changes the URL, and the old link's configs must not answer for the new one.
        $this->account->update(['subscription_url' => 'https://sub.example.com/sub/rotated']);
        $this->body = base64_encode(self::LINKS[2]);

        $this->assertSame([self::LINKS[2]], SubscriptionLinks::forAccount($this->account->fresh())['links']);
        Http::assertSentCount(2);
    }

    public function test_a_failure_is_remembered_briefly_so_repeated_taps_do_not_hammer_a_dead_panel(): void
    {
        $this->down = true;
        SubscriptionLinks::forAccount($this->account);
        SubscriptionLinks::forAccount($this->account);

        $this->assertSame(1, $this->hits);

        $this->travel(SubscriptionLinks::FAILURE_TTL + 1)->seconds();
        $this->down = false;
        $this->assertSame(self::LINKS, SubscriptionLinks::forAccount($this->account)['links']);
    }

    public function test_only_the_services_own_public_link_is_ever_fetched(): void
    {
        $panel = $this->account->panel;

        // The panel's own hosts are trusted even when private — the admin configured them.
        $panel->update(['base_url' => 'http://10.0.0.5:2053', 'sub_url_base' => 'http://192.168.1.9:2096']);
        $this->assertTrue(SubscriptionLinks::hostAllowed('10.0.0.5', $panel->fresh()));
        $this->assertTrue(SubscriptionLinks::hostAllowed('192.168.1.9', $panel->fresh()));

        // Any other private, loopback or link-local literal is not, and neither is the bot itself.
        foreach (['127.0.0.1', '169.254.169.254', '10.9.9.9', 'localhost', '::1', 'bot.example.com'] as $host) {
            $this->assertFalse(SubscriptionLinks::hostAllowed($host, $panel->fresh()), $host);
        }
        $this->assertTrue(SubscriptionLinks::hostAllowed('sub.example.com', $panel->fresh()));

        $this->account->update(['subscription_url' => 'http://169.254.169.254/latest/meta-data']);
        $this->assertSame(SubscriptionLinks::ERR_REFUSED, SubscriptionLinks::forAccount($this->account->fresh())['error']);
        Http::assertNothingSent();
    }

    // ── The bot: service card, picker, one link, copy-all ───────────────

    public function test_the_card_offers_the_list_and_the_copy_for_a_service_with_no_stored_configs(): void
    {
        $out = $this->tap("svcmore:{$this->account->id}");

        $this->assertStringContainsString("svcsub:{$this->account->id}:0", $out);
        $this->assertStringContainsString("svcsubcp:{$this->account->id}", $out);
        $this->assertStringNotContainsString("svccopy:{$this->account->id}", $out);
        Http::assertNothingSent(); // drawing the card never touches the panel
    }

    public function test_the_card_copies_stored_configs_when_the_service_has_them(): void
    {
        $this->account->update(['configs' => self::LINKS]);

        $out = $this->tap("svcmore:{$this->account->id}");

        $this->assertStringContainsString("svccopy:{$this->account->id}", $out);
        $this->assertStringNotContainsString("svcsubcp:{$this->account->id}", $out);
    }

    public function test_the_list_names_every_link_and_gives_each_its_own_button(): void
    {
        $out = $this->tap("svcsub:{$this->account->id}:0");

        $this->assertStringContainsString('آلمان 🇩🇪', $out);
        $this->assertStringContainsString('CDN MTN', $out);
        foreach ([0, 1, 2] as $i) {
            $this->assertStringContainsString("svcsubc:{$this->account->id}:{$i}", $out);
        }
        $this->assertStringContainsString("svcsubcp:{$this->account->id}", $out);
    }

    /** The service card draws its usage as a bar under the number. */
    public function test_the_card_shows_usage_as_a_bar(): void
    {
        $this->account->update(['used_traffic_bytes' => 3 * 1073741824]);

        $this->assertStringContainsString('▰▰▰▱▱▱▱▱▱▱ ۳۰٪', $this->tap("svc:{$this->account->id}"));
    }

    /** A fair-use service is sold as unlimited: a bar against its hidden cap would tell the number. */
    public function test_a_fair_use_service_shows_no_bar(): void
    {
        $this->account->update(['used_traffic_bytes' => 3 * 1073741824, 'meta' => array_merge($this->account->meta ?? [], ['fair_use' => true])]);

        $card = $this->tap("svc:{$this->account->id}");

        $this->assertStringNotContainsString('▰', $card);
        $this->assertStringNotContainsString('▱', $card);
    }

    /** Telegram counts a copy button's 256 in UTF-16 units: a raw flag is two of them, not one. */
    public function test_a_link_with_a_raw_flag_is_measured_the_way_telegram_measures_it(): void
    {
        $base = 'vless://u@h.example.com:443?x=';
        $flagged = $base.str_repeat('a', 250 - strlen($base)).'#🇩🇪🇩🇪';   // 255 code points, 259 units

        $this->assertLessThanOrEqual(256, mb_strlen($flagged), 'precondition: under the limit in code points');
        $this->assertNull(CopyButton::for('copy', $flagged), 'over the limit as Telegram counts it');
        $this->assertNotNull(CopyButton::for('copy', str_repeat('a', 256)));
        $this->assertNull(CopyButton::for('copy', str_repeat('a', 257)));
    }

    /** Each link copies with one tap (Telegram's copy button), its QR one tap beside it. */
    public function test_each_link_copies_in_one_tap_with_its_qr_beside_it(): void
    {
        $out = $this->tap("svcsub:{$this->account->id}:0");

        $this->assertStringContainsString('"copy_text":{"text":"vless:', str_replace('\\/', '/', $out));
        $this->assertStringContainsString('🔳 QR', $out);
    }

    /** A link past Telegram's 256-character copy limit keeps the button that sends it as a message. */
    public function test_a_link_too_long_to_copy_keeps_the_send_button(): void
    {
        $this->body = base64_encode('vless://u@h.example.com:443?'.str_repeat('p=1&', 80).'#Long');

        $out = $this->tap("svcsub:{$this->account->id}:0");

        $this->assertStringNotContainsString('copy_text', $out);
        $this->assertStringContainsString("svcsubc:{$this->account->id}:0", $out);
    }

    public function test_a_long_list_is_paged_under_telegrams_button_limit(): void
    {
        $many = [];
        for ($i = 0; $i < 45; $i++) {
            $many[] = "vless://u@h{$i}.example.com:443#Node{$i}";
        }
        $this->body = base64_encode(implode("\n", $many));

        $first = $this->tap("svcsub:{$this->account->id}:0");
        $this->assertStringContainsString("svcsubc:{$this->account->id}:19", $first);
        $this->assertStringNotContainsString("svcsubc:{$this->account->id}:20", $first);
        $this->assertStringContainsString("svcsubp:{$this->account->id}:1", $first);

        $last = $this->tap("svcsubp:{$this->account->id}:2");
        $this->assertStringContainsString('editMessageText', $last);
        $this->assertStringContainsString("svcsubc:{$this->account->id}:44", $last);
        $this->assertStringContainsString("svcsubp:{$this->account->id}:1", $last);
        Http::assertSentCount(1); // the second page came from the cache
    }

    public function test_the_chosen_link_is_the_one_sent(): void
    {
        $out = $this->tap("svcsubc:{$this->account->id}:1");

        $this->assertStringContainsString('sendPhoto', $out);
        $this->assertStringContainsString('b.example.com', $out);
        $this->assertStringNotContainsString('c.example.com', $out);
    }

    public function test_an_index_past_the_end_says_the_list_moved_and_offers_a_fresh_one(): void
    {
        $out = $this->tap("svcsubc:{$this->account->id}:9");

        $this->assertStringContainsString('این لینک دیگر در اشتراک نیست', $out);
        $this->assertStringContainsString("svcsub:{$this->account->id}:0", $out);
    }

    public function test_a_dead_panel_is_a_sentence_for_the_customer(): void
    {
        $this->down = true;

        $out = $this->tap("svcsub:{$this->account->id}:0");

        $this->assertStringContainsString('سرور اشتراک الان پاسخ نمی‌دهد', $out);

        $this->down = false;
        $this->status = 500;
        SubscriptionLinks::forget($this->account);
        $this->assertStringContainsString('سرور اشتراک خطا برگرداند', $this->tap("svcsubcp:{$this->account->id}"));
    }

    public function test_another_customers_service_is_refused_on_every_button(): void
    {
        foreach ([
            "svcsub:{$this->foreign->id}:0", "svcsubp:{$this->foreign->id}:0", "svcsubc:{$this->foreign->id}:0",
            "svcsubcp:{$this->foreign->id}", "svccopy:{$this->foreign->id}",
        ] as $data) {
            $out = $this->tap($data);

            $this->assertStringContainsString('سرویس یافت نشد', $out, $data);
            $this->assertStringNotContainsString('OTHERSECRET', $out, $data);
        }

        Http::assertNothingSent();
    }

    public function test_a_deleted_service_is_refused(): void
    {
        $id = $this->account->id;
        $this->account->delete();

        $this->assertStringContainsString('سرویس یافت نشد', $this->tap("svcsub:{$id}:0"));
        $this->assertStringContainsString('سرویس یافت نشد', $this->tap("svccopy:{$id}"));
        Http::assertNothingSent();
    }

    public function test_the_shop_switch_removes_the_button_and_refuses_a_stale_one(): void
    {
        $this->tenant->update(['switches' => [SubscriptionLinks::SWITCH => false]]);

        $card = $this->tap("svc:{$this->account->id}");
        $this->assertStringNotContainsString('svcsub:', $card);
        $this->assertStringNotContainsString('svcsubcp:', $card);

        $this->assertStringContainsString('این قابلیت غیرفعال است', $this->tap("svcsub:{$this->account->id}:0"));
        $this->assertStringContainsString('این قابلیت غیرفعال است', $this->tap("svcsubcp:{$this->account->id}"));
        Http::assertNothingSent();
    }

    public function test_the_admin_can_flip_the_switch_from_the_features_screen(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['admin_ids' => [9001]])]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9001, 'first_name' => 'Admin']);

        $screen = $this->tap('admin:features', 9001);
        $this->assertStringContainsString('admin:toggle:'.SubscriptionLinks::SWITCH, $screen);

        $this->tap('admin:toggle:'.SubscriptionLinks::SWITCH, 9001);
        $this->assertFalse($this->tenant->fresh()->switch(SubscriptionLinks::SWITCH, true));
    }

    public function test_copy_all_sends_every_stored_config_in_one_copyable_block(): void
    {
        $this->account->update(['configs' => self::LINKS]);

        $sent = $this->sentMessages("svccopy:{$this->account->id}");

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('<pre>', $sent[0]['text']);
        $this->assertSame('HTML', $sent[0]['parse_mode']);
        foreach (self::LINKS as $link) {
            $this->assertStringContainsString(htmlspecialchars($link, ENT_QUOTES), $sent[0]['text']);
        }
        Http::assertNothingSent(); // stored configs need no panel read
    }

    public function test_copy_all_of_the_subscription_reads_it_and_sends_the_block(): void
    {
        $sent = $this->sentMessages("svcsubcp:{$this->account->id}");

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('c.example.com', $sent[0]['text']);
    }

    // ── Splitting at Telegram's 4096 ────────────────────────────────────

    public function test_copy_all_splits_under_the_limit_as_telegram_counts_it(): void
    {
        // Emoji are two UTF-16 units each and `&` becomes `&amp;` in the HTML but ONE character on
        // screen — both directions a naive strlen()/mb_strlen() count gets wrong.
        $links = [];
        for ($i = 0; $i < 150; $i++) {
            // Remarks written raw, the way plenty of sub servers emit them: eight surrogate pairs a line.
            $links[] = "vless://u@h{$i}.example.com:443?a=1&b=2#🇩🇪🇩🇪 نود {$i} 🚀🚀🚀🚀";
        }

        $messages = ConfigDelivery::copyAllMessages($links, '📋 همهٔ کانفیگ‌ها');

        $this->assertGreaterThan(1, count($messages));
        $recovered = [];
        foreach ($messages as $html) {
            $rendered = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
            $this->assertLessThanOrEqual(4096, ConfigDelivery::utf16($rendered));
            $this->assertMatchesRegularExpression('#^<b>[^<]+</b>\n<pre>[^<]*</pre>$#u', $html);
            preg_match('#<pre>(.*)</pre>#su', $html, $m);
            array_push($recovered, ...explode("\n", html_entity_decode($m[1], ENT_QUOTES)));
        }
        $this->assertSame($links, $recovered, 'every link exactly once, in order, never broken across messages');
        $this->assertStringContainsString('(۱ از ', $messages[0]);
    }

    public function test_a_short_list_is_one_message_and_a_monster_link_is_cut_rather_than_refused(): void
    {
        $this->assertCount(1, ConfigDelivery::copyAllMessages(self::LINKS, 'T'));
        $this->assertSame([], ConfigDelivery::copyAllMessages([], 'T'));

        $monster = 'vmess://'.str_repeat('A', 9000);
        $messages = ConfigDelivery::copyAllMessages([$monster], 'T');

        $this->assertCount(3, $messages);
        $joined = '';
        foreach ($messages as $html) {
            $this->assertLessThanOrEqual(4096, ConfigDelivery::utf16(html_entity_decode(strip_tags($html))));
            preg_match('#<pre>(.*)</pre>#su', $html, $m);
            $joined .= $m[1];
        }
        $this->assertSame($monster, $joined);
    }

    // ── One-tap install ─────────────────────────────────────────────────

    public function test_foxray_builds_its_import_link_and_is_reachable_through_the_install_page(): void
    {
        $sub = 'https://sub.example.com/sub/x?a=1&b=2';

        $this->assertSame(
            'foxray://yiguo.dev/sub/add/?url='.rawurlencode($sub).'#'.rawurlencode('My VPN'),
            ClientApps::target('foxray', $sub, 'My VPN'),
        );
        $this->assertArrayHasKey('foxray', ClientApps::STORES);

        $this->get("/i/foxray/{$this->account->sub_token}")
            ->assertOk()
            ->assertSee('foxray://yiguo.dev/sub/add/?url='.rawurlencode(self::SUB), escape: false);
    }

    public function test_streisand_carries_the_profile_name(): void
    {
        $this->assertSame('streisand://import/'.self::SUB.'#'.rawurlencode('Mine'), ClientApps::target('streisand', self::SUB, 'Mine'));
    }

    // ── The mini app ────────────────────────────────────────────────────

    public function test_the_mini_app_payload_carries_the_shops_install_links_and_the_sub_list_flag(): void
    {
        $res = $this->miniApp(self::OWNER, 'me')->assertOk();
        $service = collect($res->json('services'))->firstWhere('id', $this->account->id);

        // Exactly the shop's selection, in registry order, as https install pages.
        $this->assertSame(['v2rayng', 'foxray'], array_column($service['apps'], 'key'));
        foreach ($service['apps'] as $app) {
            $this->assertStringStartsWith('https://bot.example.com/i/', $app['url']);
        }
        $this->assertTrue($service['subLinks']);

        $this->tenant->update(['switches' => [SubscriptionLinks::SWITCH => false]]);
        $service = collect($this->miniApp(self::OWNER, 'me')->json('services'))->firstWhere('id', $this->account->id);
        $this->assertFalse($service['subLinks']);
    }

    public function test_the_mini_app_reads_the_subscription_for_its_owner_only(): void
    {
        $res = $this->miniApp(self::OWNER, 'sublinks', ['id' => $this->account->id])->assertOk();
        $this->assertSame(self::LINKS, array_column($res->json('links'), 'link'));
        $this->assertSame('آلمان 🇩🇪', $res->json('links.0.label'));
        $this->assertNull($res->json('message'));

        $this->miniApp(self::OWNER, 'sublinks', ['id' => $this->foreign->id])->assertNotFound();
    }

    public function test_the_mini_app_turns_a_broken_panel_into_a_message(): void
    {
        $this->status = 500;

        $res = $this->miniApp(self::OWNER, 'sublinks', ['id' => $this->account->id])->assertOk();

        $this->assertSame([], $res->json('links'));
        $this->assertStringContainsString('سرور اشتراک', $res->json('message'));

        $this->tenant->update(['switches' => [SubscriptionLinks::SWITCH => false]]);
        $this->miniApp(self::OWNER, 'sublinks', ['id' => $this->account->id])->assertForbidden();
    }

    public function test_the_page_loads_the_local_bridge_and_has_copy_all_and_a_way_back(): void
    {
        $this->assertFileExists(public_path('js/telegram-web-app.js'));

        $html = $this->get('/app/subshop')->assertOk()->getContent();

        $this->assertStringContainsString('<script src="/js/telegram-web-app.js?v=', $html);
        // The local copy comes first; telegram.org only as the fallback.
        $this->assertLessThan(strpos($html, 'https://telegram.org/js/telegram-web-app.js'), strpos($html, '/js/telegram-web-app.js?v='));
        // The app itself lives in resources/js/miniapp-v2 since the rebuild: the configs sheet has
        // «کپی همه» and reads `sublinks`; the way back to the bot is its t.me link.
        $app = file_get_contents(resource_path('js/miniapp-v2/app.js')).file_get_contents(resource_path('js/miniapp-v2/flow-services.js'));
        $this->assertStringContainsString('کپی همه', $app);
        $this->assertStringContainsString("api('sublinks'", $app);
        $this->assertStringContainsString("'https://t.me/' + u", $app);
        $this->assertStringContainsString('"subshop_bot"', $html);
        $this->assertStringNotContainsString('این صفحه باید از داخل تلگرام باز شود', $html);
    }

    // ── Audit: the host check, every spelling of «this machine» ─────────

    public function test_numeric_spellings_of_a_private_address_are_refused_like_the_dotted_one(): void
    {
        $panel = $this->account->panel;

        // Every one of these is 127.0.0.1 (or another inward address) to curl and inet_aton, and
        // none is an IP to FILTER_VALIDATE_IP — read as a hostname, each passed as «public».
        foreach ([
            '2130706433', '0x7f000001', '0x7F.0.0.1', '0177.0.0.1', '127.1', '0', '0x0', '017700000001',
            '127.0.0.1.', 'LOCALHOST.', 'Localhost', '[::1]', '::ffff:127.0.0.1', '[::ffff:7f00:1]', '0:0:0:0:0:0:0:1',
            '167772161', '3232235777', '2852039166', // 10.0.0.1, 192.168.1.1, 169.254.169.254
            '100.64.0.1', '64:ff9b::a00:1', '198.18.0.1', '[fd00::1]',
            '08.0.0.1', '4294967296', '1.2.3.256', '256.1.1.1', '0x100000000', // not addresses at all
            'BOT.EXAMPLE.COM.', '',
        ] as $host) {
            $this->assertFalse(SubscriptionLinks::hostAllowed($host, $panel), "«{$host}» must be refused");
        }

        // Public addresses, in any spelling, and ordinary names stay readable.
        foreach (['8.8.8.8', '134744072', '0x08080808', '2001:4860:4860::8888', 'sub.example.com', '1sub.example.com', 'sub.example.com.', '123.example.com'] as $host) {
            $this->assertTrue(SubscriptionLinks::hostAllowed($host, $panel), "«{$host}» must be allowed");
        }
    }

    public function test_a_panel_on_a_bracketed_ipv6_address_is_still_its_own_host(): void
    {
        $panel = $this->account->panel;
        $panel->update(['base_url' => 'http://[FD00::5]:2053', 'sub_url_base' => 'http://10.0.0.5.:2096']);
        $panel = $panel->fresh();

        $this->assertTrue(SubscriptionLinks::hostAllowed('[fd00::5]', $panel));
        $this->assertTrue(SubscriptionLinks::hostAllowed('fd00::5', $panel));
        $this->assertTrue(SubscriptionLinks::hostAllowed('10.0.0.5', $panel));
        $this->assertFalse(SubscriptionLinks::hostAllowed('fd00::6', $panel));
        $this->assertFalse(SubscriptionLinks::hostAllowed('10.0.0.6', $panel));
    }

    public function test_a_crafted_sub_url_never_reaches_the_network(): void
    {
        foreach ([
            'http://2130706433/sub/x',
            'http://0x7f000001:6379/',
            'http://panel.example.com@127.0.0.1/sub/x',
            'http://sub.example.com:80@10.0.0.1/',
            'https://[::ffff:127.0.0.1]/sub',
            'http://127.0.0.1./sub',
            'http://localhost./',
            'https://bot.example.com/sub/token',
        ] as $url) {
            $this->account->update(['subscription_url' => $url]);
            $this->assertSame(SubscriptionLinks::ERR_REFUSED, SubscriptionLinks::forAccount($this->account->fresh())['error'], $url);
        }

        foreach (['ftp://sub.example.com/x', 'file:///etc/passwd', 'gopher://127.0.0.1:6379/_INFO', 'https://', 'http:///x', '//sub.example.com/x', 'javascript:alert(1)'] as $url) {
            $this->account->update(['subscription_url' => $url]);
            $this->assertSame(SubscriptionLinks::ERR_NO_URL, SubscriptionLinks::forAccount($this->account->fresh())['error'], $url);
        }

        Http::assertNothingSent();
        $this->assertSame(0, $this->hits);
    }

    public function test_redirects_are_bounded_and_held_to_the_same_host_rule(): void
    {
        $seen = null;
        $this->probe = function ($request, array $options) use (&$seen) {
            $seen = $options['allow_redirects'];
        };

        SubscriptionLinks::fetch(self::SUB, $this->account->panel);

        $this->assertSame(3, $seen['max']);
        $this->assertSame(['http', 'https'], $seen['protocols']);

        $hop = fn (string $to) => ($seen['on_redirect'])(null, null, new Uri($to));
        $hop('https://cdn.example.com/sub/x'); // a public hop is fine

        foreach (['http://127.0.0.1/', 'http://2130706433/', 'http://[::1]/', 'http://169.254.169.254/latest', 'https://bot.example.com/sub/x'] as $to) {
            try {
                $hop($to);
                $this->fail("a redirect to {$to} must be refused");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_public_name_that_connects_to_a_private_address_is_refused_for_the_customer(): void
    {
        // DNS answered sub.example.com with 127.0.0.1 (or re-answered it between check and connect).
        // curl reports the address it actually connected to; that is what is checked.
        $ip = '127.0.0.1';
        $this->probe = function ($request, array $options) use (&$ip) {
            if (isset($options['on_stats'])) {
                ($options['on_stats'])(new TransferStats($request->toPsrRequest(), null, null, null, ['primary_ip' => $ip]));
            }
        };

        $result = SubscriptionLinks::forAccount($this->account);
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_REFUSED], $result);

        // A public peer is fine.
        SubscriptionLinks::forget($this->account);
        $ip = '93.184.216.34';
        $this->assertSame(self::LINKS, SubscriptionLinks::forAccount($this->account)['links']);

        // The panel's own host may sit on a private address — the admin configured it.
        SubscriptionLinks::forget($this->account);
        $ip = '10.0.0.5';
        $this->account->update(['subscription_url' => 'https://panel.example.com/sub/abc123']);
        $this->assertSame(self::LINKS, SubscriptionLinks::forAccount($this->account->fresh())['links']);

        // And the provisioning read (an adapter's own sub) is not subject to it at all.
        $this->assertSame(self::LINKS, SubscriptionLinks::fetch(self::SUB, $this->account->panel)['links']);
    }

    public function test_the_sub_is_read_through_the_panels_proxy_and_the_proxy_is_the_peer_checked(): void
    {
        $proxy = 'socks5h://u:p@93.184.216.34:1080';
        $this->account->panel->update(['meta' => ['proxy' => $proxy]]);
        $account = $this->account->fresh();

        // curl reports the proxy as the address it connected to.
        $ip = '93.184.216.34';
        $sentThrough = null;
        $this->probe = function ($request, array $options) use (&$ip, &$sentThrough) {
            $sentThrough = $options['proxy'] ?? null;
            if (isset($options['on_stats'])) {
                ($options['on_stats'])(new TransferStats($request->toPsrRequest(), null, null, null, ['primary_ip' => $ip]));
            }
        };

        $this->assertSame(self::LINKS, SubscriptionLinks::forAccount($account)['links']);
        $this->assertSame($proxy, $sentThrough);

        // A proxy name re-resolved to a private address is refused — on the panel's own host too:
        // that exemption is for the panel's address, and the connection never went there.
        SubscriptionLinks::forget($account);
        $ip = '127.0.0.1';
        $account->update(['subscription_url' => 'https://panel.example.com/sub/abc123']);
        $this->assertSame(['links' => [], 'error' => SubscriptionLinks::ERR_REFUSED], SubscriptionLinks::forAccount($account->fresh()));
    }

    // ── Audit: body size, enforced while it arrives ─────────────────────

    public function test_exactly_the_cap_is_read_and_one_byte_more_is_not(): void
    {
        $line = self::LINKS[1]."\n";
        $body = str_repeat($line, intdiv(SubscriptionLinks::MAX_BYTES, strlen($line)));
        $body .= str_repeat(' ', SubscriptionLinks::MAX_BYTES - strlen($body));
        $this->assertSame(SubscriptionLinks::MAX_BYTES, strlen($body));

        $this->body = $body;
        $this->assertSame(['links' => [self::LINKS[1]], 'error' => null], SubscriptionLinks::fetch(self::SUB, null));

        $this->body = $body.' ';
        $this->assertSame(SubscriptionLinks::ERR_TOO_LARGE, SubscriptionLinks::fetch(self::SUB, null)['error']);
    }

    public function test_the_transfer_is_aborted_past_the_cap_rather_than_buffered_whole(): void
    {
        $options = null;
        $this->probe = function ($request, array $o) use (&$options) {
            $options = $o;
        };
        SubscriptionLinks::fetch(self::SUB, null);

        // curl must not inflate on its own (it would do so before anything is counted)…
        $this->assertFalse($options['decode_content']);
        // …and the progress hook stops the download once the cap is passed, on the announced size or
        // on what has actually arrived.
        $this->assertFalse(($options['progress'])(0, SubscriptionLinks::MAX_BYTES, 0, 0));
        $this->assertTrue(($options['progress'])(0, SubscriptionLinks::MAX_BYTES + 1, 0, 0));
        $this->assertTrue(($options['progress'])(SubscriptionLinks::MAX_BYTES + 1, 0, 0, 0));

        // The abort surfaces as a failed transfer; it must read as «too large», not «unavailable».
        $this->probe = function ($request, array $o) {
            ($o['progress'])(0, SubscriptionLinks::MAX_BYTES + 1, 0, 0);
            throw new ConnectionException('cURL error 42: Callback aborted');
        };
        $this->assertSame(SubscriptionLinks::ERR_TOO_LARGE, SubscriptionLinks::fetch(self::SUB, null)['error']);
    }

    public function test_a_compressed_body_is_inflated_and_a_gzip_bomb_is_refused(): void
    {
        $encoded = base64_encode(implode("\n", self::LINKS));

        $this->headers = ['Content-Encoding' => 'gzip'];
        $this->body = gzencode($encoded);
        $this->assertSame(self::LINKS, SubscriptionLinks::fetch(self::SUB, null)['links']);

        // «deflate», zlib-wrapped as the spec says and raw as plenty of servers send it.
        $this->headers = ['Content-Encoding' => 'deflate'];
        $this->body = gzcompress($encoded);
        $this->assertSame(self::LINKS, SubscriptionLinks::fetch(self::SUB, null)['links']);
        $this->body = gzdeflate($encoded);
        $this->assertSame(self::LINKS, SubscriptionLinks::fetch(self::SUB, null)['links']);

        // ~5 KB on the wire, 50 MB inflated: refused without ever holding the 50 MB.
        $this->headers = ['Content-Encoding' => 'gzip'];
        $this->body = gzencode(str_repeat('A', 50_000_000), 9);
        $this->assertLessThan(100_000, strlen($this->body));
        $before = memory_get_peak_usage();
        $this->assertSame(SubscriptionLinks::ERR_TOO_LARGE, SubscriptionLinks::fetch(self::SUB, null)['error']);
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);

        // A body labelled gzip that is not is just unreadable.
        $this->body = 'not gzip at all';
        $this->assertSame(SubscriptionLinks::ERR_UNREADABLE, SubscriptionLinks::fetch(self::SUB, null)['error']);
    }

    public function test_the_link_cap_counts_distinct_links(): void
    {
        $many = array_fill(0, 700, self::LINKS[0]);
        for ($i = 0; $i < SubscriptionLinks::MAX_LINKS + 1; $i++) {
            $many[] = "vless://u@h{$i}.example.com:443#n{$i}";
        }

        $links = SubscriptionLinks::parse(implode("\n", $many));

        $this->assertCount(SubscriptionLinks::MAX_LINKS, $links);
        $this->assertSame(self::LINKS[0], $links[0]);
        $this->assertSame('vless://u@h'.(SubscriptionLinks::MAX_LINKS - 2).'.example.com:443#n'.(SubscriptionLinks::MAX_LINKS - 2), $links[SubscriptionLinks::MAX_LINKS - 1]);
    }

    // ── Audit: who has a list to offer ──────────────────────────────────

    public function test_a_service_with_no_readable_sub_is_never_offered_the_list(): void
    {
        $this->account->update(['configs' => self::LINKS]);

        // An adopted service carries the bot's own placeholder link, which serves nothing; a private
        // literal that is not the panel's is never read; and some services have no link at all.
        foreach (['https://bot.example.com/sub/'.str_repeat('t', 32), 'http://10.9.9.9:2096/sub/x', null, '', 'vless://u@h:443'] as $url) {
            $this->account->update(['subscription_url' => $url]);
            $label = var_export($url, true);

            $card = $this->tap("svc:{$this->account->id}");
            $this->assertStringNotContainsString("svcsub:{$this->account->id}:0", $card, $label);
            $this->assertStringNotContainsString("svcsubcp:{$this->account->id}", $card, $label);

            // A stale button says why, in the customer's terms.
            $this->assertStringContainsString('این سرویس لینک اشتراک ندارد', $this->tap("svcsub:{$this->account->id}:0"), $label);
            $this->assertStringContainsString('این سرویس لینک اشتراک ندارد', $this->tap("svcsubcp:{$this->account->id}"), $label);

            $service = collect($this->miniApp(self::OWNER, 'me')->json('services'))->firstWhere('id', $this->account->id);
            $this->assertFalse($service['subLinks'], $label);
        }

        Http::assertNothingSent();
    }

    // ── Audit: paging edges ─────────────────────────────────────────────

    public function test_the_pager_clamps_and_never_draws_an_empty_page(): void
    {
        $links = [];
        for ($i = 0; $i < 21; $i++) {
            $links[] = "vless://u@h{$i}.example.com:443#N{$i}";
        }

        [$text, $kb] = ConfigDelivery::subPickerView($this->account, array_slice($links, 0, 20), 0);
        $json = json_encode($kb, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('svcsubp:', $json, 'exactly one page: no pager');
        $this->assertStringContainsString("svcsubc:{$this->account->id}:19", $json);

        foreach ([1, 7, PHP_INT_MAX] as $page) {
            [$text, $kb] = ConfigDelivery::subPickerView($this->account, $links, $page);
            $json = json_encode($kb, JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString("svcsubc:{$this->account->id}:20", $json, "page {$page} is the last one");
            $this->assertStringContainsString('۲۱. N20', $text);
            $this->assertStringContainsString("svcsubp:{$this->account->id}:0", $json);
            $this->assertStringNotContainsString("svcsubp:{$this->account->id}:2", $json);
        }

        [$text, $kb] = ConfigDelivery::subPickerView($this->account, $links, -5);
        $this->assertStringContainsString('۱. N0', $text);
        $this->assertStringContainsString("svcsubp:{$this->account->id}:1", json_encode($kb));
    }

    public function test_malformed_page_and_index_callbacks_match_no_handler(): void
    {
        foreach ([
            "svcsub:{$this->account->id}:-1", "svcsub:{$this->account->id}:abc", "svcsub:{$this->account->id}:1e3",
            "svcsubp:{$this->account->id}:-1", "svcsubc:{$this->account->id}:-1", "svcsubc:{$this->account->id}:0x1",
            "svcsubcp:{$this->account->id}x", 'svcsub:abc:0', "svccopy:-{$this->account->id}",
        ] as $data) {
            $out = $this->tap($data);
            $this->assertStringNotContainsString('sendPhoto', $out, $data);
            $this->assertStringNotContainsString('svcsubc:', $out, $data);
            $this->assertStringNotContainsString('<pre>', $out, $data);
        }

        // An absurd but numeric page clamps to the last one; an absurd index is «the list moved».
        $this->assertStringContainsString("svcsubc:{$this->account->id}:2", $this->tap("svcsubp:{$this->account->id}:99999999999999999999"));
        $this->assertStringContainsString('این لینک دیگر در اشتراک نیست', $this->tap("svcsubc:{$this->account->id}:99999999999999999999"));
        Http::assertSentCount(1);
    }

    public function test_two_services_with_the_same_link_keep_their_own_cache_entries(): void
    {
        $twin = $this->accountFor(self::OWNER, $this->account->panel, 'owner_2', ['configs' => []]);

        SubscriptionLinks::forAccount($this->account);
        $this->assertNull(SubscriptionLinks::cached($twin));

        SubscriptionLinks::forAccount($twin);
        SubscriptionLinks::forget($this->account);
        $this->assertNull(SubscriptionLinks::cached($this->account));
        $this->assertSame(self::LINKS, SubscriptionLinks::cached($twin)['links']);
    }

    // ── Audit: what the remark carries ──────────────────────────────────

    public function test_markup_in_a_remark_is_text_everywhere_it_is_drawn(): void
    {
        $remark = '<b>آلمان</b> & "VIP" | 🇩🇪';
        $vmess = 'vmess://'.base64_encode(json_encode(['v' => '2', 'ps' => $remark, 'add' => 'n.example.com', 'port' => '443', 'id' => 'u'], JSON_UNESCAPED_UNICODE));
        $vless = 'vless://u@v.example.com:443?a=1&b=<x>#'.rawurlencode($remark);
        $this->body = base64_encode($vmess."\n".$vless);

        $this->assertSame($remark, SubscriptionLinks::remark($vmess));
        $this->assertSame($remark, SubscriptionLinks::remark($vless));

        // One link: the caption is HTML, so the remark must arrive escaped, never as a tag.
        $out = $this->tap("svcsubc:{$this->account->id}:0");
        $this->assertStringContainsString('sendPhoto', $out);
        $this->assertStringContainsString('&lt;b&gt;آلمان&lt;/b&gt; &amp;', $out);
        $this->assertStringNotContainsString('<b>آلمان</b>', $out);

        // Copy-all: inside <pre>, every link's `<`, `&` and `"` is an entity.
        $messages = ConfigDelivery::copyAllMessages([$vless, '<script>'], 'T <i>');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('<b>T &lt;i&gt;</b>', $messages[0]);
        $this->assertStringContainsString('a=1&amp;b=&lt;x&gt;', $messages[0]);
        $this->assertStringContainsString("\n&lt;script&gt;</pre>", $messages[0]);
        $this->assertSame(1, substr_count($messages[0], '<pre>'));
    }

    public function test_a_long_link_under_an_emoji_remark_never_overflows_the_caption(): void
    {
        // Thirty flags: 60 code points, 120 UTF-16 units — in the caption title AND in the link.
        $flags = str_repeat('🇩🇪', 30);
        $link = 'vless://u@h.example.com:443?path='.str_repeat('p', 800).'#'.$flags;
        $this->body = $link;

        $bot = $this->press("svcsubc:{$this->account->id}:0", self::OWNER);
        $photos = 0;
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $sent = TelegramRequests::decode($r['request']);
            if (str_contains((string) $r['request']->getUri(), 'sendPhoto')) {
                $photos++;
                $caption = html_entity_decode(strip_tags((string) ($sent['caption'] ?? '')), ENT_QUOTES);
                $this->assertLessThanOrEqual(1024, ConfigDelivery::utf16($caption), 'Telegram refuses a caption past 1024');
            }
        }
        $this->assertSame(1, $photos);
    }

    // ── Audit: splitting at the exact boundary ──────────────────────────

    public function test_the_split_is_exact_at_the_boundary_and_never_halves_a_surrogate_pair(): void
    {
        $room = ConfigDelivery::MESSAGE_BUDGET - ConfigDelivery::utf16('T') - 16;

        $fits = 'vmess://'.str_repeat('A', $room - 8);
        $this->assertSame($room, ConfigDelivery::utf16($fits));
        $this->assertCount(1, ConfigDelivery::copyAllMessages([$fits], 'T'));
        $this->assertCount(2, ConfigDelivery::copyAllMessages([$fits.'A'], 'T'));

        // The emoji straddles the boundary: it moves whole to the next part.
        $straddle = str_repeat('x', $room - 1).'😀y';
        $messages = ConfigDelivery::copyAllMessages([$straddle], 'T');
        $this->assertCount(2, $messages);
        $joined = '';
        foreach ($messages as $html) {
            preg_match('#<pre>(.*)</pre>#su', $html, $m);
            $this->assertTrue(mb_check_encoding($m[1], 'UTF-8'));
            $this->assertLessThanOrEqual(4096, ConfigDelivery::utf16(html_entity_decode(strip_tags($html))));
            $joined .= $m[1];
        }
        $this->assertSame($straddle, $joined);
        $this->assertStringStartsWith('😀', html_entity_decode(preg_replace('#^.*<pre>#su', '', $messages[1])));
    }

    public function test_copy_all_of_a_huge_subscription_is_capped_and_says_what_was_left_out(): void
    {
        $links = [];
        for ($i = 0; $i < SubscriptionLinks::MAX_LINKS; $i++) {
            $links[] = "vless://u@h{$i}.example.com:443?type=ws&path=".str_repeat('p', 300)."#Node{$i}";
        }

        $messages = ConfigDelivery::copyAllMessages($links, '📋 T');

        $this->assertCount(ConfigDelivery::MAX_COPY_PARTS, $messages);
        $sent = [];
        foreach ($messages as $html) {
            $this->assertLessThanOrEqual(4096, ConfigDelivery::utf16(html_entity_decode(strip_tags($html), ENT_QUOTES)));
            preg_match('#<pre>(.*)</pre>#su', $html, $m);
            array_push($sent, ...explode("\n", html_entity_decode($m[1], ENT_QUOTES)));
        }
        $this->assertSame(array_slice($links, 0, count($sent)), $sent, 'a prefix, in order');
        $this->assertStringContainsString('(۱۰ از ۱۰)', $messages[9]);
        $this->assertStringContainsString(Num::persian((string) (count($links) - count($sent))).' کانفیگ دیگر جا نشد', $messages[9]);
        $this->assertStringNotContainsString('جا نشد', $messages[0]);

        // Through the bot: ten sends, not fifty.
        $this->body = implode("\n", $links);
        $this->assertCount(ConfigDelivery::MAX_COPY_PARTS, $this->sentMessages("svcsubcp:{$this->account->id}"));
    }

    // ── Audit: the mini-app endpoint ────────────────────────────────────

    public function test_the_mini_app_endpoint_refuses_every_malformed_or_foreign_ask(): void
    {
        // Malformed ids: never a 500.
        foreach ([['id' => [$this->account->id]], ['id' => ['a' => 1]], ['id' => null], ['id' => ''], ['id' => 'abc'], []] as $body) {
            $this->miniApp(self::OWNER, 'sublinks', $body)->assertNotFound();
            // The QR endpoint had the same find(array) → 500.
            $this->miniApp(self::OWNER, 'qr', $body)->assertNotFound();
        }

        // Another shop's service, asked with this shop's valid signature.
        $other = Tenant::create([
            'slug' => 'othershop', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '654321:OTHER', 'bot_username' => 'other_bot', 'branding' => ['name' => 'Other'],
        ]);
        $otherPanel = Panel::create([
            'tenant_id' => $other->id, 'type' => 's-ui', 'name' => 'P', 'base_url' => 'https://p.example.com',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $otherUser = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => self::OWNER, 'first_name' => 'C']);
        $otherOrder = Order::create(['tenant_id' => $other->id, 'bot_user_id' => $otherUser->id, 'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => []]);
        $otherAccount = Account::create([
            'tenant_id' => $other->id, 'bot_user_id' => $otherUser->id, 'panel_id' => $otherPanel->id, 'order_id' => $otherOrder->id,
            'external_id' => 'x', 'status' => 'active', 'subscription_url' => 'https://sub.example.com/sub/OTHERTENANT',
        ]);
        $this->miniApp(self::OWNER, 'sublinks', ['id' => $otherAccount->id])->assertNotFound();

        // This shop's signature on the other shop's slug, and a tampered signature on this one.
        $params = [];
        parse_str($this->miniAppInitData(self::OWNER), $params);
        $this->postJson('/app/othershop/api/sublinks', ['initData' => $this->miniAppInitData(self::OWNER), 'id' => $otherAccount->id])
            ->assertStatus(401);
        $params['user'] = json_encode(['id' => self::OTHER, 'first_name' => 'C']);
        $this->postJson('/app/subshop/api/sublinks', ['initData' => http_build_query($params), 'id' => $this->foreign->id])
            ->assertStatus(401);

        $this->assertSame(0, $this->hits);
    }

    public function test_the_mini_app_endpoint_is_on_the_tight_budget(): void
    {
        $middleware = app('router')->getRoutes()->getByName('miniapp.sublinks')->gatherMiddleware();

        $this->assertContains('throttle:miniapp-write', $middleware, 'a cache miss holds a worker on a panel for seconds');
    }

    // ── Audit: install hand-offs ────────────────────────────────────────

    public function test_install_links_survive_an_empty_or_garbage_app_selection(): void
    {
        $set = function ($apps) {
            $this->tenant->update(['branding' => array_merge($this->tenant->fresh()->branding, ['install_apps' => $apps])]);

            return ClientApps::links($this->account->fresh());
        };

        $this->assertSame([], $set([]), 'all off means off');
        $this->assertSame(['v2rayng', 'foxray'], array_column($set([['nested'], 7, null, 'foxray', 'v2rayng', 'gone-app', true]), 'key'));
        $this->assertSame(ClientApps::DEFAULTS, array_column($set('garbage'), 'key'));

        // …and the delivery that carries them still goes out.
        $this->account->update(['configs' => []]);
        $set([['nested']]);
        $out = $this->tap("svclink:{$this->account->id}");
        $this->assertStringContainsString('sendPhoto', $out);
    }

    public function test_app_hand_offs_encode_a_profile_name_with_reserved_characters(): void
    {
        $name = 'آلمان #1 & co/?=';
        $sub = 'https://sub.example.com/sub/x?a=1&b=2';

        $this->assertSame('foxray://yiguo.dev/sub/add/?url='.rawurlencode($sub).'#'.rawurlencode($name), ClientApps::target('foxray', $sub, $name));
        $this->assertSame('streisand://import/'.$sub.'#'.rawurlencode($name), ClientApps::target('streisand', $sub, $name));
        $this->assertSame(1, substr_count((string) ClientApps::target('streisand', $sub, $name), '#'), 'only the separator is a raw #');
        $this->assertStringEndsWith('#VPN', (string) ClientApps::target('foxray', $sub));
        $this->assertNull(ClientApps::target('foxray', 'vless://u@h:443'));
    }

    public function test_the_bridge_version_of_a_missing_local_file_is_zero_not_an_error(): void
    {
        $this->assertSame('0', MiniApp::assetVersion('js/definitely-not-here-'.uniqid().'.js'));
        $html = $this->get('/app/subshop')->assertOk()->getContent();
        $this->assertStringContainsString("document.write('<script src=\"https://telegram.org/js/telegram-web-app.js\"><\\/script>')", $html);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Everything the bot sent, as one string. */
    private function tap(string $data, int $from = self::OWNER): string
    {
        $out = '';
        foreach ($this->press($data, $from)->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= (string) $r['request']->getUri()."\n"
                    .json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> the sendMessage calls, decoded */
    private function sentMessages(string $data): array
    {
        $sent = [];
        foreach ($this->press($data, self::OWNER)->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $sent[] = TelegramRequests::decode($r['request']);
            }
        }

        return $sent;
    }

    private function press(string $data, int $from): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000, 'text' => 'x',
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        return $bot;
    }

    private function miniApp(int $telegramId, string $path, array $body = [])
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", array_merge(['initData' => $this->miniAppInitData($telegramId)], $body));
    }

    private function miniAppInitData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAsub',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'C'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }
}
