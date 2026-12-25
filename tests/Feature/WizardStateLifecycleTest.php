<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\StepRenderer;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The lifecycle of an armed wizard step: when it is stamped, when it expires, and what a cancel
 * leaves behind. All three used to be governed by things that had to be remembered at each of the
 * hundred-odd sites that arm a step, which is why all three were wrong somewhere.
 */
class WizardStateLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $slug = 'wiz'): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Wizard Shop', 'type' => 'seller', 'currency' => 'IRT',
        ]);
    }

    private int $nextTelegramId = 9001;

    private function user(Tenant $tenant, array $meta = []): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $this->nextTelegramId++,
            'wallet_balance' => 0, 'meta' => $meta,
        ]);
    }

    /**
     * Call a wizard helper wherever it now lives.
     *
     * These were static facades on BotHandlers. As each one's last caller learned to ask the kernel
     * directly the facade was deleted, so the test follows: StepRenderer first, BotHandlers only if
     * something is still bridged there.
     */
    private function handler(string $method, mixed ...$args): mixed
    {
        $onKernel = ['stepPrompt' => 'prompt', 'stepKeyboard' => 'keyboard', 'stepKeyboardFor' => 'keyboardFor'];

        if (isset($onKernel[$method])) {
            return app(StepRenderer::class)->{$onKernel[$method]}(...$args);
        }

        return (new ReflectionMethod(BotHandlers::class, $method))->invoke(null, ...$args);
    }

    // ── the stamp ───────────────────────────────────────────────────────

    /** Arming a step stamps it, wherever the arming was written. */
    public function test_arming_a_step_stamps_the_time(): void
    {
        $user = $this->user($this->tenant());

        $user->update(['meta' => ['awaiting' => 'planname']]);

        $this->assertNotNull($user->fresh()->meta['awaiting_at'] ?? null);
    }

    /** Disarming drops the stamp, so the next step cannot inherit a stale one. */
    public function test_disarming_clears_the_stamp(): void
    {
        $user = $this->user($this->tenant());
        $user->update(['meta' => ['awaiting' => 'planname']]);

        $user->update(['meta' => array_merge($user->fresh()->meta, ['awaiting' => null])]);

        $this->assertArrayNotHasKey('awaiting_at', $user->fresh()->meta ?? []);
    }

    /** Moving to a NEW step re-stamps: each step gets its own full window. */
    public function test_advancing_to_the_next_step_restamps(): void
    {
        $user = $this->user($this->tenant());
        $user->update(['meta' => ['awaiting' => 'planname']]);
        $first = $user->fresh()->meta['awaiting_at'];

        $this->travel(5)->minutes();
        $user->update(['meta' => array_merge($user->fresh()->meta, ['awaiting' => 'plandur'])]);

        $this->assertNotSame($first, $user->fresh()->meta['awaiting_at']);
    }

    /**
     * Re-arming the SAME step keeps the original stamp.
     *
     * Otherwise retrying a rejected value would push the deadline forward on every attempt, and a
     * step could be held open indefinitely by sending it rubbish once every twenty-nine minutes.
     */
    public function test_rearming_the_same_step_keeps_the_original_stamp(): void
    {
        $user = $this->user($this->tenant());
        $user->update(['meta' => ['awaiting' => 'planprice']]);
        $first = $user->fresh()->meta['awaiting_at'];

        $this->travel(5)->minutes();
        $this->handler('rearm', $user->fresh(), 'planprice');

        $this->assertSame($first, $user->fresh()->meta['awaiting_at']);
    }

    // ── expiry ──────────────────────────────────────────────────────────

    public function test_a_fresh_step_has_not_expired(): void
    {
        $user = $this->user($this->tenant());
        $user->update(['meta' => ['awaiting' => 'planname']]);

        $this->travel(29)->minutes();

        $this->assertFalse($this->handler('stepHasExpired', $user->fresh()));
    }

    public function test_a_step_left_armed_too_long_has_expired(): void
    {
        $user = $this->user($this->tenant());
        $user->update(['meta' => ['awaiting' => 'planname']]);

        $this->travel(31)->minutes();

        $this->assertTrue($this->handler('stepHasExpired', $user->fresh()));
    }

    /**
     * A step armed before this feature shipped has no stamp at all. Treat it as live — expiring a
     * step somebody is standing in right now is a worse failure than letting one old step through.
     */
    public function test_a_step_with_no_stamp_is_treated_as_live(): void
    {
        $user = $this->user($this->tenant(), ['awaiting' => 'planname']);

        $this->assertFalse($this->handler('stepHasExpired', $user));
    }

    public function test_an_unparseable_stamp_does_not_throw(): void
    {
        $user = $this->user($this->tenant(), ['awaiting' => 'planname', 'awaiting_at' => 'not-a-date']);

        $this->assertFalse($this->handler('stepHasExpired', $user));
    }

    // ── cancel clears every wizard payload ──────────────────────────────

    /**
     * Cancel clears wizard payloads by CONVENTION, not by roll-call.
     *
     * The list used to name all twenty-six by hand, so a wizard added without editing that list left
     * its payload in `meta` permanently — where it also misroutes the next cancel, because
     * cancelDestinationFromMeta reads exactly these keys to decide where to send the user.
     */
    public function test_cancel_clears_a_wizard_payload_nobody_added_to_a_list(): void
    {
        $cleaned = $this->handler('withoutTransientMeta', [
            'awaiting' => 'somestep',
            'awaiting_at' => now()->toIso8601String(),
            'plan_wizard' => ['name' => 'x'],
            'a_brand_new_wizard' => ['name' => 'y'],
            'wallet_hint_seen' => true,
        ]);

        $this->assertSame(['wallet_hint_seen' => true], $cleaned);
    }

    // ── shared name sanitiser ───────────────────────────────────────────

    /** Long names are cut, because they get drawn into keyboard labels. */
    public function test_names_are_capped(): void
    {
        $this->assertSame(60, mb_strlen((string) $this->handler('sanitizeName', str_repeat('ط', 200))));
        $this->assertSame(40, mb_strlen((string) $this->handler('sanitizeName', str_repeat('ط', 200), 40)));
    }

    /** A newline inside a button label breaks the layout of the whole markup. */
    public function test_control_characters_and_runs_of_space_are_flattened(): void
    {
        $this->assertSame('پلن طلایی', $this->handler('sanitizeName', "  پلن\n\nطلایی  "));
        $this->assertSame('a b', $this->handler('sanitizeName', "a\t\t b"));
    }

    public function test_short_names_pass_through_unchanged(): void
    {
        $this->assertSame('۵۰ گیگ', $this->handler('sanitizeName', '۵۰ گیگ'));
    }

    // ── the step trail behind «◀️ مرحله قبل» ────────────────────────────

    /**
     * The trail is a PATH, not a history.
     *
     * Stepping back and answering again re-arms the step that followed. Appending blindly would leave
     * the abandoned occurrence behind, so the trail would grow on every correction and «back» would
     * eventually walk the user through steps in an order they never took.
     */
    public function test_answering_a_step_again_does_not_grow_the_trail(): void
    {
        $trail = [];
        foreach (['planname', 'plandur', 'plangb'] as $i => $state) {
            $trail = $this->handler('pushStep', $trail, $state, "q{$state}", $i + 3, 6);
        }
        $this->assertSame(['planname', 'plandur', 'plangb'], array_column($trail, 's'));

        // Back to the name, then forward again.
        $trail = $this->handler('pushStep', $trail, 'planname', 'qplanname', 3, 6);
        $this->assertSame(['planname'], array_column($trail, 's'), 'going back must truncate the route ahead');

        $trail = $this->handler('pushStep', $trail, 'plandur', 'qplandur', 4, 6);
        $this->assertSame(['planname', 'plandur'], array_column($trail, 's'));
    }

    /** Malformed entries left by an older deploy must not break the trail. */
    public function test_the_trail_tolerates_junk_entries(): void
    {
        $trail = $this->handler('pushStep', ['nonsense', ['no-state-key' => 1]], 'planname', 'q', 3, 6);

        $this->assertSame(['planname'], array_column($trail, 's'));
    }

    /** The prompt carries its own progress marker, in Persian digits, from one place. */
    public function test_progress_markers_are_rendered_consistently(): void
    {
        $this->assertSame("(۴ از ۶)\nنام؟", $this->handler('stepPrompt', 'نام؟', 4, 6));
        $this->assertSame('نام؟', $this->handler('stepPrompt', 'نام؟', 0, 0), 'a lone step gets no marker');
        $this->assertSame('نام؟', $this->handler('stepPrompt', 'نام؟', 1, 1), 'a one-step wizard gets no marker');
    }

    /** Back appears only once there is somewhere to go back to. */
    public function test_the_back_button_appears_only_from_the_second_step(): void
    {
        $labels = fn (bool $hasBack) => collect($this->handler('stepKeyboard', $hasBack)->inline_keyboard)
            ->flatten(1)->map(fn ($b) => $b->text)->all();

        $this->assertSame(['❌ لغو'], $labels(false));
        $this->assertSame(['◀️ مرحله قبل', '❌ لغو'], $labels(true));
    }

    private function keyboardLabels(BotUser $user): array
    {
        return collect($this->handler('stepKeyboardFor', $user)->inline_keyboard)
            ->flatten(1)->map(fn ($b) => $b->text)->all();
    }

    /** A retry prompt keeps whatever controls the question had. */
    public function test_a_rejected_value_keeps_the_back_button(): void
    {
        $user = $this->user($this->tenant(), [
            'awaiting' => 'plandur',
            'step_trail' => [['s' => 'planname', 'p' => 'q'], ['s' => 'plandur', 'p' => 'q']],
        ]);

        // …after the step's own ready answers, which a refused one keeps too.
        $this->assertSame(['◀️ مرحله قبل', '❌ لغو'], array_slice($this->keyboardLabels($user), -2));
        $this->assertContains('۳۰ روز', $this->keyboardLabels($user));
    }

    /**
     * A trail left behind by an abandoned wizard must not put a back button on an unrelated step.
     *
     * Walking away from the plan wizard and later starting a one-question flow would otherwise offer
     * «مرحله قبل» — and tapping it would drop the user into the middle of a wizard they had left,
     * with a half-filled payload, which is a stranger place to be than anywhere cancel could send them.
     */
    public function test_a_stale_trail_from_another_wizard_offers_no_back_button(): void
    {
        $user = $this->user($this->tenant(), [
            'awaiting' => 'usersearch',
            'step_trail' => [['s' => 'planname', 'p' => 'q'], ['s' => 'plandur', 'p' => 'q']],
        ]);

        $this->assertSame(['❌ لغو'], $this->keyboardLabels($user));
    }

    /** The first step of a wizard has nowhere to go back to. */
    public function test_the_first_step_offers_no_back_button(): void
    {
        $user = $this->user($this->tenant(), [
            'awaiting' => 'planname',
            'step_trail' => [['s' => 'planname', 'p' => 'q']],
        ]);

        $this->assertContains('❌ لغو', $this->keyboardLabels($user));
        $this->assertNotContains('◀️ مرحله قبل', $this->keyboardLabels($user));
    }

    // ── cancel only asks when there is something to lose ────────────────

    public function test_cancel_counts_only_answers_the_user_would_have_to_retype(): void
    {
        $tenant = $this->tenant();

        // Two button choices and a category default: nothing typed, so nothing to warn about.
        $picked = $this->user($tenant, ['plan_wizard' => [
            'panel_id' => 3, 'category_id' => 7, 'default_dur' => 30,
        ]]);
        $this->assertSame(0, $this->handler('wizardWorkAtRisk', $picked));

        $typed = $this->user($tenant, ['plan_wizard' => [
            'panel_id' => 3, 'category_id' => 7, 'default_dur' => 30,
            'name' => '۵۰ گیگ', 'duration' => 30, 'gb' => 50,
        ]]);
        $this->assertSame(3, $this->handler('wizardWorkAtRisk', $typed));
    }
}
