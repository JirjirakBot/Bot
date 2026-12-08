<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\ChannelLeaveScreen;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🚪 خروج از کانال اجباری»: a customer leaving a required channel is told to the admins, with a
 * ready «come back» message to send them.
 */
class ChannelLeaveTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 4321;

    private Nutgram $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->notifier);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(bool $on = true): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'chl'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CHL', 'bot_username' => 'chlbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'channels' => ['@myshopchan']],
            'switches' => [ChannelLeaveScreen::SWITCH => $on],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Sara']);

        return $tenant;
    }

    private function membership(Tenant $tenant, string $old, string $new, string $channel = 'myshopchan'): string
    {
        return $this->fire($tenant, ['chat_member' => [
            'chat' => ['id' => -1001234, 'type' => 'channel', 'title' => 'کانال فروشگاه', 'username' => $channel],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Sara'],
            'date' => 1000,
            'old_chat_member' => ['status' => $old, 'user' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Sara']],
            'new_chat_member' => ['status' => $new, 'user' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Sara']]
                + ($new === 'kicked' ? ['until_date' => 0] : []),
        ]]);
    }

    private function fire(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        // The global middleware (the ban gate among it) attaches in preflight(); without it a test
        // never sees what a banned member's update does in production.
        (new \ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = TelegramRequests::raw($r['request']);
            }
        }

        return implode("\n", $out);
    }

    private function notified(): string
    {
        $out = [];
        foreach ($this->notifier->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = TelegramRequests::raw($r['request']);
            }
        }

        return implode("\n", $out);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    public function test_leaving_a_required_channel_is_told_to_the_admins_with_the_way_back(): void
    {
        $tenant = $this->shop();

        $this->membership($tenant, 'member', 'left');

        $notice = $this->notified();
        $this->assertStringContainsString((string) self::CUSTOMER, $notice);
        $id = $this->customer($tenant)->id;
        $this->assertStringContainsString("chlback:{$id}:0:", $notice);
        $this->assertStringContainsString("chlback:{$id}:".ChannelLeaveScreen::OFFER_PERCENT.':', $notice);
    }

    public function test_joining_another_channel_or_the_switch_off_says_nothing(): void
    {
        $tenant = $this->shop();
        $this->membership($tenant, 'left', 'member');
        $this->membership($tenant, 'member', 'left', channel: 'someoneelse');
        $this->assertSame('', $this->notified(), 'a join, or a channel the shop does not require');

        $off = $this->shop(on: false);
        $this->membership($off, 'member', 'left');
        $this->assertSame('', $this->notified(), 'off by default, and off means silent');
    }

    /** «🎁 پیام + کد» sends the customer a one-use code and the channel's link, once. */
    public function test_the_win_back_message_carries_a_one_use_code_and_is_sent_once(): void
    {
        $tenant = $this->shop();
        $this->membership($tenant, 'member', 'left');
        $id = $this->customer($tenant)->id;

        $key = array_key_first($this->customer($tenant)->meta['left_channels']);
        $out = $this->tapAsAdmin($tenant, "chlback:{$id}:".ChannelLeaveScreen::OFFER_PERCENT.":{$key}");

        $code = DiscountCode::where('tenant_id', $tenant->id)->sole();
        $this->assertSame(ChannelLeaveScreen::OFFER_PERCENT, (int) $code->value);
        $this->assertSame(1, (int) $code->max_uses);
        $this->assertStringContainsString('"chat_id":'.self::CUSTOMER, $out);
        $this->assertStringContainsString($code->code, $out);
        $this->assertStringContainsString('t.me/myshopchan', $out);

        $again = $this->tapAsAdmin($tenant, "chlback:{$id}:".ChannelLeaveScreen::OFFER_PERCENT.":{$key}");
        $this->assertSame(1, DiscountCode::where('tenant_id', $tenant->id)->count(), 'not a second code');
        $this->assertStringNotContainsString('"chat_id":'.self::CUSTOMER, $again, 'nothing sent to the customer again');
    }

    /** The shop banned them, and the ban kicked them from the channel: not a customer to win back. */
    public function test_a_ban_kicking_the_customer_out_is_not_a_leave_to_announce(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant)->forceFill(['is_banned' => true])->save();   // guarded: the ban screen sets it so

        $out = $this->membership($tenant, 'member', 'kicked');

        $this->assertSame('', $this->notified());
        $this->assertStringNotContainsString('-1001234', $out, 'and the «banned» sentence is not posted into the channel');
    }

    /** Leaving two channels keeps two records: each alert's button speaks about its own channel. */
    public function test_two_channels_left_are_two_records(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['channels' => ['@myshopchan', '@second']])]);

        $this->membership($tenant, 'member', 'left');
        $this->membership($tenant, 'member', 'left', channel: 'second');

        $this->assertCount(2, $this->customer($tenant)->meta['left_channels']);
    }

    /** A send that fails leaves no live code behind, and the button can be tried again. */
    public function test_a_failed_send_leaves_no_usable_code(): void
    {
        $tenant = $this->shop();
        $this->membership($tenant, 'member', 'left');
        $id = $this->customer($tenant)->id;
        $key = array_key_first($this->customer($tenant)->meta['left_channels']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->willReceive(['error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], false);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => "chlback:{$id}:".ChannelLeaveScreen::OFFER_PERCENT.":{$key}",
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private']],
        ]], Update::class));

        $this->assertSame(0, DiscountCode::where('tenant_id', $tenant->id)->where('is_active', true)->count(), 'no live code nobody received');
        $this->assertArrayNotHasKey('sent_at', $this->customer($tenant)->meta['left_channels'][$key]);
    }

    private function tapAsAdmin(Tenant $tenant, string $data): string
    {
        return str_replace('\\/', '/', $this->fire($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private']],
        ]]));
    }
}
