<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Who may press what on the free-trial settings and the receipt review buttons.
 *
 * Each test is played as the role that would exploit the hole: a reseller in their own sub-bot, a
 * customer sending a second photo, a reviewer holding a crafted callback.
 */
class ReviewAndResellerAccessTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 8100;

    private const RESELLER = 8200;

    private const CUSTOMER = 7001;

    private const REVIEWER = 9001;

    // ── «🎁 تست رایگان» is the parent's, not a reseller's ───────────────────────────────────

    /**
     * A reseller is a full admin of their own sub-bot, and every trial button checked only that. The
     * screen edits the PARENT's panels and resets trial history across the whole family.
     */
    public function test_a_reseller_cannot_touch_the_parents_trial_settings_or_reset_the_family(): void
    {
        [$parent, $sub, $panel] = $this->family();
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 5550, 'first_name' => 'C',
            'meta' => ['trials' => [['panel_id' => $panel->id, 'at' => now()->toIso8601String()]], 'trial_used' => true]]);
        $parentBefore = $parent->fresh()->branding;
        $subBefore = $sub->fresh()->branding;

        foreach (['admin:trial', "attpgb:{$panel->id}:500", "attpdur:{$panel->id}:3650:0", "attpt:{$panel->id}", "attpanel:{$panel->id}",
            'attpanelall', 'atgb:50', 'attdur:30:0', 'attmax:0', 'attwindow:0', 'attlocmode:first', 'admin:trialresetok',
            // The same switch from the panel's own card, «تست از این پنل».
            "paneltrial:{$panel->id}"] as $data) {
            $out = $this->tap($sub, $data, self::RESELLER);
            $this->assertDoesNotMatchRegularExpression('/attvol|attpgbcustom|attpanelall|attlocmode:|attmax:|ریست شد/u', $out, $data);
        }

        // Typed steps already armed land nowhere either.
        $this->arm($sub, self::RESELLER, "atpq:gb:{$panel->id}");
        $this->type($sub, self::RESELLER, '999');
        $this->arm($sub, self::RESELLER, 'trialgb');
        $this->type($sub, self::RESELLER, '99');

        $this->assertNull($panel->fresh()->meta, 'the parent\'s server keeps its trial allowance');
        $this->assertSame($parentBefore, $parent->fresh()->branding);
        $this->assertSame($subBefore, $sub->fresh()->branding);
        $this->assertNotEmpty($customer->fresh()->meta['trials'] ?? [], 'nobody\'s trial history was wiped');
    }

    /** The owner still edits it — within the caps the typed path already applied. */
    public function test_the_owner_still_sets_a_servers_trial_duration_within_the_caps(): void
    {
        [$parent, , $panel] = $this->family();

        $this->tap($parent, "attpdur:{$panel->id}:999999:999", self::OWNER);

        $this->assertSame(['days' => 3650, 'hours' => 23], $panel->fresh()->meta['trial'] ?? null);
    }

    // ── a second receipt photo ───────────────────────────────────────────────────────────────

    /**
     * The customer's second photo replaced the first on the payment, and they were told «رسید
     * دریافت شد» — but the delivery job saw the first one's delivered stamp and sent nothing.
     */
    public function test_a_second_receipt_photo_reaches_the_reviewers(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $payment = $this->cardPayment($tenant, $user);
        $user->update(['meta' => ['awaiting_payment' => $payment->id]]);

        $this->sendPhoto($tenant, 'PHOTO-1', 'u1');
        $this->deliverLatest();
        $this->assertNotNull($payment->fresh()->receipt_delivered_at, 'the first one was delivered');

        $this->sendPhoto($tenant, 'PHOTO-2', 'u2');
        $sent = $this->deliverLatest();

        $this->assertSame('PHOTO-2', $payment->fresh()->receipt_path);
        $this->assertContains(['chat_id' => self::REVIEWER, 'photo' => 'PHOTO-2'], $sent, 'the reviewer never saw the second photo');
    }

    // ── the ✅ / ❌ buttons ──────────────────────────────────────────────────────────────────

    /** A crafted «approve:» for an online-gateway payment — pending, no receipt — confirms nothing. */
    public function test_the_approve_button_does_not_confirm_a_pending_gateway_payment(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $gateway = $this->cardPayment($tenant, $user);
        $gateway->update(['rail' => 'gateway', 'external_ref' => 'A-1']);

        $out = $this->tap($tenant, "approve:{$gateway->id}", self::REVIEWER);
        $this->tap($tenant, "prej:{$gateway->id}:amount", self::REVIEWER);

        $this->assertStringContainsString('نامعتبر یا قبلاً بررسی شده', $out);
        $this->assertSame('pending', $gateway->fresh()->status, 'neither approved nor rejected');
        $this->assertSame('pending', $gateway->order->fresh()->status);
    }

    // ── world ────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: Tenant, 1: Tenant, 2: Panel} */
    private function family(): array
    {
        $parent = Tenant::create([
            'slug' => 'trparent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TRP', 'bot_username' => 'trpbot',
            'branding' => ['name' => 'Parent', 'admin_ids' => [self::OWNER], 'trial' => ['gb' => 1, 'days' => 1]],
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $sub = Tenant::create([
            'slug' => 'trsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '2:TRS', 'bot_username' => 'trsbot',
            'branding' => ['name' => 'نمایندگی', 'admin_ids' => [self::RESELLER]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res']);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'SRV', 'base_url' => 'http://srv.test',
            'username' => 'u', 'password' => 'p', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$parent, $sub, $panel];
    }

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'rvshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '3:RVS', 'bot_username' => 'rvsbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::REVIEWER]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);
    }

    private function cardPayment(Tenant $tenant, BotUser $user): Payment
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 160000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 160000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
    }

    /**
     * Run the newest queued delivery against a fake review bot.
     *
     * @return list<array{chat_id: int, photo: string}> the photos it posted
     */
    private function deliverLatest(): array
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        try {
            Queue::pushed(DeliverReceiptForReviewJob::class)->last()->handle();
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $sent = [];
        foreach ($fake->getRequestHistory() as $r) {
            $body = FakeNutgram::getActualData($r['request']);
            if (isset($body['photo'])) {
                $sent[] = ['chat_id' => (int) $body['chat_id'], 'photo' => (string) $body['photo']];
            }
        }

        return $sent;
    }

    private function arm(Tenant $tenant, int $telegramId, string $awaiting): void
    {
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->first();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting])]);
    }

    private function tap(Tenant $tenant, string $data, int $from): string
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

    private function type(Tenant $tenant, int $from, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function sendPhoto(Tenant $tenant, string $fileId, string $uniqueId): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'photo' => [['file_id' => $fileId, 'file_unique_id' => $uniqueId, 'width' => 1024, 'height' => 512]],
        ]]);
    }

    /** One update through the whole pipeline, preflight middleware included (see ReceiptIntakeTest). */
    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
