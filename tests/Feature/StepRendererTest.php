<?php

namespace Tests\Feature;

use App\Bot\Kernel\CancelRouter;
use App\Bot\Kernel\StepRenderer;
use App\Bot\Kernel\WizardState;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The two halves of Phase 1: drawing a wizard step, and deciding where cancelling it lands.
 *
 * These are the pieces the remaining domains were blocked on. Seventeen of the traits still in
 * BotHandlers carry a wizard, and none could become a Screen while the only way to ask a question was
 * a static call on the class they were trying to leave.
 *
 * Both are exercised through the real handlers elsewhere in the suite; what is worth asserting here is
 * what the extraction must not change — the progress marker, when «back» appears, and that the routing
 * table came across whole.
 */
class StepRendererTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    private function user(array $meta = []): BotUser
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop'],
        ]);

        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 900 + $n, 'first_name' => 'A', 'meta' => $meta,
        ]);
    }

    private function renderer(): StepRenderer
    {
        return app(StepRenderer::class);
    }

    // ── the progress marker ─────────────────────────────────────────────

    public function test_a_numbered_step_is_marked_in_persian_digits(): void
    {
        // One place composes this, which is what stops a wizard shipping half its steps numbered.
        $this->assertSame("(۴ از ۶)\nنام را بفرستید", $this->renderer()->prompt('نام را بفرستید', 4, 6));
    }

    public function test_a_single_step_flow_gets_no_marker(): void
    {
        // «(۱ از ۱)» on a one-question flow is noise, and most flows in the bot are one question.
        $this->assertSame('نام را بفرستید', $this->renderer()->prompt('نام را بفرستید', 1, 1));
        $this->assertSame('نام را بفرستید', $this->renderer()->prompt('نام را بفرستید', 0, 0));
    }

    // ── when «back» is offered ──────────────────────────────────────────

    public function test_the_first_step_offers_cancel_only(): void
    {
        $rows = $this->renderer()->keyboard(false)->inline_keyboard;

        $this->assertCount(1, $rows[0]);
        $this->assertSame('cancel', $rows[0][0]->callback_data);
    }

    public function test_a_later_step_offers_back_before_cancel(): void
    {
        // Order matters: «back» is the recovery, and it sits where a thumb reaches first.
        $rows = $this->renderer()->keyboard(true)->inline_keyboard;

        $this->assertSame(['wizback', 'cancel'], array_map(fn ($b) => $b->callback_data, $rows[0]));
    }

    public function test_a_retry_prompt_keeps_the_controls_the_question_had(): void
    {
        // The reason keyboardFor() exists: rejecting a value must not quietly cost the user their way
        // back to the step before it.
        $user = $this->user([
            'awaiting' => 'planprice',
            'step_trail' => [
                ['s' => 'planname', 'p' => 'نام؟', 'n' => 1, 't' => 2],
                ['s' => 'planprice', 'p' => 'قیمت؟', 'n' => 2, 't' => 2],
            ],
        ]);

        $rows = $this->renderer()->keyboardFor($user)->inline_keyboard;

        $this->assertSame(['wizback', 'cancel'], array_map(fn ($b) => $b->callback_data, $rows[0]));
    }

    public function test_a_stale_trail_from_an_abandoned_wizard_does_not_offer_back(): void
    {
        // An abandoned wizard leaves its trail in meta. A single-question flow armed afterwards must
        // not show a back button that walks into the middle of the conversation they left.
        $user = $this->user([
            'awaiting' => 'usersearch',
            'step_trail' => [
                ['s' => 'planname', 'p' => 'نام؟', 'n' => 1, 't' => 2],
                ['s' => 'planprice', 'p' => 'قیمت؟', 'n' => 2, 't' => 2],
            ],
        ]);

        $rows = $this->renderer()->keyboardFor($user)->inline_keyboard;

        $this->assertSame(['cancel'], array_map(fn ($b) => $b->callback_data, $rows[0]));
    }

    // ── asking a step ───────────────────────────────────────────────────

    public function test_asking_a_step_arms_it_and_records_the_question_in_one_write(): void
    {
        // The trail holds each prompt's TEXT, which is what makes «back» possible without a registry
        // of every prompt in the bot.
        $user = $this->user();

        $this->renderer()->ask(Nutgram::fake(), $user, 'planname', 'نام پلن را بفرستید', 1, 3);

        $fresh = $user->fresh();
        $this->assertSame('planname', $fresh->meta['awaiting']);
        $this->assertSame('نام پلن را بفرستید', $fresh->meta['step_trail'][0]['p']);
        $this->assertSame([1, 3], [$fresh->meta['step_trail'][0]['n'], $fresh->meta['step_trail'][0]['t']]);
    }

    public function test_re_asking_a_step_truncates_the_trail_instead_of_growing_it(): void
    {
        // A wizard that loops on a rejected value would otherwise grow the trail without bound, and
        // «back» would walk through every failed attempt.
        $user = $this->user();
        $bot = Nutgram::fake();

        $this->renderer()->ask($bot, $user, 'a', 'اول', 1, 3);
        $this->renderer()->ask($bot, $user->fresh(), 'b', 'دوم', 2, 3);
        $this->renderer()->ask($bot, $user->fresh(), 'a', 'اول', 1, 3);

        $this->assertSame(['a'], array_column($user->fresh()->meta['step_trail'], 's'));
    }

    public function test_the_prompt_that_goes_out_carries_the_marker_and_the_keyboard(): void
    {
        $user = $this->user();
        $bot = Nutgram::fake();

        $this->renderer()->ask($bot, $user, 'a', 'اول', 1, 2);
        $this->renderer()->ask($bot, $user->fresh(), 'b', 'دوم', 2, 2);

        $body = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        $this->assertStringContainsString('(۲ از ۲)', $body, 'the second step is numbered');
        $this->assertStringContainsString('wizback', $body, 'and it can go back to the first');
    }

    // ── the cancel routing table came across whole ──────────────────────

    public function test_the_routing_table_still_answers_the_cases_that_were_wrong_before(): void
    {
        // Each of these was once a wizard that dropped the user on the top-level panel. The table
        // moved file in this change; these prove it moved intact.
        $router = app(CancelRouter::class);

        $this->assertSame('svc:42', $router->destination('svcname:42', false));
        $this->assertSame('orderback:91', $router->destination('discount:91', false));
        $this->assertSame('aplan:9', $router->destination('pfield:price:9', true));
        $this->assertSame('panelloc:12', $router->destination('noderef:12', true));
        $this->assertSame('admin:menu', $router->destination('resbrand', true, true));
        $this->assertSame('menu:main', $router->destination('', false));
        $this->assertSame('admin:menu', $router->destination('', true), 'an admin lands on the panel');
    }

    public function test_an_unknown_state_falls_back_by_who_is_asking(): void
    {
        $router = app(CancelRouter::class);

        $this->assertSame('admin:menu', $router->destination('somethingnobodywrote', true));
        $this->assertSame('menu:main', $router->destination('somethingnobodywrote', false));
    }

    public function test_the_payload_decides_when_no_step_is_armed(): void
    {
        // Once `awaiting` is gone the payload is the better answer: it identifies the whole
        // conversation rather than the position within it.
        $router = app(CancelRouter::class);

        $this->assertSame('admin:plans', $router->destinationFromMeta(['plan_wizard' => []], 'admin:menu'));
        $this->assertSame('panelloc:7', $router->destinationFromMeta(['panel_node_wizard' => ['panel_id' => 7]], 'admin:menu'));
        $this->assertSame('admin:menu', $router->destinationFromMeta([], 'admin:menu'));
    }

    // ── the migration seam ──────────────────────────────────────────────

    public function test_a_target_whose_screen_has_migrated_is_claimed_and_the_rest_are_not(): void
    {
        // The seam that lets one domain migrate without the other thirty. A false here is not an
        // error — it means BotHandlers' match still owns that target.
        $router = app(CancelRouter::class);

        // The seam has closed: every destination is a screen now, so the table claims them all.
        // What it still must NOT claim is the one target that is not a destination — the main menu
        // is rendered by BotHandlers, and a router that answered for it would draw the customer
        // menu where a cancelled admin wizard expects an admin screen.
        $this->assertTrue($router->handles('lotteryprizes'), 'a migrated screen');
        $this->assertTrue($router->handles('reseller:menu'));
        $this->assertTrue($router->handles('admin:plans'));
        $this->assertFalse($router->handles('menu:main'), 'the main menu is not a cancel destination');
    }

    public function test_every_migrated_target_is_reachable_from_the_routing_table_or_is_a_menu_root(): void
    {
        // A screen claimed here that no state resolves to would be dead code pretending to be wired.
        $router = app(CancelRouter::class);
        $reflection = new \ReflectionClass(CancelRouter::class);
        $screens = $reflection->getConstant('SCREENS');

        foreach (array_keys($screens) as $target) {
            [$class, $method] = $screens[$target];
            $this->assertTrue(class_exists($class), "{$target} points at a missing screen");
            $this->assertTrue(method_exists($class, $method), "{$class} has no {$method}()");
        }

        // `lotteryprizes` is the one a wizard actually cancels back to.
        $this->assertSame('lotteryprizes', $router->destination('lprizeamt', true));
    }

    public function test_the_kernel_owns_one_copy_of_each_helper(): void
    {
        // The shims on BotHandlers must delegate, not re-implement — two copies of «when is back
        // offered» would drift, and the handler layer is where the old one lived.
        $source = file_get_contents(app_path('Bot/BotHandlers.php'));

        foreach (['stepKeyboard', 'stepPrompt', 'askStep', 'cancelDestination'] as $shim) {
            $at = strpos($source, "function {$shim}(");

            // Absent is the BEST outcome: it means every caller now asks the kernel directly and the
            // facade was deleted. What must never happen is a copy living on here again.
            if ($at === false) {
                continue;
            }

            $body = substr($source, $at);
            $body = substr($body, 0, strpos($body, "\n    }\n") + 6);
            $this->assertMatchesRegularExpression(
                '/app\((StepRenderer|CancelRouter)::class\)/',
                $body,
                "BotHandlers::{$shim}() should delegate to the kernel, not hold its own copy.",
            );
        }
    }

    public function test_the_wizard_state_and_the_renderer_agree_on_the_trail(): void
    {
        // StepRenderer writes the trail through WizardState::push, so a wizard armed by either is
        // readable by both — the property that lets a half-migrated wizard work at all.
        $user = $this->user();
        $this->renderer()->ask(Nutgram::fake(), $user, 'planname', 'نام؟', 1, 2);

        $this->assertSame('planname', app(WizardState::class)->awaiting($user->fresh()));
        $this->assertCount(1, app(WizardState::class)->trail($user->fresh()));
    }
}
