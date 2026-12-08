<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\NotificationChannels;
use App\Support\ReceiptReview;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📍 مقصد رسیدها» — who a receipt is sent to, and every copy agreeing once it is decided.
 */
class ReceiptDestinationTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 9001;

    private const FINANCE = 9002;

    private const SUPPORT = 9003;

    private const CHANNEL = -100777;

    private ?Nutgram $fake = null;

    /** @return array{0: Tenant, 1: Payment} */
    private function world(bool $channel = true): array
    {
        $tenant = Tenant::create([
            'slug' => 'rd-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => '1:RD',
            'branding' => [
                'admin_ids' => [self::OWNER, self::FINANCE, self::SUPPORT],
                'admin_scopes' => [(string) self::FINANCE => ['finance'], (string) self::SUPPORT => ['tickets']],
            ],
        ]);
        foreach ([self::OWNER, self::FINANCE, self::SUPPORT] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => "A{$id}"]);
        }
        if ($channel) {
            NotificationChannels::put($tenant, 'orders', ['chat_id' => self::CHANNEL, 'title' => 'Orders']);
        }
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'Buyer']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'PHOTO', 'payload' => ['receipt_file_id' => 'PHOTO'],
        ]);

        return [$tenant->fresh(), $payment];
    }

    /** Run the delivery job against one fake bot, and return the chats it posted the receipt in. */
    private function deliver(Payment $payment, bool $channelFails = false, int $failures = 0): array
    {
        $this->fake = Nutgram::fake();
        // The first N sends are refused («chat not found»), the rest land.
        for ($i = 0; $i < max($failures, $channelFails ? 1 : 0); $i++) {
            $this->fake->willReceive(['description' => 'Bad Request: chat not found'], false);
        }
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        try {
            (new DeliverReceiptForReviewJob($payment->id))->handle();
        } catch (\RuntimeException) {
            // «reached no reviewer» — asserted by the caller through the empty list.
        }

        $chats = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            $body = FakeNutgram::getActualData($r['request']);
            if (isset($body['chat_id'])) {
                $chats[] = (int) $body['chat_id'];
            }
        }

        return $chats;
    }

    public function test_by_default_a_connected_channel_gets_it_and_nobody_else(): void
    {
        [, $payment] = $this->world();

        $this->assertSame([self::CHANNEL], $this->deliver($payment));
        $this->assertCount(1, $payment->fresh()->payload['review_copies']);
        $this->assertNotNull($payment->fresh()->receipt_delivered_at);
    }

    public function test_the_dm_fallback_reaches_only_admins_who_may_review(): void
    {
        [, $payment] = $this->world(channel: false);

        $chats = $this->deliver($payment);

        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE], $chats);
        $this->assertNotContains(self::SUPPORT, $chats, 'a support-only admin cannot approve, so is not sent one');
    }

    public function test_a_channel_that_refuses_the_post_falls_back_to_the_reviewers(): void
    {
        [, $payment] = $this->world();

        $chats = $this->deliver($payment, channelFails: true);

        $this->assertSame(self::CHANNEL, $chats[0]);
        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE], array_slice($chats, 1));
        $this->assertNotNull($payment->fresh()->receipt_delivered_at);
    }

    public function test_dm_only_skips_the_channel_and_both_uses_both(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'dm');
        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE], $this->deliver($payment));

        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'both');
        $this->assertEqualsCanonicalizing([self::CHANNEL, self::OWNER, self::FINANCE], $this->deliver($payment));
        $this->assertCount(3, $payment->fresh()->payload['review_copies']);
    }

    public function test_chosen_admins_only_and_never_one_who_cannot_review(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'chosen');
        ReceiptReview::toggleChosen($tenant, self::FINANCE);
        ReceiptReview::toggleChosen($tenant, self::SUPPORT);   // stored, but not a reviewer

        $this->assertSame([self::FINANCE], $this->deliver($payment));
    }

    public function test_chosen_admins_who_cannot_be_reached_fall_back_to_the_other_reviewers(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'chosen');
        ReceiptReview::toggleChosen($tenant, self::FINANCE);

        // The one chosen admin never started the bot (or blocked it): the DM is refused.
        $chats = $this->deliver($payment, channelFails: true);

        $this->assertSame(self::FINANCE, $chats[0]);
        $this->assertSame([self::OWNER], array_slice($chats, 1), 'the other reviewer hears of it, not nobody');
        $this->assertNotContains(self::SUPPORT, $chats);
        $this->assertNotContains(self::CHANNEL, $chats, '«chosen» is DMs only');
        $this->assertNotNull($payment->fresh()->receipt_delivered_at);
    }

    public function test_an_admin_with_no_scopes_recorded_still_approves_as_before(): void
    {
        Queue::fake();
        [$tenant, $payment] = $this->world();
        // A shop that never touched «🛡 ادمین‌ها» has no admin_scopes at all — every admin keeps
        // the approve button they had before the finance-scope rule.
        $branding = $tenant->branding;
        unset($branding['admin_scopes']);
        $tenant->update(['branding' => $branding]);

        $this->tap($tenant->fresh(), "approve:{$payment->id}", self::SUPPORT, self::SUPPORT, 55);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE, self::SUPPORT], ReceiptReview::reviewers($tenant->fresh()));
    }

    public function test_dm_only_with_every_dm_refused_falls_back_to_the_connected_channel(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'dm');

        $chats = $this->deliver($payment, failures: 2);

        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE], array_slice($chats, 0, 2));
        $this->assertSame([self::CHANNEL], array_slice($chats, 2), 'the shop\'s own orders channel, not a lost receipt');
        $this->assertNotNull($payment->fresh()->receipt_delivered_at);
    }

    public function test_dm_only_that_reaches_someone_never_posts_in_the_channel(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'dm');

        $this->assertNotContains(self::CHANNEL, $this->deliver($payment, failures: 1));
    }

    public function test_a_receipt_that_reached_nobody_after_its_retries_is_reported_and_told_to_ops(): void
    {
        [$tenant, $payment] = $this->world(channel: false);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        (new DeliverReceiptForReviewJob($payment->id))->failed(new \RuntimeException('reached no reviewer'));

        $sent = '';
        foreach ($this->fake->getRequestHistory() as $r) {
            $sent .= json_encode(FakeNutgram::getActualData($r['request']), JSON_UNESCAPED_UNICODE);
        }
        $this->assertStringContainsString('به هیچ ادمینی نرسید', $sent);
        $this->assertStringContainsString("#{$payment->id}", $sent);
    }

    public function test_when_nobody_holds_finance_every_admin_receives_and_may_approve_as_before(): void
    {
        Queue::fake();
        [$tenant, $payment] = $this->world(channel: false);
        // Every admin narrowed to other sections — the finance rule alone would lock the shop out.
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [
            (string) self::OWNER => ['settings'], (string) self::FINANCE => ['catalog'], (string) self::SUPPORT => ['tickets'],
        ]])]);

        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE, self::SUPPORT], $this->deliver($payment->fresh()));

        $this->tap($tenant->fresh(), "approve:{$payment->id}", self::SUPPORT, self::SUPPORT, 66);
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_the_unscoped_owner_approves_beside_a_scoped_finance_admin(): void
    {
        Queue::fake();
        [$tenant, $payment] = $this->world();

        $this->tap($tenant, "approve:{$payment->id}", self::OWNER, self::OWNER, 22);

        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_chosen_with_nobody_ticked_still_reaches_every_reviewer(): void
    {
        [$tenant, $payment] = $this->world();
        ReceiptReview::setMode($tenant, 'chosen');

        $this->assertEqualsCanonicalizing([self::OWNER, self::FINANCE], $this->deliver($payment));
    }

    // ── Several copies, one decision ────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from, int $chat, int $messageId): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => $messageId, 'date' => 1000,
                'chat' => ['id' => $chat, 'type' => $chat < 0 ? 'supergroup' : 'private'],
                'caption' => 'receipt', 'photo' => [['file_id' => 'PHOTO', 'file_unique_id' => 'U', 'width' => 1, 'height' => 1]],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    public function test_rejecting_from_one_copy_redraws_the_others_without_buttons(): void
    {
        [$tenant, $payment] = $this->world();
        $payment->update(['payload' => array_merge($payment->payload, ['review_copies' => [
            ['chat_id' => self::CHANNEL, 'message_id' => 11],
            ['chat_id' => self::OWNER, 'message_id' => 22],
            ['chat_id' => self::FINANCE, 'message_id' => 33],
        ]])]);

        $out = $this->tap($tenant, "prej:{$payment->id}:amount", self::FINANCE, self::FINANCE, 33);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertStringContainsString('"chat_id":-100777,"message_id":11', $out);
        $this->assertStringContainsString('"chat_id":9001,"message_id":22', $out);
        $this->assertSame(1, substr_count($out, '"message_id":33'), 'the tapped copy is edited once, in place');
        // The decision buttons go from every copy; only «👤 مشتری» stays (ReviewKeyboard::settled).
        $this->assertStringNotContainsString("approve:{$payment->id}", $out, 'the other copies lose their buttons');
        $this->assertStringNotContainsString("prejban:{$payment->id}", $out);
        $this->assertSame(3, substr_count($out, 'notice:auser:'.$payment->order->bot_user_id), 'every copy keeps «👤 مشتری»');
        $this->assertStringContainsString('رد شد توسط', $out);
    }

    public function test_a_second_copy_cannot_approve_what_the_first_rejected(): void
    {
        Queue::fake();
        [$tenant, $payment] = $this->world();

        $this->tap($tenant, "prej:{$payment->id}:amount", self::FINANCE, self::FINANCE, 33);
        $out = $this->tap($tenant, "approve:{$payment->id}", self::OWNER, self::OWNER, 22);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertStringContainsString('قبلاً بررسی شده', $out);
    }

    public function test_an_admin_without_the_finance_scope_cannot_approve(): void
    {
        Queue::fake();
        [$tenant, $payment] = $this->world();

        $this->tap($tenant, "approve:{$payment->id}", self::SUPPORT, self::SUPPORT, 44);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    // ── The setting screen ──────────────────────────────────────────────

    public function test_the_orders_stream_links_the_setting_and_the_choice_is_stored_per_shop(): void
    {
        [$tenant] = $this->world();
        [$other] = $this->world();

        $this->assertStringContainsString('ncrcpt', $this->tap($tenant, 'ncstream:orders', self::OWNER, self::OWNER, 1));

        $this->tap($tenant, 'ncrcptmode:chosen', self::OWNER, self::OWNER, 1);
        $screen = $this->tap($tenant->fresh(), 'ncrcpt', self::OWNER, self::OWNER, 1);
        $this->assertStringContainsString('ncrcptadm:9002', $screen);
        $this->assertStringNotContainsString('ncrcptadm:9003', $screen, 'a non-finance admin is not offered');

        $this->tap($tenant->fresh(), 'ncrcptadm:9002', self::OWNER, self::OWNER, 1);
        $this->tap($tenant->fresh(), 'ncrcptadm:9003', self::OWNER, self::OWNER, 1);   // refused

        $this->assertSame('chosen', ReceiptReview::mode($tenant->fresh()));
        $this->assertSame([self::FINANCE], ReceiptReview::chosen($tenant->fresh()));
        $this->assertSame('channel', ReceiptReview::mode($other->fresh()));
    }
}
