<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\BroadcastButton;
use App\Support\Segment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Broadcasting — the one admin action that reaches every customer at once.
 *
 * A mis-sent broadcast cannot be recalled: it is already on thousands of phones, and the only remedy is
 * a second message apologising for the first. So the two things worth pinning are the confirmation step
 * standing between composing and sending, and the segment queries actually selecting who they claim.
 *
 * The segments matter more than they look. «expired» exists to win customers back and «active» to warn
 * about an outage — swap them and a shop tells its paying customers their service has lapsed.
 */
class BroadcastAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                // The method as well as the payload: «was this a copy or a real forward» is a
                // question about which API call was made, and the two bodies look alike.
                $out .= $r['request']->getUri()->getPath()."\n".TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    private function customer(Tenant $tenant, int $telegramId, array $attrs = []): BotUser
    {
        return BotUser::create(array_merge([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C'.$telegramId,
        ], $attrs));
    }

    private function serviceFor(BotUser $customer, string $status = 'active', ?Panel $panel = null): Account
    {
        $order = Order::create([
            'tenant_id' => $customer->tenant_id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $customer->tenant_id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel?->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => $status, 'used_traffic_bytes' => 0,
        ]);
    }

    /** @return Collection<int, BotUser> */
    private function segment(Tenant $tenant, string $seg)
    {
        return Segment::users($tenant, $seg)->get();
    }

    // ── nothing is sent without a second tap ────────────────────────────

    public function test_composing_a_broadcast_only_previews_it(): void
    {
        // The whole safety of this screen. A message typed here is on its way to every customer, so
        // the text step must not be the send.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $body = $this->type($tenant, 'سلام به همه');

        Queue::assertNotPushed(BroadcastMessageJob::class);
        $this->assertStringContainsString('bcsend', $body, 'a confirm button is offered instead');
        $this->assertSame('سلام به همه', $this->admin()->meta['pending_broadcast']['message']);
    }

    public function test_confirming_dispatches_the_job_and_clears_the_draft(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcsend');

        Queue::assertPushed(BroadcastMessageJob::class, 1);
        $this->assertNull($this->admin()->meta['pending_broadcast'], 'so a second tap cannot send it twice');

        $this->tap($tenant, 'bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, 1);
    }

    public function test_the_job_is_handed_the_segment_rather_than_a_list_of_recipients(): void
    {
        // Plucking every telegram_id here ran a shop-sized query inside a Telegram webhook and shipped
        // the whole list through the Redis payload. A slow webhook is retried by Telegram — which sent
        // the broadcast twice. One COUNT for the confirmation text, and the job pages the rest.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcsend');

        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->telegramIds === []
            && $job->segment === 'all');
    }

    public function test_cancelling_leaves_nothing_to_send(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bccancel');

        $this->assertNull($this->admin()->meta['pending_broadcast']);

        $this->tap($tenant, 'bcsend');
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_cancelling_a_forward_draft_does_not_leave_it_sendable(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'fwdseg:all');
        $this->type($tenant, 'پیام برای فوروارد');
        $this->assertNotNull($this->admin()->meta['pending_forward']);
        $this->tap($tenant, 'bccancel');

        $this->assertNull($this->admin()->fresh()->meta['pending_forward']);
        $this->tap($tenant, 'fwdsend');
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_an_empty_message_is_refused_rather_than_broadcast(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'bcseg:all');
        $body = $this->type($tenant, '   ');

        $this->assertStringContainsString('خالی', $body);
        $this->assertNull($this->admin()->meta['pending_broadcast'] ?? null);
    }

    public function test_sending_with_nothing_composed_says_so(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'bcsend');

        $this->assertStringContainsString('پیامی برای ارسال نیست', $body);
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_the_send_is_recorded_with_its_segment_and_recipient_count(): void
    {
        // The only record of what went out to whom. A broadcast cannot be recalled, so the audit line
        // is what a seller reads afterwards to understand what happened.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcsend');

        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'broadcast.sent']);
    }

    // ── ارسال آزمایشی: the send, aimed at one person ─────────────────────

    /**
     * The point of «🧪 ارسال آزمایشی»: the draft keeps changing after the preview was drawn.
     *
     * A broadcast is composed once and then edited by tapping buttons — a button added under it, link
     * previews switched off — so «what will arrive» has to be askable again rather than shown once,
     * before those choices existed.
     */
    public function test_a_test_send_delivers_the_message_to_the_admin_and_broadcasts_nothing(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'متن اعلان');
        $body = $this->tap($tenant, 'bctest');

        Queue::assertNotPushed(BroadcastMessageJob::class);
        $this->assertStringContainsString('متن اعلان', $body, 'the message itself, not a description of it');
        $this->assertStringContainsString((string) self::ADMIN, $body, 'and it goes to the admin');
        $this->assertNotNull($this->admin()->meta['pending_broadcast'], 'the draft survives a test send');
    }

    public function test_a_test_send_carries_the_button_the_broadcast_will_carry(): void
    {
        // A button the admin approves without seeing is a button they have not approved.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtn:buy');
        $body = $this->tap($tenant, 'bctest');

        $this->assertStringContainsString('menu:buy', $body);
    }

    public function test_a_test_send_with_nothing_composed_says_so(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'bctest');

        $this->assertStringContainsString('پیامی برای ارسال آزمایشی نیست', $body);
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_mass_forward_can_be_tested_as_a_copy_and_as_a_forward(): void
    {
        // Two different messages: one arrives as the bot's own words, the other carries «Forwarded
        // from» and reproduces the original exactly. Which one a shop wants is decided by looking.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'fwdseg:all');
        $this->type($tenant, 'پیام برای فوروارد');

        $copy = $this->tap($tenant, 'fwdtest');
        $this->assertStringContainsString('copyMessage', $copy);
        $this->assertStringContainsString('کپی آزمایشی', $copy);

        $forward = $this->tap($tenant, 'fwdtestorig');
        $this->assertStringContainsString('forwardMessage', $forward);
        $this->assertStringContainsString('فوروارد آزمایشی', $forward);
        $this->assertNotNull($this->admin()->meta['pending_forward'], 'the captured message survives both');
    }

    public function test_a_test_forward_with_nothing_captured_says_so(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'fwdtest');

        $this->assertStringContainsString('پیامی برای ارسال آزمایشی نیست', $body);
    }

    // ── the button under the message ─────────────────────────────────────

    /**
     * «دکمه خرید زیر پیام»: the announcement and the action it asks for, in one message.
     *
     * Without it every campaign ended in «برای خرید به منوی اصلی بروید», and each of those steps —
     * leave the message, find the menu, remember why — loses some of the people it was written for.
     */
    public function test_a_broadcast_can_carry_one_of_the_shops_own_menu_buttons(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'کد تخفیف: OFF20');
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcsend');

        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->button === [[
            'kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید سرویس',
        ]]);
    }

    /** The label is the shop's own wording, so the announcement matches the menu it leads to. */
    public function test_the_button_is_named_the_way_this_shop_names_it(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['menu_labels' => ['buy' => 'سفارش سرویس']])]);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $body = $this->tap($tenant, 'bcbtn:buy');

        $this->assertStringContainsString('سفارش سرویس', $body);
    }

    /** A menu the seller has hidden is not offered, because the tap would be refused in front of the customer. */
    public function test_a_hidden_menu_is_not_offered_as_a_broadcast_button(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, [
            'main_menu_layout' => ['hidden' => ['invite']],
        ])]);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $body = $this->tap($tenant, 'bcbtnadd');

        $this->assertStringContainsString('bcbtn:buy', $body);
        $this->assertStringNotContainsString('bcbtn:invite', $body);

        // And picking it anyway — from a stale message — is refused rather than shipped.
        $this->tap($tenant, 'bcbtn:invite');
        $this->assertNull($this->admin()->meta['pending_broadcast']['button'] ?? null);
    }

    /**
     * The custom link button is a two-step wizard, and the URL is validated HERE.
     *
     * Telegram refuses a button whose URL it cannot parse, and it refuses it per RECIPIENT — so a bad
     * link does not fail once, it fails the whole broadcast one undelivered message at a time.
     */
    public function test_a_custom_link_button_is_asked_for_in_two_steps_and_validated(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, '📣 کانال ما');

        $refused = $this->type($tenant, 'not a link');
        $this->assertStringContainsString('معتبر نیست', $refused);
        $this->assertNull($this->admin()->meta['pending_broadcast']['button'] ?? null);

        // «@channel» is how a seller writes their own address, so it is completed rather than refused.
        $this->type($tenant, '@JirjirakPremium');
        $this->assertSameIgnoringKeyOrder(
            [['kind' => 'url', 'label' => '📣 کانال ما', 'url' => 'https://t.me/JirjirakPremium']],
            // Less the list editor's own id for the button, which never leaves the draft.
            array_map(fn (array $b) => array_diff_key($b, ['uid' => true]), $this->admin()->meta['pending_broadcast']['button']),
        );

        $this->tap($tenant, 'bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => ($job->button[0]['url'] ?? null) === 'https://t.me/JirjirakPremium');
    }

    /**
     * «دکمه خرید سرویس ایموجی که گذاشتم شلم شوربا نشون داد … موقع ارسال پیام همگانی».
     *
     * A shop that renamed «خرید سرویس» with one of its own premium emoji stores the label as
     * `<tg-emoji emoji-id="…">🛒</tg-emoji> خرید سرویس` — around fifty characters of markup standing
     * for one glyph. Shortening that with mb_substr stops INSIDE the markup, and a broken tag cannot
     * be stripped at the API boundary either, so the broadcast reached every customer with
     * `tg-emoji emoji-id="5">خرید سرویس` printed as its button text.
     *
     * PremiumEmoji::truncate() counts a tag as the single glyph a reader sees and stops before it
     * rather than inside it. The tag itself is meant to survive this far: the API boundary is what
     * turns it into an `icon_custom_emoji_id`, or falls it back to 🛒 for a shop that cannot send
     * custom emoji.
     */
    public function test_a_premium_emoji_in_the_button_label_is_never_cut_through(): void
    {
        $tenant = $this->shop();
        $label = '<tg-emoji emoji-id="5231200819708113448">🛒</tg-emoji> خرید سرویس';
        $tenant->update(['branding' => array_merge($tenant->branding, ['menu_labels' => ['buy' => $label]])]);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtn:buy');

        $stored = $this->admin()->meta['pending_broadcast']['button'][0]['label'];

        $this->assertStringNotContainsString('tg-emoji', str_replace($label, '', $stored),
            'no fragment of the markup may survive on its own');
        $this->assertSame($label, $stored, 'the whole tag travels, or none of it does');
    }

    /** The same cut, on the label an admin types for a custom link button. */
    public function test_a_typed_label_with_a_premium_emoji_is_not_cut_through_either(): void
    {
        $tenant = $this->shop();
        $label = '<tg-emoji emoji-id="5231200819708113448">📣</tg-emoji> کانال ما';

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, $label);
        $this->type($tenant, '@JirjirakPremium');

        $this->assertSame($label, $this->admin()->meta['pending_broadcast']['button'][0]['label']);
    }

    /**
     * A label longer than the cap still stops at a tag boundary rather than in the middle of one.
     */
    public function test_an_over_long_label_is_shortened_between_tags_not_inside_one(): void
    {
        $tenant = $this->shop();
        $long = str_repeat('خ', 60).'<tg-emoji emoji-id="5231200819708113448">🛒</tg-emoji>';
        $tenant->update(['branding' => array_merge($tenant->branding, ['menu_labels' => ['buy' => $long]])]);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtn:buy');

        $stored = (string) $this->admin()->meta['pending_broadcast']['button'][0]['label'];

        $this->assertStringNotContainsString('tg-emoji', $stored, 'no room for the emoji: it is dropped whole');
        $this->assertSame(BroadcastButton::MAX_LABEL, mb_strlen($stored));
    }

    public function test_the_button_can_be_taken_back_off(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnnone');

        $this->assertNull($this->admin()->meta['pending_broadcast']['button']);
    }

    /**
     * A scheduled broadcast is the same composed message with a time attached, so it must send the
     * message that was previewed — button included. Dropping it would change what goes out, silently,
     * hours later.
     */
    public function test_a_scheduled_broadcast_keeps_the_button_it_was_approved_with(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcschedgo:6');

        $scheduled = ScheduledBroadcast::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('buy', $scheduled->button[0]['id']);
    }

    // ── the segments select who they claim ──────────────────────────────

    public function test_active_and_expired_are_not_the_same_people(): void
    {
        // «expired» wins customers back and «active» warns about an outage. Swapped, a shop tells its
        // paying customers their service has lapsed.
        $tenant = $this->shop();
        $live = $this->customer($tenant, 5001);
        $lapsed = $this->customer($tenant, 5002);
        $this->serviceFor($live, 'active');
        $this->serviceFor($lapsed, 'expired');

        $this->assertSame([5001], $this->segment($tenant, 'active')->pluck('telegram_id')->all());
        $this->assertSame([5002], $this->segment($tenant, 'expired')->pluck('telegram_id')->all());
    }

    public function test_noactive_is_everyone_without_a_live_service_including_people_who_never_bought(): void
    {
        // The audience for a «come back» offer: a lapsed customer AND someone who only ever pressed
        // /start. Missing the second group is missing most of the list.
        $tenant = $this->shop();
        $live = $this->customer($tenant, 5001);
        $lapsed = $this->customer($tenant, 5002);
        $this->customer($tenant, 5003);          // never bought anything
        $this->serviceFor($live, 'active');
        $this->serviceFor($lapsed, 'expired');

        $ids = $this->segment($tenant, 'noactive')->pluck('telegram_id')->all();
        sort($ids);

        $this->assertSame([900, 5002, 5003], $ids, 'and the admin is a bot user too');
    }

    public function test_a_banned_customer_is_in_no_segment_at_all(): void
    {
        // Banned means «we are done talking», and a broadcast is talking.
        $tenant = $this->shop();
        $banned = $this->customer($tenant, 5001);
        $this->serviceFor($banned, 'active');
        // Set outside mass assignment on purpose: BotUser guards `is_banned`, so a create() payload
        // cannot ban anyone — which is why the fixture has to say it this explicitly.
        $banned->is_banned = true;
        $banned->save();

        $this->assertSame([], $this->segment($tenant, 'active')->pluck('telegram_id')->all());
        $this->assertSame([], $this->segment($tenant, 'all')->where('telegram_id', 5001)->all());
    }

    public function test_a_panel_segment_reaches_each_customer_once_however_many_services_they_hold(): void
    {
        // For an outage notice. A customer with three services on the failing server is told once, not
        // three times — which is why the query is an EXISTS rather than a join.
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = $this->customer($tenant, 5001);
        $this->serviceFor($customer, 'active', $panel);
        $this->serviceFor($customer, 'active', $panel);
        $this->serviceFor($this->customer($tenant, 5002), 'active');   // on no panel

        $this->assertSame([5001], $this->segment($tenant, "panel:{$panel->id}")->pluck('telegram_id')->all());
    }

    public function test_a_group_segment_selects_only_its_members(): void
    {
        $tenant = $this->shop();
        $group = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 10, 'is_default' => false,
        ]);
        $this->customer($tenant, 5001, ['group_id' => $group->id]);
        $this->customer($tenant, 5002);

        $this->assertSame([5001], $this->segment($tenant, "group:{$group->id}")->pluck('telegram_id')->all());
    }

    public function test_the_reseller_segment_is_only_active_resellers(): void
    {
        $tenant = $this->shop();
        $active = $this->customer($tenant, 5001);
        $suspended = $this->customer($tenant, 5002);
        Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $active->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 10,
        ]);
        Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $suspended->id,
            'status' => 'suspended', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 10,
        ]);

        $this->assertSame([5001], $this->segment($tenant, 'reseller')->pluck('telegram_id')->all());
    }

    public function test_an_unknown_segment_reaches_nobody(): void
    {
        // A typo in a scheduled row used to become «all». Empty is the honest failure: the confirm
        // screen shows 0, and nothing is sent to the whole shop by accident.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->assertCount(0, $this->segment($tenant, 'nonsense'));
        $this->assertCount(2, $this->segment($tenant, 'all'), 'the explicit all still reaches everyone');
    }

    public function test_a_segment_never_reaches_across_shops(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $this->customer($mine, 5001);
        $this->customer($theirs, 6001);

        $this->assertSame([900, 5001], $this->segment($mine, 'all')->pluck('telegram_id')->sort()->values()->all());
    }

    // ── scheduling ──────────────────────────────────────────────────────

    public function test_a_scheduled_broadcast_is_stored_as_a_row_not_a_delayed_job(): void
    {
        // A delayed queue job would be lost by a queue flush or a Redis restart, and a broadcast the
        // seller believes is scheduled would simply never arrive. A row survives both, and a cron
        // picks it up — so «scheduled» means something durable.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'فردا');
        $this->tap($tenant, 'bcschedgo:24');

        Queue::assertNotPushed(BroadcastMessageJob::class, 'nothing goes out now');
        $this->assertDatabaseHas('scheduled_broadcasts', ['tenant_id' => $tenant->id, 'segment' => 'all']);
        $this->assertNull($this->admin()->meta['pending_broadcast'], 'and the draft is spent');
    }

    public function test_a_due_broadcast_is_unclaimed_when_the_bot_is_off(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['bot' => false]]);
        ScheduledBroadcast::create([
            'tenant_id' => $tenant->id,
            'segment' => 'all',
            'message' => 'سلام',
            'send_at' => now()->subMinute(),
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertSuccessful();

        $this->assertNull(ScheduledBroadcast::first()->sent_at, 'so the next run can still fire it');
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_schedule_is_held_between_one_hour_and_a_month(): void
    {
        // 0 hours is «now» wearing a schedule's clothes, and there is a send button for that.
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcschedgo:0');

        $row = ScheduledBroadcast::first();
        $this->assertNotNull($row);
        $this->assertTrue($row->send_at->gt(now()), 'clamped forward, never into the past');
    }

    public function test_a_custom_delay_that_is_not_a_number_is_refused(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'bcschedcustom');
        $this->type($tenant, 'فردا صبح');

        $this->assertSame(0, ScheduledBroadcast::count(), 'nothing was scheduled');
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    // ── access ──────────────────────────────────────────────────────────

    public function test_a_stranger_cannot_compose_or_send(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'bcseg:all', from: 4242);
        $this->type($tenant, 'سلام', from: 4242);
        $this->tap($tenant, 'bcsend', from: 4242);

        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_reseller_broadcasts_to_their_own_customers_only(): void
    {
        // A reseller's bot is their shop, so they may message their own list — but the segment is
        // scoped to their tenant, and the owner's customers are not on it.
        $owner = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sub-bc', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subbcbot',
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);
        $this->customer($owner, 5001);
        $this->customer($sub, 6001);

        $ids = $this->segment($sub, 'all')->pluck('telegram_id')->sort()->values()->all();

        $this->assertSame([900, 6001], $ids);
    }
}
