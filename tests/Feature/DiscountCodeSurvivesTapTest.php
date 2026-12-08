<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Support\NoticeAction;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Symfony\Component\Finder\Finder;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A discount code the bot hands a customer must survive the customer tapping a button beside it.
 *
 * Reported as «کد محو میشه و میره داخل منوها». Every screen in this bot is drawn with
 * editMessageText — a tap replaces the message it was on — and a code the bot minted for a customer
 * lived ONLY in the text of the message that carried it. So the button that message most wanted
 * tapped («🛒 ادامهٔ خرید», «✅ ادامه پرداخت», «🔙 بازگشت») redrew the menu over the code on the way
 * to the checkout it was for. The customer did the one thing asked of them and lost the discount.
 *
 * The mechanism to prevent this already existed — NoticeAction, built for the same symptom on admin
 * alerts («پیام ورود کاربر جدید تبدیل به منو ربات میشه») — and one offer already used it. The
 * other places that send a code did not.
 *
 * Fixing every call site is not the fix; the next one is. So the first test here scans every file that
 * MINTS a code and fails on a navigating button that is not routed through NoticeAction. A new offer
 * written tomorrow cannot quietly reintroduce this.
 */
class DiscountCodeSurvivesTapTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 4401;

    private Nutgram $fakeBot;

    /**
     * Callbacks that may sit RAW on a code-carrying message, because they never redraw it.
     *
     * Adding to this list is a claim about what a handler does — make it only after reading the
     * handler.
     */
    private const DOES_NOT_REDRAW = ['noop', 'abstop:'];  // «abstop:» only toasts (AbandonedCartScreen::stopReminders)

    /**
     * A raw navigating button that is safe because no code is on screen when it is drawn.
     *
     * The lottery's «بازگشت» is raw only on the branch where nothing was won as a code — a wallet
     * credit or a blank — and a NoticeAction button on the branch where one was. The behavioural test
     * below holds the code branch; this entry only stops the scan flagging the other. «🎰 بچرخان!»
     * sits only on the odds screen BEFORE the spin, where no code exists yet.
     */
    private const SAFE_BY_BRANCH = [
        'app/Bot/Screens/LotteryScreen.php' => ['menu:main', 'lotteryspin'],
        // The win-back code goes to the CUSTOMER's private chat with only a URL button; these sit on
        // the admins' leave alert, which never holds a code.
        'app/Bot/Screens/ChannelLeaveScreen.php' => ['chlback:{$customer->id}:0:{$key}', 'chlback:{$customer->id}:{$offer}:{$key}'],
    ];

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

    // ── the guard ───────────────────────────────────────────────────────

    public function test_no_code_sending_message_carries_a_button_that_would_erase_the_code(): void
    {
        $offenders = [];

        $files = (new Finder)->files()->in(base_path('app'))->name('*.php')->contains('OfferCode::issue');

        foreach ($files as $file) {
            $relative = 'app/'.str_replace('\\', '/', $file->getRelativePathname());

            foreach (preg_split('/\R/u', $file->getContents()) as $n => $line) {
                // Routed through the wrapper: opens beside the message, never over it.
                if (str_contains($line, 'NoticeAction::button')) {
                    continue;
                }
                if (! preg_match("/callback_data:\s*['\"]([^'\"]+)['\"]/", $line, $m)) {
                    continue;
                }

                $callback = $m[1];
                if ($this->doesNotRedraw($callback)) {
                    continue;
                }
                if (in_array($callback, self::SAFE_BY_BRANCH[$relative] ?? [], true)) {
                    continue;
                }

                $offenders[] = "{$relative}:".($n + 1)."  callback_data: '{$callback}'";
            }
        }

        $this->assertSame([], $offenders,
            "A file that mints a discount code has a button that redraws the message the code is on.\n"
            ."Use NoticeAction::button() so it opens beside it, or — only after reading its handler —\n"
            ."add it to DOES_NOT_REDRAW:\n  ".implode("\n  ", $offenders));
    }

    public function test_the_guard_can_see_the_bug_it_exists_to_catch(): void
    {
        // A guard that passes on everything proves nothing. This is the exact line that shipped.
        $line = "\$kb->addRow(InlineKeyboardButton::make('🛒 ادامهٔ خرید', callback_data: 'menu:buy'));";

        $this->assertMatchesRegularExpression("/callback_data:\s*['\"]([^'\"]+)['\"]/", $line);
        $this->assertFalse($this->doesNotRedraw('menu:buy'), 'navigation redraws the message');
        $this->assertTrue($this->doesNotRedraw('noop'), 'a toast-only handler does not');
    }

    // ── the senders, as they actually send ──────────────────────────────

    public function test_a_won_lottery_code_survives_going_back(): void
    {
        // «هنگام خرید، "کد تخفیف دارم" را بزنید» — and the only way to go and buy was «بازگشت».
        $tenant = $this->shop(['lottery' => [
            'enabled' => true, 'cooldown_hours' => 24,
            'prizes' => [['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 7]],
        ]]);

        $out = $this->tap($tenant, 'lotteryspin');

        $this->assertStringContainsString(DiscountCode::where('tenant_id', $tenant->id)->value('code'), $out);
        $this->assertStringContainsString(NoticeAction::PREFIX.'menu:main', $out);
    }

    // ── the contract all of the above exist to protect ──────────────────

    public function test_tapping_a_notice_button_never_edits_the_message_it_sits_on(): void
    {
        // The user-facing promise, stated directly: whatever the button opens, the message holding
        // the code is left exactly as it was. The screen lands on a fresh anchor instead.
        $tenant = $this->shop();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        // The anchor SyntheticTap posts, with an id of its own, then room for the screen it draws.
        $bot->willReceive([
            'message_id' => 555, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'], 'text' => '⏳ …',
        ]);
        foreach (range(1, 8) as $ignored) {
            $bot->willReceive(true);
        }

        $this->dispatch($bot, NoticeAction::PREFIX.'menu:buy', messageId: 1);

        foreach ($bot->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            if (str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessage')) {
                $this->assertNotSame(1, (int) ($body['message_id'] ?? 0),
                    'the message the code was on must never be redrawn');
            }
        }
        $this->assertTrue(true);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function doesNotRedraw(string $callback): bool
    {
        foreach (self::DOES_NOT_REDRAW as $safe) {
            if ($callback === $safe || (str_ends_with($safe, ':') && str_starts_with($callback, $safe))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $branding */
    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'dcs-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:TEST', 'bot_username' => 'dcsbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [999]], $branding),
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** Everything the sweeps sent through the faked TelegramSender. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            $out .= TelegramRequests::raw($r['request'] ?? null)."\n";
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $this->dispatch($bot, $data, messageId: 1);

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= TelegramRequests::raw($r['request'] ?? null)."\n";
        }

        return $out;
    }

    private function dispatch(Nutgram $bot, string $data, int $messageId): void
    {
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => $messageId, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));
    }
}
