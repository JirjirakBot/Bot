<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramAnswers;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🤖 ربات‌های من» for the reseller (➕ token, card, 🔑, ✏️ brand, ⏸, 🗑 with confirm)
 * and «🤖 ربات‌های نماینده» for the owner (⛔/✅ with confirm, 🔢 cap), with the full twenty bots.
 */
class WalkthroughResellerBotsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7601;

    private const RESELLER = 7602;

    private Tenant $parent;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parent = Tenant::create([
            'slug' => 'walkres', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'locale' => 'fa',
            'bot_token' => 'parent-token', 'bot_username' => 'acme_bot', 'status' => 'active',
            'webhook_secret' => 'parent-secret', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara <b>&', 'role' => 'reseller']);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->parent->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 100000, 'max_bots' => 20,
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        parent::tearDown();
    }

    private function me(): BotUser
    {
        return BotUser::where('tenant_id', $this->parent->id)->where('telegram_id', self::RESELLER)->first();
    }

    /** Send a token at the armed step with getMe() answering as $username. */
    private function sendToken(string $token, string $username): void
    {
        BotFactory::fakeUsing(function () use ($username) {
            $bot = Nutgram::fake();
            $bot->willReceive(TelegramAnswers::getMe(['id' => crc32($username), 'is_bot' => true, 'first_name' => 'Child', 'username' => $username]));

            return $bot;
        });
        $this->say($this->parent, $token, self::RESELLER);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    private function addBot(int $i): Tenant
    {
        $this->tap($this->parent, 'resbotnew', self::RESELLER);
        $this->sendToken("{$i}00000:AAH".str_repeat('x', 30), 'child_bot_'.$i.'_'.str_repeat('z', 10));

        return Tenant::where('bot_username', 'child_bot_'.$i.'_'.str_repeat('z', 10))->sole();
    }

    public function test_the_resellers_bot_screens_end_to_end(): void
    {
        $me = $this->me();
        $this->tap($this->parent, 'reseller:menu', self::RESELLER);
        $this->assertButton('resbots');
        $this->tap($this->parent, 'resbots', self::RESELLER);
        $this->assertButton('resbotnew', 'the list has its ➕');

        // ➕ → cancel → back on the list.
        $this->tap($this->parent, 'resbotnew', self::RESELLER);
        $this->assertArmed($me, 'resbotadd');
        $this->cancelWizard($this->parent, self::RESELLER);
        $this->assertNoWizard($me);
        $this->assertButton('resbotnew');

        // A garbage token is asked again, no raw error reaches the reseller.
        $this->tap($this->parent, 'resbotnew', self::RESELLER);
        // Telegram answers getMe() for a token that is not one with 401 — an exception here.
        BotFactory::fakeUsing(fn () => throw new \RuntimeException('Unauthorized'));
        foreach (['', 'hello', '<b>&', '🙂'] as $bad) {
            $this->say($this->parent, $bad, self::RESELLER);
            $this->assertArmed($me, 'resbotadd', "«{$bad}» accepted as a token");
        }
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->cancelWizard($this->parent, self::RESELLER);

        $bot = $this->addBot(1);
        $this->assertNoWizard($me);

        // The card and each of its controls.
        $this->tap($this->parent, "resbot:{$bot->id}", self::RESELLER);
        foreach (["resbottok:{$bot->id}", "resbotbrand:{$bot->id}", "resbotpause:{$bot->id}", "resbotdelask:{$bot->id}", 'resbots'] as $cb) {
            $this->assertButton($cb);
        }

        $this->tap($this->parent, "resbotbrand:{$bot->id}", self::RESELLER);
        $this->assertArmed($me, "resbotbrand:{$bot->id}");
        $this->cancelWizard($this->parent, self::RESELLER);
        $this->assertNoWizard($me);
        $this->assertButton("resbotbrand:{$bot->id}", 'cancel on the brand step returns to the bot card');
        $this->tap($this->parent, "resbotbrand:{$bot->id}", self::RESELLER);
        $this->say($this->parent, '   ', self::RESELLER);
        $this->assertArmed($me, "resbotbrand:{$bot->id}");
        $this->say($this->parent, str_repeat('فروشگاه <b>& ', 20), self::RESELLER);
        $this->assertNoWizard($me);
        $this->assertLessThanOrEqual(60, mb_strlen($bot->fresh()->name));

        $this->tap($this->parent, "resbottok:{$bot->id}", self::RESELLER);
        $this->assertArmed($me, "resbottoken:{$bot->id}");
        $this->cancelWizard($this->parent, self::RESELLER);
        $this->assertButton("resbottok:{$bot->id}", 'cancel on the token step returns to the bot card');

        // ⏸ twice is pause then resume.
        $this->tap($this->parent, "resbotpause:{$bot->id}", self::RESELLER);
        $this->assertTrue($bot->fresh()->isResellerPaused());
        $this->tap($this->parent, "resbotpause:{$bot->id}", self::RESELLER);
        $this->assertFalse($bot->fresh()->isResellerPaused());

        // 🗑 asks; confirm removes; double-tap and stale buttons of the removed bot are harmless.
        $this->tap($this->parent, "resbotdelask:{$bot->id}", self::RESELLER);
        $this->assertButton("resbotdelok:{$bot->id}");
        $this->assertFalse($bot->fresh()->isRemoved());
        $this->tap($this->parent, "resbotdelok:{$bot->id}", self::RESELLER);
        $this->assertTrue($bot->fresh()->isRemoved());
        foreach (["resbotdelok:{$bot->id}", "resbot:{$bot->id}", "resbotpause:{$bot->id}", "resbotbrand:{$bot->id}"] as $stale) {
            $this->tap($this->parent, $stale, self::RESELLER);
        }
        $this->assertArmed($me, null);
    }

    public function test_twenty_bots_render_for_both_sides_and_the_owner_disables_one(): void
    {
        $bots = [];
        for ($i = 1; $i <= 20; $i++) {
            $bots[] = $this->addBot($i);
        }
        $this->assertCount(20, $this->reseller->fresh()->liveBots()->get());

        $this->tap($this->parent, 'resbots', self::RESELLER);
        $this->assertNotContains('resbotnew', array_filter([$this->alerts()]));
        $this->tap($this->parent, 'resbotnew', self::RESELLER);
        $this->assertNotSame('', $this->alerts(), 'the cap is said when the ➕ is pressed at the limit');
        $this->assertArmed($this->me(), null);

        // Owner side.
        $owner = BotUser::where('tenant_id', $this->parent->id)->where('telegram_id', self::OWNER)->first();
        $this->tap($this->parent, "adminres:{$this->reseller->id}", self::OWNER);
        $this->assertButton("aresbots:{$this->reseller->id}");
        $this->tap($this->parent, "aresbots:{$this->reseller->id}", self::OWNER);
        $target = $bots[4];
        $this->assertButton("aresbotoff:{$target->id}");
        $this->tap($this->parent, "aresbotoff:{$target->id}", self::OWNER);
        $this->assertButton("aresbotoffok:{$target->id}", 'disabling asks first');
        $this->assertFalse($target->fresh()->isAdminDisabled());
        $this->tap($this->parent, "aresbotoffok:{$target->id}", self::OWNER);
        $this->assertTrue($target->fresh()->isAdminDisabled());
        $this->tap($this->parent, "aresbotoffok:{$target->id}", self::OWNER); // double tap
        $this->tap($this->parent, "aresboton:{$target->id}", self::OWNER);
        $this->assertFalse($target->fresh()->isAdminDisabled());

        // 🔢 cap: cancel, bad input, a fraction or a minus is not a number of bots.
        $this->tap($this->parent, "aresmaxbots:{$this->reseller->id}", self::OWNER);
        $this->cancelWizard($this->parent, self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton("aresbots:{$this->reseller->id}", 'cancel returns to the reseller card');
        $this->tap($this->parent, "aresmaxbots:{$this->reseller->id}", self::OWNER);
        foreach (['', 'دو', '🙂', '2.5', '-3'] as $bad) {
            $this->say($this->parent, $bad, self::OWNER);
            $this->assertSame(20, (int) $this->reseller->fresh()->max_bots, "«{$bad}» changed the cap");
            $this->assertArmed($owner, "aresfield:maxbots:{$this->reseller->id}", "«{$bad}» ended the step");
        }
        $this->cancelWizard($this->parent, self::OWNER);

        // A reseller pressing the owner's buttons.
        $this->tap($this->parent, "aresbotoffok:{$target->id}", self::RESELLER);
        $this->assertFalse($target->fresh()->isAdminDisabled());
    }
}
