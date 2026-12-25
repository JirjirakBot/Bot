<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * «◀️ مرحله قبل», driven through real updates rather than by poking the helpers.
 *
 * The plan wizard is the awkward case and therefore the one worth walking: six steps, of which the
 * first two are keyboard pickers and the last four are typed. Getting back through that mix is what
 * the trail exists for.
 */
class WizardBackNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4242;

    private static int $updateId = 9000;

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'back', 'name' => 'Back Shop', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => '1:x', 'branding' => ['name' => 'Back Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
    }

    private function boot(Tenant $tenant): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        return $bot;
    }

    private function feed(Nutgram $bot, array $update): void
    {
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, array_merge(['update_id' => self::$updateId++], $update)));
    }

    private function tap(Tenant $tenant, string $data): void
    {
        $this->feed($this->boot($tenant), [
            'callback_query' => [
                'id' => (string) self::$updateId,
                'chat_instance' => '1',
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ]);
    }

    private function say(Tenant $tenant, string $text): void
    {
        $this->feed($this->boot($tenant), [
            'message' => [
                'message_id' => (int) self::$updateId, 'date' => time(),
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'text' => $text,
            ],
        ]);
    }

    private function admin(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** @return array{Tenant, Panel, Category} */
    private function world(): array
    {
        $tenant = $this->tenant();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'name' => 'DE-1', 'type' => '3x-ui',
            'base_url' => 'https://p.test:2053/x', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create([
            'tenant_id' => $tenant->id, 'name' => '۱ ماهه', 'default_duration_days' => 30, 'sort_order' => 1,
        ]);
        // Step two of the wizard asks WHICH of the panel's inbounds the plan sells on, so the panel
        // needs at least one sellable location for the walk to get past it.
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-inbound-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);
        // A second location and a second server: a question with one answer is not asked at all
        // (PlanWizardTest), and this walk is about going back through every one of them.
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-inbound-2',
            'external_ref' => '2', 'sale_enabled' => true, 'sort_order' => 2,
        ]);
        Panel::create([
            'tenant_id' => $tenant->id, 'name' => 'NL-1', 'type' => '3x-ui',
            'base_url' => 'https://p2.test:2053/x', 'token' => 't2', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel, $category];
    }

    /** Walk in as far as the volume step, which is step five of six. */
    private function walkToVolume(Tenant $tenant, Panel $panel, Category $category): void
    {
        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');            // step 2: keep the default (all) inbounds
        $this->tap($tenant, "plancat:{$category->id}");
        $this->say($tenant, '۵۰ گیگ');   // name  → step 4
        $this->say($tenant, '30');        // days  → step 5
    }

    /** One step further, to the price step — the first point at which three answers are at risk. */
    private function walkToPrice(Tenant $tenant, Panel $panel, Category $category): void
    {
        $this->walkToVolume($tenant, $panel, $category);
        $this->say($tenant, '50');   // volume → step 7
        $this->say($tenant, '1');    // concurrent connections → «🔁 نوع ریست حجم» (a button step)
        $this->tap($tenant, 'pwreset:no_reset');   // → step 8, the price
    }

    public function test_walking_forward_records_the_route(): void
    {
        [$tenant, $panel, $category] = $this->world();

        $this->walkToVolume($tenant, $panel, $category);
        $meta = $this->admin($tenant)->meta;

        $this->assertSame('plangb', $meta['awaiting']);
        $this->assertSame(
            ['plannew', "planp:{$panel->id}", 'planwcat', 'planname', 'plandur', 'plangb'],
            array_column($meta['step_trail'], 's'),
        );
    }

    /** One tap back re-arms the previous typed step and keeps what was already answered. */
    public function test_back_returns_to_the_previous_typed_step(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToVolume($tenant, $panel, $category);

        $this->tap($tenant, 'wizback');
        $meta = $this->admin($tenant)->meta;

        $this->assertSame('plandur', $meta['awaiting'], 'back must re-arm the duration step');
        $this->assertSame('۵۰ گیگ', $meta['plan_wizard']['name'], 'the name already given must survive');
    }

    /**
     * Answering a step again must not leave the abandoned route behind.
     *
     * Otherwise the trail grows on every correction and «back» eventually walks the admin through
     * steps in an order they never took.
     */
    public function test_correcting_a_step_rewrites_the_route_rather_than_appending(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToVolume($tenant, $panel, $category);

        $this->tap($tenant, 'wizback');   // back to duration
        $this->say($tenant, '60');        // answer it again → forward to volume

        $meta = $this->admin($tenant)->meta;
        $this->assertSame(
            ['plannew', "planp:{$panel->id}", 'planwcat', 'planname', 'plandur', 'plangb'],
            array_column($meta['step_trail'], 's'),
        );
        $this->assertSame(60, $meta['plan_wizard']['duration'], 'the corrected value must be the one kept');
    }

    /**
     * Back across the boundary into a keyboard picker.
     *
     * This is the case that made the trail worth building: without it, backing out of the first TYPED
     * step would leave the wizard, throwing away the server and category already chosen in order to
     * correct the name.
     */
    public function test_back_from_the_first_typed_step_reaches_the_picker_it_came_from(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');            // step 2: keep the default (all) inbounds
        $this->tap($tenant, "plancat:{$category->id}");   // now on the NAME step

        $this->tap($tenant, 'wizback');
        $meta = $this->admin($tenant)->meta;

        $this->assertNull($meta['awaiting'] ?? null, 'a picker step waits for a button, not for text');
        $this->assertSame(
            ['plannew', "planp:{$panel->id}", 'planwcat'],
            array_column($meta['step_trail'], 's'),
            'the route should stand on the category picker again',
        );
        $this->assertSame(
            $panel->id,
            $meta['plan_wizard']['panel_id'],
            'the server chosen in step one must not be discarded on the way back',
        );
    }

    /** Re-entering the server picker must not wipe answers given further down the wizard. */
    public function test_changing_the_server_keeps_the_typed_answers(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToVolume($tenant, $panel, $category);

        $this->tap($tenant, "planp:{$panel->id}");
        $wizard = $this->admin($tenant)->meta['plan_wizard'];

        $this->assertSame('۵۰ گیگ', $wizard['name']);
        $this->assertSame(30, $wizard['duration']);
    }

    /** Backing out of step one leaves the wizard — nothing has been typed, so nothing is lost. */
    public function test_back_from_the_first_step_leaves_the_wizard(): void
    {
        [$tenant, $panel] = $this->world();
        $this->tap($tenant, 'plannew');

        $this->tap($tenant, 'wizback');
        $meta = $this->admin($tenant)->meta;

        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertArrayNotHasKey('plan_wizard', $meta, 'leaving the wizard clears its payload');
        $this->assertArrayNotHasKey('step_trail', $meta);
    }

    // ── cancel ──────────────────────────────────────────────────────────

    /**
     * Deep in a wizard, cancel asks before discarding — and «ادامه می‌دهم» changes nothing.
     *
     * Three typed answers is the threshold, which the price step is the first to cross: name,
     * duration and volume. Two answers deep it still cancels straight through, which is the point —
     * see the test below.
     */
    public function test_cancel_asks_deep_in_a_wizard_and_can_be_declined(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToPrice($tenant, $panel, $category);

        $this->tap($tenant, 'cancel');
        $meta = $this->admin($tenant)->meta;
        $this->assertSame('planprice', $meta['awaiting'], 'asking must not disarm the step');
        $this->assertSame('۵۰ گیگ', $meta['plan_wizard']['name']);

        $this->tap($tenant, 'cancelkeep');
        $this->assertSame('planprice', $this->admin($tenant)->meta['awaiting']);
    }

    /** Confirming the cancel clears the wizard for real. */
    public function test_confirming_the_cancel_clears_everything(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToPrice($tenant, $panel, $category);

        $this->tap($tenant, 'cancel');
        $this->tap($tenant, 'cancelyes');

        $meta = $this->admin($tenant)->meta;
        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertArrayNotHasKey('plan_wizard', $meta);
        $this->assertArrayNotHasKey('step_trail', $meta);
    }

    /**
     * With little or nothing typed, cancel goes straight through rather than asking about nothing.
     *
     * Two button choices and an inherited category default are not work anyone has to redo by hand,
     * so they do not count towards the threshold — otherwise every wizard would open with a
     * confirmation guarding an empty form.
     */
    public function test_cancel_does_not_ask_before_there_is_something_to_lose(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');            // step 2: keep the default (all) inbounds
        $this->tap($tenant, "plancat:{$category->id}");

        $this->tap($tenant, 'cancel');

        $meta = $this->admin($tenant)->meta;
        $this->assertNull($meta['awaiting'] ?? null, 'cancel should have gone through without a prompt');
        $this->assertArrayNotHasKey('plan_wizard', $meta);
    }

    /** Two answers deep is still below the threshold. */
    public function test_cancel_does_not_ask_two_answers_deep(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->walkToVolume($tenant, $panel, $category);   // name + duration = two

        $this->tap($tenant, 'cancel');

        $this->assertNull($this->admin($tenant)->meta['awaiting'] ?? null);
    }

    // ── expiry ──────────────────────────────────────────────────────────

    /** An abandoned step must not swallow a message sent much later. */
    public function test_an_abandoned_step_expires_instead_of_eating_the_next_message(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');            // step 2: keep the default (all) inbounds
        $this->tap($tenant, "plancat:{$category->id}");

        $this->travel(45)->minutes();
        $this->say($tenant, 'سلام، سفارشم چی شد؟');

        $meta = $this->admin($tenant)->meta;
        $this->assertNull($meta['awaiting'] ?? null, 'the stale step should have been dropped');
        $this->assertArrayNotHasKey('plan_wizard', $meta);
    }
}
