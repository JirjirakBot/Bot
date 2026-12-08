<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\TrialScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\TelegramSender;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The free test, end to end — the states the review of 11-04 found nobody had tried.
 *
 * Three of them gave a customer more than the shop's allowance: a failed test's retry built a test
 * that was counted nowhere (by the customer's own button, and by the recovery sweep without anyone
 * pressing anything), and a test its owner paused was deleted as «burnt». The rest are inputs that
 * saved something other than what the admin typed.
 */
class TrialReviewFixesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 900;

    private const CUSTOMER = 4242;

    private Tenant $tenant;

    private Panel $panel;

    private Location $location;

    private BotUser $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'trialfix', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TF', 'bot_username' => 'trialfixbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1, 'max' => 1]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
    }

    /** A trial order as the claim mints it, its test already stamped on the customer. */
    private function trialOrder(string $status = 'paid', array $meta = []): Order
    {
        $this->customer->forceFill(['meta' => TrialPolicy::stamp($this->customer->fresh(), $this->panel->id)])->save();

        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'plan_id' => null,
            'type' => 'new', 'status' => $status, 'amount' => 0, 'currency' => 'IRT',
            'meta' => array_merge([
                'trial' => true, 'trial_panel_id' => $this->panel->id, 'location_id' => $this->location->id,
                'trial_gb' => 1, 'trial_days' => 1, 'trial_hours' => 0,
            ], $meta),
        ]);
    }

    /** The order as ProvisionAccountJob::failed() leaves it: failed, and the test handed back. */
    private function failedTrial(string $error = 'cURL error 28: Operation timed out'): Order
    {
        $order = $this->trialOrder('paid', ['error' => $error]);
        $order->update(['status' => 'failed']);
        $this->customer->forceFill(['meta' => TrialPolicy::rollback($this->customer->fresh(), $this->panel->id)])->save();

        return $order;
    }

    private function trialCount(): int
    {
        return count(TrialPolicy::history($this->tenant, $this->customer->fresh()));
    }

    // ── a failed test, retried ──────────────────────────────────────────

    public function test_the_failure_message_sends_the_customer_back_to_the_test_menu(): void
    {
        $order = $this->trialOrder('provisioning');
        $fake = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $fake);

        try {
            (new ProvisionAccountJob($order->id))->failed(new RuntimeException('cURL error 28: timed out'));
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $toCustomer = collect($fake->getRequestHistory())
            ->map(fn ($r) => (string) ($r['request'] ?? null)?->getBody())
            ->filter(fn (string $body) => str_contains($body, (string) self::CUSTOMER) && str_contains($body, 'سهمیهٔ تست'))
            ->implode("\n");
        $this->assertStringContainsString('menu:trial', $toCustomer);
        $this->assertStringNotContainsString('provretry', $toCustomer, 'retrying THIS order would build a test nobody counted');
        $this->assertSame(0, $this->trialCount(), 'and the test was handed back');
    }

    public function test_the_customer_cannot_rebuild_a_failed_test_from_an_old_retry_button(): void
    {
        Queue::fake();
        $order = $this->failedTrial();

        $this->tap($this->tenant, "provretry:{$order->id}", self::CUSTOMER);

        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertNull(TrialPolicy::refusal($this->tenant, $this->customer->fresh()), 'the test is still theirs to take from the menu');
    }

    public function test_an_admin_retry_of_a_failed_test_counts_it_again(): void
    {
        Queue::fake();
        $order = $this->failedTrial();

        $this->tap($this->tenant, "provretry:{$order->id}", self::ADMIN);

        Queue::assertPushed(ProvisionAccountJob::class);
        $this->assertSame(1, $this->trialCount(), 'the rebuilt test is counted, so the menu does not hand out another');
        $this->assertNotNull(TrialPolicy::refusal($this->tenant, $this->customer->fresh()));
    }

    public function test_a_double_tap_on_the_admin_retry_counts_the_test_once(): void
    {
        Queue::fake();
        $order = $this->failedTrial();

        $this->tap($this->tenant, "provretry:{$order->id}", self::ADMIN);
        $this->tap($this->tenant, "provretry:{$order->id}", self::ADMIN);

        $this->assertSame(1, $this->trialCount());
    }

    public function test_the_recovery_sweep_does_not_rebuild_a_failed_test(): void
    {
        Queue::fake();
        $trial = $this->failedTrial();
        // The control: an ordinary paid order failing the same way IS retried by the sweep.
        $sale = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'type' => 'new',
            'status' => 'failed', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['error' => 'cURL error 28: Operation timed out', 'location_id' => $this->location->id],
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $sale->id);
        Queue::assertNotPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $trial->id);
    }

    // ── a paused test is not a burnt one ────────────────────────────────

    private function trialAccount(array $attrs): Account
    {
        $order = $this->trialOrder('active');

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'panel_id' => $this->panel->id,
            'order_id' => $order->id, 'external_id' => 'test-'.uniqid(), 'data_limit_gb' => 1,
            'expires_at' => now()->addHours(10),
        ], $attrs));
    }

    public function test_a_test_its_owner_paused_is_not_deleted_as_burnt(): void
    {
        $paused = $this->trialAccount(['status' => 'disabled', 'meta' => ['trial' => true, 'paused_at' => now()->toDateTimeString()]]);

        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $this->assertNotNull($paused->fresh(), 'it still has its time and volume');
    }

    public function test_a_test_the_panel_switched_off_is_still_cleaned_up(): void
    {
        $off = $this->trialAccount(['status' => 'disabled', 'meta' => ['trial' => true]]);
        $pausedAndOver = $this->trialAccount([
            'status' => 'disabled', 'expires_at' => now()->subHour(),
            'meta' => ['trial' => true, 'paused_at' => now()->subDay()->toDateTimeString()],
        ]);

        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $this->assertNull($off->fresh());
        $this->assertNull($pausedAndOver->fresh(), 'a paused test still ends when its clock does');
    }

    // ── «when can I test again» ─────────────────────────────────────────

    public function test_the_next_test_date_waits_for_enough_tests_to_leave_the_window(): void
    {
        $counted = [
            ['panel_id' => 1, 'at' => now()->subDays(10)->toIso8601String()],
            ['panel_id' => 1, 'at' => now()->subDays(5)->toIso8601String()],
            ['panel_id' => 1, 'at' => now()->subDay()->toIso8601String()],
        ];

        // Three counted against a cap of one: all three have to go, so the NEWEST decides.
        $this->assertTrue(TrialPolicy::nextAt($counted, 30, 1)->isSameDay(now()->subDay()->addDays(30)));
        // Three against a cap of three: the oldest leaving frees one.
        $this->assertTrue(TrialPolicy::nextAt($counted, 30, 3)->isSameDay(now()->subDays(10)->addDays(30)));
    }

    public function test_a_test_back_within_hours_is_not_promised_for_tomorrow(): void
    {
        TrialPolicy::save($this->tenant, 'window', 30);
        $this->customer->forceFill(['meta' => ['trials' => [
            ['panel_id' => $this->panel->id, 'at' => now()->subDays(30)->addHours(3)->toIso8601String()],
        ]]])->save();

        $refusal = (string) TrialPolicy::refusal($this->tenant->fresh(), $this->customer->fresh());

        $this->assertStringContainsString('کمتر از یک روز', $refusal);
    }

    // ── what the admin typed is what is saved ───────────────────────────

    public function test_a_persian_decimal_is_read_as_a_decimal(): void
    {
        $this->assertSame(0.5, TrialScreen::typedGb('۰٫۵'));
        $this->assertSame(0.5, TrialScreen::typedGb('0.5'));
        $this->assertSame(0.2, TrialScreen::typedGb('۰/۲'));
        $this->assertSame(2.0, TrialScreen::typedGb('2'));
        $this->assertNull(TrialScreen::typedGb('abc'));
        $this->assertNull(TrialScreen::typedGb('1.2.3'));
    }

    public function test_a_typed_trial_volume_that_is_not_a_number_is_asked_again(): void
    {
        $this->tap($this->tenant, 'atgbcustom', self::ADMIN);
        $this->say($this->tenant, 'abc', self::ADMIN);

        $this->assertSame(1.0, TrialPolicy::settings($this->tenant->fresh())['gb'], 'nothing was saved');

        $this->say($this->tenant, '۰٫۵', self::ADMIN);

        $this->assertSame(0.5, TrialPolicy::settings($this->tenant->fresh())['gb'], 'half a gigabyte, not five');
    }

    public function test_a_servers_own_volume_reads_a_persian_decimal(): void
    {
        $this->tap($this->tenant, "attpgbcustom:{$this->panel->id}", self::ADMIN);
        $this->say($this->tenant, '۰٫۲', self::ADMIN);

        $this->assertSame(0.2, TrialPolicy::panelOverride($this->panel->fresh())['gb']);
    }
}
