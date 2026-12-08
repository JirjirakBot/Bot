<?php

namespace Tests\Feature;

use App\Bot\Kernel\WizardState;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wizard state, asked directly — no bot, no update.
 *
 * Two of these guard subtleties I nearly broke while extracting this class, which is the reason they
 * are here rather than left to the handler tests that exercise them indirectly:
 *
 *  • arm() must NOT write `awaiting_at`. BotUser's saving observer stamps it, and only when the step
 *    actually CHANGES — so re-arming after rejecting input keeps the original stamp and a bad value
 *    cannot be retried forever to hold a step open. My first draft stamped it here and would have
 *    silently defeated the 30-minute expiry.
 *  • answersAtRisk() counts ANSWERED fields, not payloads. The first step of every wizard writes an
 *    empty payload before asking anything, so a flag would pop «are you sure?» before the admin had
 *    typed a single character.
 */
class WizardStateTest extends TestCase
{
    use RefreshDatabase;

    private ?Tenant $shop = null;

    private int $people = 0;

    /** One shop, a fresh person per call — several tests need more than one user. */
    private function user(array $meta = []): BotUser
    {
        $this->shop ??= Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
        ]);

        return BotUser::create([
            'tenant_id' => $this->shop->id,
            'telegram_id' => 500 + (++$this->people),
            'first_name' => 'A',
            'meta' => $meta,
        ]);
    }

    private function wizard(): WizardState
    {
        return app(WizardState::class);
    }

    // ── the armed step ──────────────────────────────────────────────────

    public function test_arming_records_the_step_and_the_model_stamps_the_time(): void
    {
        $user = $this->user();

        $this->wizard()->arm($user, 'planname');

        $fresh = $user->fresh();
        $this->assertSame('planname', $fresh->meta['awaiting']);
        $this->assertNotEmpty($fresh->meta['awaiting_at'] ?? null, 'the observer stamps this, not arm()');
    }

    public function test_re_arming_the_same_step_keeps_the_original_stamp(): void
    {
        // The property that stops a rejected value being retried indefinitely to hold a step open.
        $user = $this->user();
        $this->wizard()->arm($user, 'planname');
        $armedAt = $user->fresh()->meta['awaiting_at'];

        $this->travel(5)->minutes();
        $this->wizard()->arm($user->fresh(), 'planname');

        $this->assertSame($armedAt, $user->fresh()->meta['awaiting_at'], 'a retry must not refresh the clock');
    }

    public function test_moving_to_a_new_step_does_refresh_the_stamp(): void
    {
        $user = $this->user();
        $this->wizard()->arm($user, 'planname');
        $first = $user->fresh()->meta['awaiting_at'];

        $this->travel(5)->minutes();
        $this->wizard()->arm($user->fresh(), 'planprice');

        $this->assertNotSame($first, $user->fresh()->meta['awaiting_at']);
    }

    public function test_a_step_expires_after_the_ttl_but_an_unstamped_one_never_does(): void
    {
        $fresh = $this->user(['awaiting' => 'x', 'awaiting_at' => now()->toIso8601String()]);
        $this->assertFalse($this->wizard()->hasExpired($fresh));

        // The stale stamp has to be written AFTER creation. On create the observer sees no original
        // meta, reads the step as new, and re-stamps — so a back-dated stamp passed to create() is
        // silently replaced with now(). Ageing it in place is also what really happens: the step is
        // armed now and simply sits there.
        $stale = $this->user(['awaiting' => 'x']);
        $stale->update(['meta' => array_merge($stale->meta, [
            'awaiting_at' => now()->subMinutes(WizardState::TTL_MINUTES + 1)->toIso8601String(),
        ])]);
        $this->assertTrue($this->wizard()->hasExpired($stale->fresh()));

        // Armed by a release that predates the stamp — expiring it would drop a live wizard.
        $this->assertFalse($this->wizard()->hasExpired($this->user(['awaiting' => 'x'])));
        // Garbage in the field is not a reason to cancel someone's conversation either.
        $this->assertFalse($this->wizard()->hasExpired($this->user(['awaiting' => 'x', 'awaiting_at' => 'not-a-date'])));
    }

    public function test_the_route_key_and_context_split_at_the_first_colon(): void
    {
        $this->assertSame('giftrecip', $this->wizard()->routeKey($this->user(['awaiting' => 'giftrecip:42'])));
        $this->assertSame('42', $this->wizard()->routeContext($this->user(['awaiting' => 'giftrecip:42'])));

        $this->assertSame('planname', $this->wizard()->routeKey($this->user(['awaiting' => 'planname'])));
        $this->assertNull($this->wizard()->routeContext($this->user(['awaiting' => 'planname'])));

        $this->assertNull($this->wizard()->routeKey($this->user()));
        $this->assertNull($this->wizard()->awaiting($this->user(['awaiting' => ''])));
    }

    // ── clearing up ─────────────────────────────────────────────────────

    public function test_transient_keys_and_every_wizard_payload_are_dropped_but_durable_data_survives(): void
    {
        $meta = [
            'awaiting' => 'x', 'awaiting_at' => 'now', 'step_trail' => [['s' => 'x']],
            'pending_broadcast' => ['text' => 'hi'], 'channel_reply' => 1,
            'plan_wizard' => ['name' => 'P'],
            // A wizard nobody remembered to enumerate — cleaned by convention, which is the point.
            'brand_new_wizard' => ['a' => 1],
            // Durable: must survive.
            'phone' => '0912', 'trial_used' => true, 'admin_note' => 'vip',
        ];

        $left = $this->wizard()->withoutTransient($meta);

        $this->assertSame(['phone' => '0912', 'trial_used' => true, 'admin_note' => 'vip'], $left);
    }

    public function test_clearing_a_user_leaves_their_durable_meta_alone(): void
    {
        $user = $this->user(['awaiting' => 'x', 'plan_wizard' => ['n' => 1], 'phone' => '0912']);

        $this->wizard()->clear($user);

        $this->assertSame(['phone' => '0912'], $user->fresh()->meta);
    }

    // ── the trail ───────────────────────────────────────────────────────

    public function test_the_trail_grows_with_each_new_step(): void
    {
        $trail = $this->wizard()->push([], 'a', 'first', 1, 3);
        $trail = $this->wizard()->push($trail, 'b', 'second', 2, 3);

        $this->assertSame(['a', 'b'], array_column($trail, 's'));
        $this->assertSame('second', $trail[1]['p']);
        $this->assertSame(3, $trail[1]['t']);
    }

    public function test_re_pushing_an_earlier_step_truncates_to_it_rather_than_appending(): void
    {
        // A looping wizard — a rejected value re-asking the same step — would otherwise grow the
        // trail forever, and «back» would walk through every failed attempt.
        $trail = $this->wizard()->push([], 'a', 'first');
        $trail = $this->wizard()->push($trail, 'b', 'second');
        $trail = $this->wizard()->push($trail, 'a', 'first again');

        $this->assertSame(['a'], array_column($trail, 's'));
        $this->assertSame('first again', $trail[0]['p']);
    }

    public function test_a_parse_mode_rides_along_only_when_given(): void
    {
        // Replaying a prompt with markup as plain text would show the admin the tags.
        $this->assertSame('HTML', $this->wizard()->push([], 'a', 'p', 1, 1, 'HTML')[0]['m']);
        $this->assertArrayNotHasKey('m', $this->wizard()->push([], 'a', 'p')[0]);
    }

    public function test_garbage_entries_are_filtered_out_of_a_trail(): void
    {
        $trail = $this->wizard()->push(['nonsense', ['no_s_key' => 1], ['s' => 'a', 'p' => 'x']], 'b', 'second');

        $this->assertSame(['a', 'b'], array_column($trail, 's'));
        $this->assertSame([], $this->wizard()->trail($this->user(['step_trail' => 'not-an-array'])));
    }

    // ── where a cancel lands ────────────────────────────────────────────

    public function test_a_cancel_returns_to_the_screen_the_work_belonged_to(): void
    {
        $w = $this->wizard();

        $this->assertSame('admin:plans', $w->cancelDestination(['plan_wizard' => []], 'admin:menu'));
        $this->assertSame('admin:groups', $w->cancelDestination(['group_wizard' => []], 'admin:menu'));
        $this->assertSame('menu:buy', $w->cancelDestination(['custom_wizard' => []], 'admin:menu'));
        // Nothing in flight → wherever the caller said.
        $this->assertSame('admin:menu', $w->cancelDestination([], 'admin:menu'));
    }

    public function test_a_panel_location_cancel_returns_to_that_panel_when_it_knows_which(): void
    {
        $w = $this->wizard();

        $this->assertSame('panelloc:7', $w->cancelDestination(['panel_node_wizard' => ['panel_id' => 7]], 'admin:menu'));
        // Half-built payload with no panel yet → the fleet list, not a broken deep link.
        $this->assertSame('admin:panels', $w->cancelDestination(['panel_node_wizard' => []], 'admin:menu'));
    }

    // ── what a cancel would actually cost ───────────────────────────────

    public function test_only_answered_fields_count_as_work_at_risk(): void
    {
        // An empty payload is the first step having written nothing yet.
        $this->assertSame(0, $this->wizard()->answersAtRisk($this->user(['plan_wizard' => []])));

        // Bookkeeping the wizard set for itself is not the admin's work.
        $this->assertSame(0, $this->wizard()->answersAtRisk($this->user([
            'plan_wizard' => ['category_id' => 3, 'edit_i' => 1, 'panel_id' => 9, 'type' => 'x'],
        ])));

        // Blank answers do not count either.
        $this->assertSame(0, $this->wizard()->answersAtRisk($this->user(['plan_wizard' => ['name' => '', 'price' => null]])));

        $this->assertSame(2, $this->wizard()->answersAtRisk($this->user([
            'plan_wizard' => ['name' => 'P', 'price' => 1000, 'category_id' => 3],
        ])));

        // Counted across every wizard in flight.
        $this->assertSame(2, $this->wizard()->answersAtRisk($this->user([
            'plan_wizard' => ['name' => 'P'], 'disc_wizard' => ['code' => 'X'],
        ])));
    }
}
