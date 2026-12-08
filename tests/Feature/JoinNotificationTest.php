<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\NoticeAction;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «کاربر تازه وارد شد» — the notification a seller reads dozens of times a day.
 *
 * It used to be four lines: a name, an id, and a running total. The total was the only one of the
 * three the seller could not get by tapping the person, and the fact they actually want — where this
 * customer came FROM — was missing for a structural reason rather than an editorial one:
 * `announce()` fired from `user()`, which is the first line of `start()`, while the referral branch
 * runs forty lines further down. The message was composed before
 * `referrer_id` existed, so «direct» was the only answer it could ever give.
 *
 * These tests pin the ordering first and the content second, because the ordering is the part that
 * can silently regress: move the announcement back up and every assertion about a referrer still
 * reads as a passing «direct».
 */
class JoinNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private Nutgram $fakeBot;

    /**
     * ONE shared fake bot, injected into BotFactory.
     *
     * The admin notification does not travel on the instance that handled the customer's update:
     * AdminNotifier goes through TelegramSender, which builds the tenant's own bot. A test that read
     * only the update's own request history therefore saw the customer's welcome message and nothing
     * else — and every assertion of the «assert this is absent» kind passed while proving nothing.
     * Sharing one fake through the factory seam is how the rest of the suite does it (see
     * NotificationsTest), and TelegramSender caches its bots per process, so the cache is flushed
     * around each test or the second one reads the first one's instance.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** Everything the tenant's bot sent to the ADMINS during this test. */
    private function adminMessages(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'locale' => 'fa', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /**
     * Send `/start` (optionally with a deep-link payload) as a brand-new person, and return what the
     * ADMINS were told about it.
     */
    private function start(Tenant $tenant, int $from, string $payload = '', array $fromExtra = []): string
    {
        $before = mb_strlen($this->adminMessages());
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => array_merge(
                    ['id' => $from, 'is_bot' => false, 'first_name' => 'Ali'],
                    $fromExtra,
                ),
                'text' => trim('/start '.$payload),
                'entities' => [['offset' => 0, 'length' => 6, 'type' => 'bot_command']],
            ],
        ], Update::class));

        // Only what this /start produced: the fake bot accumulates across the whole test, so a
        // «fires once» assertion would otherwise count an earlier call's message too.
        return mb_substr($this->adminMessages(), $before);
    }

    // ── the ordering, which is the actual bug ───────────────────────────

    public function test_the_notification_names_the_referrer_the_same_start_created(): void
    {
        // The regression. The referral is written by the SAME update that announces the join, and
        // announcing from user() put the message before the write.
        $tenant = $this->shop();
        $referrer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'Reza', 'username' => 'reza_vpn',
        ]);

        $body = $this->start($tenant, 7788, (string) $referrer->telegram_id);

        $this->assertStringContainsString('معرف', $body, 'the referral section is filled in');
        $this->assertStringContainsString('Reza', $body);
        $this->assertStringContainsString('4242', $body);
        $this->assertStringNotContainsString('ورود مستقیم', $body, 'and it is not reported as a direct arrival');
        // And the write really did happen on this update, so the assertion above is about ordering.
        $this->assertSame(
            $referrer->id,
            (int) BotUser::where('telegram_id', 7788)->value('referrer_id'),
        );
    }

    public function test_a_person_who_just_arrived_is_reported_as_a_direct_arrival(): void
    {
        // «No referrer and no link» is a real answer — the shop's own channel, or search — and an
        // empty section would read as missing data rather than as information.
        $body = $this->start($this->shop(), 7790);

        $this->assertStringContainsString('ورود مستقیم', $body);
    }

    public function test_the_announcement_fires_once_even_though_start_takes_an_early_exit(): void
    {
        // The route has a dozen early returns; the announcement sits in a `finally` so every one of
        // them still reports the arrival, exactly once.
        $tenant = $this->shop();

        $body = $this->start($tenant, 7791, 'topup');

        $this->assertSame(1, substr_count($body, 'کاربر تازه وارد شد'));
    }

    public function test_a_returning_customer_is_not_announced_again(): void
    {
        $tenant = $this->shop();
        $this->start($tenant, 7792);

        $second = $this->start($tenant, 7792);

        $this->assertStringNotContainsString('کاربر تازه وارد شد', $second);
    }

    // ── the content ─────────────────────────────────────────────────────

    public function test_the_message_carries_the_id_username_and_a_way_to_act_on_it(): void
    {
        $tenant = $this->shop();

        $body = $this->start($tenant, 7793, fromExtra: ['username' => 'ali_tg', 'first_name' => 'Ali']);
        $new = BotUser::where('telegram_id', 7793)->first();
        $this->assertNotNull($new);

        $this->assertStringContainsString('7793', $body, 'the id, copyable');
        $this->assertStringContainsString('ali_tg', $body);
        // «a new customer arrived» with nothing to press is a line in a log.
        $this->assertStringContainsString("auser:{$new->id}", $body);
        $this->assertStringContainsString("ausmsg:{$new->id}", $body);
    }

    public function test_a_display_name_with_html_in_it_does_not_break_the_send(): void
    {
        // Sent with HTML parse mode, and Telegram REJECTS malformed markup — so an unescaped `<` in
        // a Telegram display name would silently kill the one message announcing a new customer, for
        // exactly the customers whose names are unusual.
        $tenant = $this->shop();

        $body = $this->start($tenant, 7794, fromExtra: ['first_name' => 'Ali <b>VIP</b> & Co']);

        $this->assertStringContainsString('&lt;b&gt;', $body, 'the name arrives escaped');
        $this->assertStringNotContainsString('<b>VIP</b>', $body);
        $this->assertStringContainsString('کاربر تازه وارد شد', $body, 'and the message still goes out');
    }

    public function test_the_telegram_language_is_mentioned_only_when_it_is_not_the_shops_own(): void
    {
        $tenant = $this->shop();

        $persian = $this->start($tenant, 7795, fromExtra: ['language_code' => 'fa']);
        $this->assertStringNotContainsString('زبان تلگرام', $persian, 'every row would say «fa» otherwise');

        $foreign = $this->start($tenant, 7796, fromExtra: ['language_code' => 'ru']);
        $this->assertStringContainsString('زبان تلگرام', $foreign, 'and this is the customer support will struggle with');
    }

    // ── the notification survives being used ────────────────────────────

    /** The notification's own message id, as the tap helper below pretends it has. */
    private const NOTICE_MESSAGE_ID = 555;

    /**
     * Tap a callback as the admin, and report every API call as `method => body`.
     *
     * The method alone cannot answer this question. `SyntheticTap` posts an anchor message and the
     * screen then edits THAT, so an `editMessageText` happens either way — what separates «the
     * screen opened beside the notification» from «the screen was drawn over it» is which
     * message_id the edit names.
     *
     * @return list<array{method:string, body:string}>
     */
    private function tapAsAdmin(Tenant $tenant, string $data): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => self::NOTICE_MESSAGE_ID, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = [
                    'method' => basename((string) $r['request']->getUri()),
                    'body' => TelegramRequests::raw($r['request']),
                ];
            }
        }

        return $calls;
    }

    /** @param  list<array{method:string, body:string}>  $calls */
    private function methods(array $calls): array
    {
        return array_map(fn (array $c) => $c['method'], $calls);
    }

    /** Was the NOTIFICATION itself the thing edited? @param list<array{method:string, body:string}> $calls */
    private function editedTheNotice(array $calls): bool
    {
        foreach ($calls as $c) {
            if ($c['method'] === 'editMessageText'
                && str_contains($c['body'], '"message_id":'.self::NOTICE_MESSAGE_ID)) {
                return true;
            }
        }

        return false;
    }

    public function test_opening_the_profile_from_the_notice_does_not_edit_the_notice_away(): void
    {
        // The bug the seller hit: «اون گزینه که برای کاربر جدید گذاشتی، وقتی از گزینه‌ها استفاده
        // میکنم کلا پیام از بین میره» / «پیام ورود کاربر جدید تبدیل به منو ربات میشه». Every admin
        // screen draws with editMessageText, so a raw `auser:` on a notification replaced the
        // notification — losing the arrival, the referrer and the customer's id, which is often the
        // only place that id was written down.
        $tenant = $this->shop();
        $this->start($tenant, 7801);
        $new = BotUser::where('telegram_id', 7801)->first();
        $this->assertNotNull($new);

        $calls = $this->tapAsAdmin($tenant, NoticeAction::PREFIX."auser:{$new->id}");

        $this->assertFalse($this->editedTheNotice($calls), 'the notification must not be edited away');
        $this->assertContains('sendMessage', $this->methods($calls), 'an anchor is posted for the screen instead');
        $this->assertContains('editMessageText', $this->methods($calls), 'and the screen is drawn into it');
    }

    public function test_the_wrapper_is_what_makes_the_difference(): void
    {
        // The same target WITHOUT the wrapper still edits — which is correct for a button on a
        // screen, and is exactly why the distinction has to live in the button rather than in the
        // screen. If this ever stops editing, the test above has stopped proving anything.
        $tenant = $this->shop();
        $this->start($tenant, 7802);
        $new = BotUser::where('telegram_id', 7802)->first();
        $this->assertNotNull($new);

        $calls = $this->tapAsAdmin($tenant, "auser:{$new->id}");

        $this->assertTrue(
            $this->editedTheNotice($calls),
            'a bare target still edits the message it was tapped from — which is right on a screen',
        );
    }

    public function test_the_notice_buttons_point_at_the_customer_who_just_arrived(): void
    {
        $tenant = $this->shop();
        $body = $this->start($tenant, 7803);
        $new = BotUser::where('telegram_id', 7803)->first();
        $this->assertNotNull($new);

        $this->assertStringContainsString(NoticeAction::PREFIX."auser:{$new->id}", $body);
        $this->assertStringContainsString(NoticeAction::PREFIX."ausmsg:{$new->id}", $body);
    }

    public function test_a_notice_button_with_nothing_behind_it_draws_no_screen(): void
    {
        // An empty target would open the bot's default screen, which is how this bug looked to the
        // seller in the first place — a notification button that silently drew the menu.
        $tenant = $this->shop();

        $calls = $this->tapAsAdmin($tenant, NoticeAction::PREFIX);

        $this->assertNotContains('editMessageText', $this->methods($calls));
        $this->assertNotContains('sendMessage', $this->methods($calls));
        $this->assertContains('answerCallbackQuery', $this->methods($calls));
    }

    public function test_the_switch_that_turns_join_notices_off_still_turns_them_off(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['join_notify' => false]]);

        $body = $this->start($tenant, 7797);

        $this->assertStringNotContainsString('کاربر تازه وارد شد', $body);
    }

    /**
     * «من گروه با تاپیک ساختم چرا این پیام توی فروش میاد؟» — because a join was filed under sales,
     * there having been no stream of its own for one. It has one now.
     */
    public function test_a_join_goes_to_the_members_topic_when_the_shop_has_one(): void
    {
        $tenant = $this->shop();
        $this->pointStreams($tenant, [
            'sales' => 11,
            'members' => 22,
        ]);

        $body = $this->start($tenant, 9911);

        $this->assertStringContainsString('"message_thread_id":22', $body, 'the members topic');
        $this->assertStringNotContainsString('"message_thread_id":11', $body, 'not the sales topic');
    }

    /** A shop that has not split them keeps seeing joins exactly where it always did. */
    public function test_a_join_still_lands_in_sales_for_a_shop_that_has_no_members_channel(): void
    {
        $tenant = $this->shop();
        $this->pointStreams($tenant, ['sales' => 11]);

        $body = $this->start($tenant, 9912);

        $this->assertStringContainsString('"message_thread_id":11', $body);
        $this->assertStringContainsString('کاربر تازه وارد شد', $body);
    }

    /** Point the named streams at topics of one forum supergroup. @param array<string,int> $topics */
    private function pointStreams(Tenant $tenant, array $topics): void
    {
        $channels = [];
        foreach ($topics as $stream => $threadId) {
            $channels[$stream] = [
                'chat_id' => -100500, 'title' => 'G', 'thread_id' => $threadId, 'is_forum' => true,
            ];
        }

        $branding = $tenant->branding;
        $branding['notify_channels'] = $channels;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }
}
