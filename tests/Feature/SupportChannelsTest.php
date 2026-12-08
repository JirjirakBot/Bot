<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\SupportContact;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What «🆘 پشتیبانی» offers is the shop's choice now, and so is «📡 وضعیت سرویس‌ها».
 *
 * Three switches asked for in one conversation, and the same rule under all of them: a button the
 * seller has withdrawn must be gone from the SCREEN and refused by the ACTION. Callback data lives in
 * a message on the customer's phone forever, so «تیکت جدید» from last month still reaches the handler
 * — and a ticket filed into a queue nobody reads is worse than a refusal, because the customer
 * believes they have been heard.
 *
 * Defaults are the other half. Every one of these features is live in every shop today, so tickets and
 * the status page default ON; the direct contact defaults OFF, because `branding['support']` has been
 * collected by the setup checklist for months without ever being shown to anybody and publishing it
 * unasked is not a decision to make for fourteen sellers.
 */
class SupportChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 4242;

    private int $n = 0;

    private function shop(array $switches = [], ?string $support = null): Tenant
    {
        $i = ++$this->n;
        $branding = ['name' => 'Shop', 'admin_ids' => [self::ADMIN]];
        if ($support !== null) {
            $branding['support'] = $support;
        }

        $tenant = Tenant::create([
            'slug' => "sup{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SUP{$i}", 'bot_username' => "supbot{$i}",
            'branding' => $branding,
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

                    // ── the direct support id ───────────────────────────────────────────────────────────────

    public function test_nothing_is_shown_until_the_shop_turns_it_on(): void
    {
        // The id has been collected by the setup checklist all along; showing it unasked would
        // publish something the seller entered for their own reference.
        $tenant = $this->shop(support: '@shop_support');

        $this->assertFalse(SupportContact::offered($tenant));
        $this->assertStringNotContainsString('t.me/shop_support', $this->tap($tenant, 'menu:support'));
    }

    public function test_a_username_becomes_a_tappable_link_for_the_customer(): void
    {
        $tenant = $this->shop(['support_direct' => true], support: '@shop_support');

        $body = $this->tap($tenant, 'menu:support');

        $this->assertStringContainsString('t.me/shop_support', $body);
        $this->assertStringContainsString('گفتگو با پشتیبانی', $body);
        $this->assertStringContainsString('@shop_support', $body, 'and readable in the text, to forward');
    }

    public function test_every_way_a_seller_writes_a_username_resolves_to_one_link(): void
    {
        foreach (['@shop_support', 'shop_support', 'https://t.me/shop_support', 't.me/shop_support'] as $typed) {
            $tenant = $this->shop(['support_direct' => true], support: $typed);

            $this->assertSame('https://t.me/shop_support', SupportContact::url($tenant), "«{$typed}»");
        }
    }

    /**
     * A numeric id is a real answer to «who do I contact» and cannot be a link.
     *
     * `tg://user?id=…` only resolves for a client that has already seen the account, so a button on it
     * opens nothing for most people. It goes in the text to copy instead.
     */
    public function test_a_numeric_id_is_shown_as_text_rather_than_a_dead_link(): void
    {
        $tenant = $this->shop(['support_direct' => true], support: '123456789');

        $this->assertNull(SupportContact::url($tenant));

        $body = $this->tap($tenant, 'menu:support');
        $this->assertStringContainsString('123456789', $body);
        $this->assertStringNotContainsString('t.me/123456789', $body);
    }

    public function test_a_group_invite_link_is_kept_whole(): void
    {
        // The part after the slash is an invite hash, not a username.
        $tenant = $this->shop(['support_direct' => true], support: 'https://t.me/+AbCdEf123');

        $this->assertSame('https://t.me/+AbCdEf123', SupportContact::url($tenant));
    }

    public function test_switched_on_with_no_id_shows_nothing_and_warns_the_admin(): void
    {
        $tenant = $this->shop(['support_direct' => true]);

        $this->assertFalse(SupportContact::offered($tenant), 'an empty id is not a contact');
        $this->assertStringNotContainsString('گفتگو با پشتیبانی', $this->tap($tenant, 'menu:support'));
        $this->assertStringContainsString('آیدی ثبت نشده', $this->tap($tenant, 'admin:supportcfg', self::ADMIN));
    }

            public function test_a_ticket_cannot_be_opened_from_an_old_message_after_the_queue_is_closed(): void
    {
        $tenant = $this->shop(['support_tickets' => false, 'support_direct' => true], support: '@shop_support');

        $body = $this->tap($tenant, 'ticketnew');

        $this->assertStringContainsString('غیرفعال', $body);
        // The refusal names the way that IS open, rather than leaving them with nothing.
        $this->assertStringContainsString('@shop_support', $body);
        $this->assertSame(0, Ticket::where('tenant_id', $tenant->id)->count());
    }

        public function test_an_existing_ticket_cannot_be_reopened_once_the_queue_is_closed(): void
    {
        $tenant = $this->shop(['support_tickets' => false]);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'subject' => 'old',
            'status' => 'open', 'last_message_at' => now(),
        ]);

        $this->assertStringContainsString('غیرفعال', $this->tap($tenant, "uticket:{$ticket->id}"));
    }

    /** Direct-only: the screen has to read as a shop that answers in DMs, not as a broken one. */
    public function test_a_direct_only_shop_tells_the_customer_where_to_write(): void
    {
        $tenant = $this->shop(['support_tickets' => false, 'support_direct' => true], support: '@shop_support');

        $body = $this->tap($tenant, 'menu:support');

        $this->assertStringContainsString('مستقیماً به پشتیبانی پیام بدهید', $body);
        $this->assertStringContainsString('t.me/shop_support', $body);
    }

    public function test_both_off_says_so_plainly_instead_of_drawing_an_empty_screen(): void
    {
        $tenant = $this->shop(['support_tickets' => false]);

        $body = $this->tap($tenant, 'menu:support');

        $this->assertStringContainsString('راه ارتباطی فعالی ثبت نشده', $body);
    }

    // ── the admin screen ────────────────────────────────────────────────────────────────────

    public function test_the_support_desk_links_to_the_settings(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('admin:supportcfg', $this->tap($tenant, 'admin:tickets', self::ADMIN));
    }

    public function test_the_settings_screen_shows_both_switches_and_the_id(): void
    {
        $tenant = $this->shop(['support_direct' => true], support: '@shop_support');

        $body = $this->tap($tenant, 'admin:supportcfg', self::ADMIN);

        $this->assertStringContainsString('admin:toggle:support_tickets', $body);
        $this->assertStringContainsString('admin:toggle:support_direct', $body);
        $this->assertStringContainsString('setval:support', $body, 'the id is editable from here');
        $this->assertStringContainsString('@shop_support', $body);
    }

    public function test_both_switches_flip_from_that_screen_and_return_to_it(): void
    {
        $tenant = $this->shop();

        foreach (['support_tickets' => false, 'support_direct' => true] as $key => $expected) {
            $body = $this->tap($tenant->fresh(), "admin:toggle:{$key}", self::ADMIN);

            $this->assertSame($expected, Switches::enabled($tenant->fresh(), $key), "{$key} did not flip");
            $this->assertStringContainsString('تنظیمات پشتیبانی', $body, 'and it returns to the screen it lives on');
        }
    }

    public function test_a_customer_cannot_reach_the_settings(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:supportcfg');

        $this->assertStringNotContainsString('admin:toggle:support_tickets', $body);
    }

    public function test_the_screen_warns_when_a_shop_has_closed_every_channel(): void
    {
        $tenant = $this->shop(['support_tickets' => false]);

        $this->assertStringContainsString('هر دو خاموش', $this->tap($tenant, 'admin:supportcfg', self::ADMIN));
    }

    // ── the ticket queue, which a shop can decline ──────────────────────────────────────

    public function test_tickets_are_on_by_default(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'menu:support');
        $this->assertStringContainsString('ticketnew', $body);
    }

    public function test_switching_tickets_off_removes_the_queue(): void
    {
        $tenant = $this->shop(['support_tickets' => false], support: '@shop_support');

        $body = $this->tap($tenant, 'menu:support');

        $this->assertStringNotContainsString('ticketnew', $body);
    }
}
