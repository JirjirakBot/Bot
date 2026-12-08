<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\CopyButton;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Anything a person has to transcribe gets a one-tap copy button.
 *
 * A 16-digit card number typed by hand is a failed payment; a discount code typed by hand is an
 * unused discount. These assert the affordance is actually attached, not just that the value
 * appears somewhere in the text.
 */
class CopyableValuesTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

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
        parent::tearDown();
    }

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:TEST', 'bot_username' => 'testbot',
            'branding' => ['admin_ids' => [999]],
        ], $attrs));
    }

    private function tap(Tenant $tenant, string $data, int $telegramId): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'U'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $telegramId, 'type' => 'private'],
                    'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'U'],
                ],
            ],
        ], Update::class));

        return $bot;
    }

    private function bodies(Nutgram ...$bots): string
    {
        $out = '';
        foreach ([...$bots, $this->fakeBot] as $bot) {
            foreach ($bot->getRequestHistory() as $r) {
                $out .= TelegramRequests::raw($r['request'] ?? null);
            }
        }

        return $out;
    }

    // ── the helper's own contract ────────────────────────────────────────

    public function test_it_builds_a_copy_button_for_a_short_value(): void
    {
        $btn = CopyButton::code('SAVE20');

        $this->assertNotNull($btn);
        $this->assertSame('SAVE20', $btn->copy_text->text);
    }

    public function test_it_declines_empty_values(): void
    {
        $this->assertNull(CopyButton::code(null));
        $this->assertNull(CopyButton::code(''));
        $this->assertNull(CopyButton::code('   '));
    }

    /**
     * Telegram caps copy_text at 256 characters. A long subscription URI must yield no button
     * rather than a message the API rejects — those already ship inside a <code> block.
     */
    public function test_it_declines_values_telegram_cannot_carry(): void
    {
        $this->assertNotNull(CopyButton::for('x', str_repeat('a', 256)));
        $this->assertNull(CopyButton::for('x', str_repeat('a', 257)));
    }

    /** addTo() must be a no-op for a null button, so call sites need no branching. */
    public function test_adding_a_null_button_leaves_the_keyboard_untouched(): void
    {
        $kb = InlineKeyboardMarkup::make();
        CopyButton::addTo($kb, CopyButton::code(null));

        // Read through the helper: Nutgram leaves inline_keyboard uninitialised until the first
        // addRow(), so touching it directly on an untouched markup throws.
        $this->assertTrue(CopyButton::isEmpty($kb));

        CopyButton::addTo($kb, CopyButton::code('REAL'));
        $this->assertFalse(CopyButton::isEmpty($kb));
    }

    // ── the sites that matter ────────────────────────────────────────────

    /** The card number is the single most-mistyped value in the whole flow. */
    public function test_the_card_payment_screen_offers_the_number_for_copying(): void
    {
        $tenant = $this->tenant([
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 777]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);

        $body = $this->bodies($this->tap($tenant, "pay:{$order->id}:card", 777));

        $this->assertStringContainsString('copy_text', $body, 'a copy button was attached');
        $this->assertStringContainsString('6037991234567893', $body);
        $this->assertSame('card', Payment::where('order_id', $order->id)->value('rail'));
    }

    /** An admin who just made a code has to hand it out — copying beats re-typing. */
    public function test_the_admin_discount_detail_offers_the_code_for_copying(): void
    {
        $tenant = $this->tenant();
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'NOWRUZ40', 'type' => 'percent',
            'value' => 40, 'is_active' => true,
        ]);

        $body = $this->bodies($this->tap($tenant, "disc:{$code->id}", 999));

        $this->assertStringContainsString('copy_text', $body);
        $this->assertStringContainsString('NOWRUZ40', $body);
    }

    /** Sharing the invite link is the whole point of the invite screen. */
    public function test_the_invite_screen_offers_the_referral_link_for_copying(): void
    {
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555]);

        $body = $this->bodies($this->tap($tenant, 'menu:invite', 555));

        $this->assertStringContainsString('copy_text', $body);
        $this->assertStringContainsString('start=555', $body);
    }

    /** A shop with no bot username has no link to copy — and must not offer a broken one. */
    public function test_the_invite_screen_omits_the_button_without_a_bot_username(): void
    {
        $tenant = $this->tenant(['bot_username' => null]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 556]);

        $body = $this->bodies($this->tap($tenant, 'menu:invite', 556));

        $this->assertStringNotContainsString('copy_text', $body);
    }

    /** Provisioning failure: the tracking number is what the admin pastes into a reply. */
    public function test_a_failed_provision_offers_the_tracking_number_for_copying(): void
    {
        $tenant = $this->tenant();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1313]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'failed', 'amount' => 100000, 'currency' => 'IRT',
        ]);

        (new ProvisionAccountJob($order->id))->failed(new \RuntimeException('panel down'));

        $body = $this->bodies();
        $this->assertStringContainsString('copy_text', $body);
        $this->assertStringContainsString($order->fresh()->tracking_number, $body);
        unset($panel);
    }
}
