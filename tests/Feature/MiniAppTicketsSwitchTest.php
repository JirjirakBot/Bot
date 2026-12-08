<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * «سیستم تیکت» switched off holds in the mini-app too.
 *
 * The bot has always refused a ticket action on a shop with `support_tickets` off. The mini-app's
 * endpoints did not ask: a customer could open a ticket, reply, edit and upload files into a queue the
 * shop had closed — the one outcome the bot's refusal exists to prevent. Reading stays open: the
 * answers the shop already gave are still the customer's.
 */
class MiniAppTicketsSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_TOKEN';

    private ?Nutgram $fake = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(bool $tickets, ?string $support = null): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => array_filter(['admin_ids' => [900], 'support' => $support]),
            'switches' => ['support_tickets' => $tickets, 'support_direct' => $support !== null],
        ]);
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    private function hit(Tenant $t, BotUser $u, string $path, array $body = [])
    {
        return $this->post("/app/{$t->slug}/api/{$path}", array_merge(['initData' => $this->initData($u)], $body), ['Accept' => 'application/json']);
    }

    /** @return array{Tenant, BotUser, Ticket, TicketMessage} */
    private function world(bool $tickets, ?string $support = null): array
    {
        $t = $this->shop($tickets, $support);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 7001, 'first_name' => 'Ali']);
        $ticket = Ticket::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 's', 'status' => 'open', 'last_message_at' => now()]);
        $mine = $ticket->post('user', 'سؤال');

        return [$t, $u, $ticket, $mine];
    }

    public function test_every_ticket_write_is_refused_with_the_bots_own_words(): void
    {
        [$t, $u, $ticket, $mine] = $this->world(false, '@shop_help');
        $reason = 'سیستم تیکت غیرفعال است. لطفاً مستقیماً به پشتیبانی پیام بدهید: @shop_help';

        $this->hit($t, $u, 'ticketCreate', ['body' => 'تازه'])->assertForbidden()
            ->assertJsonPath('error', $reason)->assertJsonPath('code', 'tickets_off');
        $this->hit($t, $u, 'ticketReply', ['id' => $ticket->id, 'body' => 'ادامه'])->assertForbidden()->assertJsonPath('error', $reason);
        $this->hit($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => UploadedFile::fake()->image('a.png')])->assertForbidden();
        $this->hit($t, $u, 'ticketEdit', ['message' => $mine->id, 'body' => 'اصلاح'])->assertForbidden();

        $this->assertSame(1, Ticket::count(), 'a ticket was opened on a closed queue');
        $this->assertSame(1, $ticket->messages()->count(), 'a message was posted to a closed queue');
        $this->assertSame('سؤال', $mine->fresh()->body);
        $this->assertSame([], Storage::allFiles(), 'the refused upload was kept');
        $this->assertSame([], $this->fake->getRequestHistory(), 'the staff were alerted about a refused message');
    }

    public function test_reading_stays_open_and_the_app_is_told_why_it_cannot_write(): void
    {
        [$t, $u, $ticket] = $this->world(false);

        $this->hit($t, $u, 'tickets')->assertOk()
            ->assertJsonPath('tickets.0.id', $ticket->id)
            ->assertJsonPath('closedReason', 'سیستم تیکت در حال حاضر غیرفعال است.');
        $this->hit($t, $u, 'ticket', ['id' => $ticket->id])->assertOk()
            ->assertJsonPath('messages.0.body', 'سؤال')
            ->assertJsonPath('closedReason', 'سیستم تیکت در حال حاضر غیرفعال است.');
    }

    public function test_with_tickets_on_nothing_changes(): void
    {
        [$t, $u, $ticket] = $this->world(true);

        $this->hit($t, $u, 'tickets')->assertOk()->assertJsonPath('closedReason', null);
        $this->hit($t, $u, 'ticketReply', ['id' => $ticket->id, 'body' => 'ادامه'])->assertOk();
        $this->assertSame(2, $ticket->messages()->count());
    }

    /** No browser in this suite: the ticket flow must draw the reason in place of both composers. */
    public function test_the_app_swaps_both_composers_for_the_reason(): void
    {
        $js = file_get_contents(resource_path('js/miniapp-v2/flow-support.js'));

        // The list: «تیکت جدید» is only drawn while the shop takes tickets, else the server's reason (support-09).
        $this->assertStringContainsString("if (!L.reason) cta = dockCta(JK.btn(L.tickets.length ? 'تیکت جدید'", $js, 'the «تیکت جدید» button ignores the switch');
        $this->assertStringContainsString('fmt.text(L.reason)', $js);
        // The thread: no composer while the reason stands (support-16), and the note carries the server's words.
        $this->assertStringContainsString('if (T.closedReason) return \'\';', $js, 'the reply box ignores the switch');
        $this->assertStringContainsString('fmt.text(T.closedReason)', $js);
        // A write refused in flight (the switch turned off while the page was open) swaps the box too.
        $this->assertStringContainsString("e.code === 'tickets_off'", $js);
        // The list and thread read the sentence from the endpoints this test file already drives.
        $this->assertStringContainsString("JK.api('tickets', { page: 0 })", $js);
    }
}
