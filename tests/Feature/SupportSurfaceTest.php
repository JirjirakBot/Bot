<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\EmergencyConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What the customer's support surface says when it is switched ON.
 *
 * SupportChannelsTest is thorough about the opposite: every one of these screens is gone from the
 * keyboard and refused by the action once a seller withdraws it. What none of it asserts is the
 * content — so «📡 وضعیت سرویس‌ها» could have listed nothing, marked a dead panel green, or swallowed
 * a maintenance banner, and the suite would have stayed green because the button was in the right
 * state.
 *
 * The status page is the one screen in the bot a customer opens specifically because something is
 * wrong. A page that says 🟢 while their config is dead does not just fail to help — it is the reason
 * the next customer does not bother opening it.
 */
class SupportSurfaceTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 8801;

    private const OTHER = 8802;

    private int $shops = 0;

    private function shop(array $switches = [], array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "sfc{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SFC{$n}", 'bot_username' => "sfcbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'Sara']);

        return $tenant;
    }

    private function panel(Tenant $tenant, string $name, string $status = 'active', array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => $name,
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => $status, 'audience' => 'all', 'meta' => $meta ?: null,
        ]);
    }

    private function location(Tenant $tenant, string $name, string $panelStatus = 'active', bool $sellable = true): Location
    {
        $panel = $this->panel($tenant, $name.'-panel', $panelStatus);

        return Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name,
            'external_ref' => '1', 'sale_enabled' => $sellable, 'sort_order' => 1,
        ]);
    }

    private function user(Tenant $tenant, int $telegramId = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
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

    private function type(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

                                                                    // ── 🎫 the thread, from the customer's side ─────────────────────────

    private function ticketFor(Tenant $tenant, int $owner = self::CUSTOMER, string $status = 'open'): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->user($tenant, $owner)->id,
            'subject' => 'سرویسم قطع است', 'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', 'سرویسم قطع است');
        $ticket->update(['status' => $status]);

        return $ticket->fresh();
    }

    public function test_the_thread_labels_each_side_from_the_readers_own_point_of_view(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant);
        $ticket->post('admin', 'سرور را بررسی کردیم');

        $body = $this->tap($tenant, "uticket:{$ticket->id}");

        $this->assertStringContainsString('👤 شما', $body, 'the customer\'s own message is «you»');
        $this->assertStringContainsString('👨‍💻 پشتیبانی', $body, 'and the shop is named as support, not as «you»');
    }

    /** A tick reports whether the OTHER side read it, so it only means anything on your own message. */
    public function test_opening_the_thread_marks_the_shops_replies_read(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant);
        $reply = $ticket->post('admin', 'بررسی شد');

        $this->assertNull($reply->fresh()->read_at);
        $this->tap($tenant, "uticket:{$ticket->id}");
        $this->assertNotNull($reply->fresh()->read_at);
    }

    public function test_a_closed_ticket_can_be_read_but_not_replied_to(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant, status: 'closed');

        $view = $this->tap($tenant, "uticket:{$ticket->id}");
        $this->assertStringContainsString('سرویسم قطع است', $view, 'the history stays readable');
        $this->assertStringNotContainsString("utreply:{$ticket->id}", $view);

        // And the stale button from before it was closed is refused too.
        $body = $this->tap($tenant, "utreply:{$ticket->id}");
        $this->assertStringContainsString('قابل پاسخ نیست', $body);
        $this->assertNull($this->user($tenant)->fresh()->meta['awaiting'] ?? null);
    }

    public function test_a_reply_typed_after_the_ticket_was_closed_is_not_filed(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant);

        $this->tap($tenant, "utreply:{$ticket->id}");
        $ticket->update(['status' => 'closed']);
        $body = $this->type($tenant, 'یک چیز دیگر هم هست');

        $this->assertSame(1, $ticket->messages()->count(), 'the thread is unchanged');
        $this->assertStringContainsString('قابل پاسخ نیست', $body);
    }

    public function test_a_reply_re_opens_the_thread_and_reaches_the_shop(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant);
        $ticket->post('admin', 'الان درست شد؟');
        $this->assertSame('pending', $ticket->fresh()->status);

        $this->tap($tenant, "utreply:{$ticket->id}");
        $body = $this->type($tenant, 'نه هنوز');

        $this->assertSame('open', $ticket->fresh()->status, 'the customer answering puts it back in the queue');
        // reorder() first: the relation bakes in orderBy('id') ascending, so a bare latest('id')
        // would hand back the OLDEST message — the same trap SupportScreen::threadText documents.
        $this->assertSame('نه هنوز', $ticket->messages()->reorder()->latest('id')->first()->body);
        $this->assertStringContainsString('پاسخ شما ثبت شد', $body);
    }

    // ── one customer's thread is not another's ──────────────────────────

    public function test_a_customer_cannot_open_somebody_elses_ticket(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant, owner: self::OTHER);

        $body = $this->tap($tenant, "uticket:{$ticket->id}", from: self::CUSTOMER);

        $this->assertStringContainsString('تیکت یافت نشد', $body);
        $this->assertStringNotContainsString('سرویسم قطع است', $body);
    }

    public function test_a_customer_cannot_post_into_somebody_elses_ticket(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFor($tenant, owner: self::OTHER);

        $this->tap($tenant, "utreply:{$ticket->id}", from: self::CUSTOMER);
        // …and not by arming the step by hand either, which is what the id in `awaiting` invites.
        $intruder = $this->user($tenant, self::CUSTOMER);
        $intruder->update(['meta' => ['awaiting' => "utreply:{$ticket->id}"]]);
        $this->type($tenant, 'من هم همین مشکل را دارم', from: self::CUSTOMER);

        $this->assertSame(1, $ticket->messages()->count());
    }

    public function test_a_ticket_in_another_shop_is_not_reachable(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $foreign = $this->ticketFor($other);

        $body = $this->tap($mine, "uticket:{$foreign->id}");

        $this->assertStringContainsString('تیکت یافت نشد', $body);
    }

    public function test_the_emergency_button_appears_only_when_the_shop_offers_one(): void
    {
        $off = $this->shop();
        $this->location($off, 'آلمان');
        $this->assertStringNotContainsString('emgreq', $this->tap($off, 'menu:serverstatus'));

        $on = $this->shop();
        $this->location($on, 'آلمان');
        EmergencyConfig::save($on, ['enabled' => true]);
        $this->assertStringContainsString('emgreq', $this->tap($on->fresh(), 'menu:serverstatus'));
    }

    public function test_asking_for_an_emergency_config_while_it_is_off_says_so(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'emgreq');

        $this->assertStringContainsString('غیرفعال', $body);
    }

    public function test_a_shop_with_no_healthy_server_cannot_hand_one_out(): void
    {
        $tenant = $this->shop();
        $this->location($tenant, 'آلمان', panelStatus: 'unreachable');
        EmergencyConfig::save($tenant, ['enabled' => true]);

        $body = $this->tap($tenant->fresh(), 'emgreq');

        $this->assertStringContainsString('امکان ارائه کانفیگ اضطراری نیست', $body);
    }

    /** One per customer per window — the whole point of the cooldown is a frustrated user. */
    public function test_a_customer_inside_the_cooldown_is_pointed_at_renewing_instead(): void
    {
        $tenant = $this->shop();
        $this->location($tenant, 'آلمان');
        EmergencyConfig::save($tenant, ['enabled' => true, 'cooldown_days' => 7]);

        $user = $this->user($tenant);
        $user->update(['meta' => array_merge($user->meta ?? [], ['emergency_last_at' => now()->subDay()->toDateTimeString()])]);

        $body = $this->tap($tenant->fresh(), 'emgreq');

        $this->assertStringContainsString('اخیراً کانفیگ اضطراری دریافت کرده‌اید', $body);
    }
}
