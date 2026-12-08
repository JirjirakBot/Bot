<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\ReceiptReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Two pieces of state that later writers used to erase:
 *
 *  · a receipt's payload, re-written by every delivered review copy — merged now on the locked row,
 *    so a decision (or anything else) written meanwhile survives;
 *  · the gate's resume, re-written by every stop — kept now when the later stop is vaguer, so a gift
 *    link is not replaced by «the main menu» the customer tapped next.
 */
class ReviewPayloadAndGateResumeTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 5551;

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SHOP', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [900]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function rules(): array
    {
        return ['rules' => ['enabled' => true, 'text' => 'قانون ۱', 'version' => 1, 'reaccept' => true]];
    }

    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function start(Tenant $tenant, string $payload = ''): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => trim('/start '.$payload),
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    // ── ReceiptReview::record ─────────────────────────────────────────────

    public function test_recording_a_copy_keeps_what_another_writer_put_on_the_payload(): void
    {
        $tenant = $this->shop();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT']);
        $payment = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => ['receipt_file_id' => 'PHOTO']]);

        // The fan-out holds this instance while a reviewer's decision lands on the row.
        $held = Payment::find($payment->id);
        Payment::whereKey($payment->id)->update(['payload' => json_encode(['receipt_file_id' => 'PHOTO', 'reviewed_by' => 900])]);

        ReceiptReview::record($held, -1001, 11);
        ReceiptReview::record($held, 900, 12);

        $payload = $payment->fresh()->payload;
        $this->assertSame(900, $payload['reviewed_by'], 'the decision written meanwhile survives');
        $this->assertSame('PHOTO', $payload['receipt_file_id']);
        $this->assertSame([['chat_id' => -1001, 'message_id' => 11], ['chat_id' => 900, 'message_id' => 12]], $payload['review_copies']);
        $this->assertSame($payload, $held->payload, 'the caller\'s instance reads what was written');
        $this->assertFalse($held->isDirty('payload'), 'and would not write a stale copy back on its next save');
    }

    public function test_the_copies_are_capped_and_a_missing_message_is_not_recorded(): void
    {
        $tenant = $this->shop();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT']);
        $payment = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 1000, 'currency' => 'IRT', 'status' => 'pending']);

        ReceiptReview::record($payment, 900, null);
        $this->assertNull($payment->fresh()->payload);

        foreach (range(1, 35) as $i) {
            ReceiptReview::record($payment, 900, $i);
        }
        $copies = $payment->fresh()->payload['review_copies'];
        $this->assertCount(30, $copies);
        $this->assertSame(35, end($copies)['message_id'], 'the newest are kept');
    }

    // ── gate_resume ───────────────────────────────────────────────────────

    public function test_a_deep_link_is_not_replaced_by_the_menu_tapped_after_it(): void
    {
        $tenant = $this->shop($this->rules());

        $this->start($tenant, 'giftsvc_ABC');
        $this->assertSame(['stage' => 'start', 'start' => 'giftsvc_ABC'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);

        $this->tap($tenant, 'menu:main');
        $this->start($tenant);
        $this->tap($tenant, 'menu:wallet');
        $this->assertSame(['stage' => 'start', 'start' => 'giftsvc_ABC'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY], 'vaguer stops keep the link');

        // A purchase's stop is stricter: the link is kept, the stage the gate now asks is taken.
        $this->tap($tenant, 'menu:buy');
        $this->assertSame(['stage' => 'buy', 'start' => 'giftsvc_ABC'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);

        // A newer deep link is at least as specific: the most recent one wins.
        $this->start($tenant, 'giftsvc_XYZ');
        $this->assertSame(['stage' => 'start', 'start' => 'giftsvc_XYZ'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);

        // Accepting consumes it, with its timestamp.
        $this->tap($tenant, 'gateok:1');
        $meta = $this->customer($tenant)->meta;
        $this->assertArrayNotHasKey(OnboardingGate::RESUME_KEY, $meta);
        $this->assertArrayNotHasKey(OnboardingGate::RESUME_AT_KEY, $meta);
    }

    public function test_a_specific_screen_outranks_the_menu_and_equals_replace_each_other(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        OnboardingGate::remember($user, OnboardingGate::START, ['tap' => 'menu:wallet']);
        OnboardingGate::remember($user, OnboardingGate::START, ['tap' => 'menu:main']);
        OnboardingGate::remember($user, OnboardingGate::START, ['start' => '']);
        $this->assertSame(['stage' => 'start', 'tap' => 'menu:wallet'], $user->fresh()->meta[OnboardingGate::RESUME_KEY]);

        OnboardingGate::remember($user, OnboardingGate::START, ['tap' => 'menu:invite']);
        $this->assertSame(['stage' => 'start', 'tap' => 'menu:invite'], $user->fresh()->meta[OnboardingGate::RESUME_KEY]);
    }

    public function test_a_kept_journey_expires_and_a_legacy_one_is_replaced_as_before(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        OnboardingGate::remember($user, OnboardingGate::START, ['start' => 'giftsvc_OLD']);
        $this->travel(OnboardingGate::RESUME_TTL + 60)->seconds();
        OnboardingGate::remember($user->fresh(), OnboardingGate::START, ['tap' => 'menu:main']);
        $this->assertSame(['stage' => 'start', 'tap' => 'menu:main'], $user->fresh()->meta[OnboardingGate::RESUME_KEY], 'a day-old link no longer outranks today');

        // Written by the previous release: no timestamp beside it.
        $user->forceFill(['meta' => [OnboardingGate::RESUME_KEY => ['stage' => 'start', 'start' => 'giftsvc_LEGACY']]])->save();
        OnboardingGate::remember($user->fresh(), OnboardingGate::START, ['tap' => 'menu:main']);
        $this->assertSame(['stage' => 'start', 'tap' => 'menu:main'], $user->fresh()->meta[OnboardingGate::RESUME_KEY]);
    }
}
