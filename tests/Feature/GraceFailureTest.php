<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Exceptions\PanelRequestFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * A grace window the panel refuses must not be asked for again every fifteen minutes.
 *
 * bot:apply-grace sweeps every account that lapsed in the last two days. When extend() threw, nothing
 * was recorded, so the same account was retried on every run: a dozen accounts produced
 * hundreds of errors in two days — «User not found» for services deleted on the panel, and PasarGuard's
 * «Expire cannot exceed 1.17 months from now», a policy refusal no retry can change.
 *
 * A PERMANENT refusal (the account is not there, or the panel rejects the request as invalid) is now
 * recorded against that expiry and not retried; a TRANSIENT one (a 5xx, a timeout) is retried a
 * bounded number of times; and a renewal — a new expiry — gets a fresh chance.
 */
class GraceFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        Exceptions::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function account(string $type = 'marzban'): Account
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'testbot',
            'branding' => ['admin_ids' => [999], 'grace_days' => 2],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_1', 'data_limit_gb' => 50,
            'expires_at' => now()->subHours(3), 'status' => 'expired',
        ]);
    }

    /** Every write goes to this status and body. An extension reads the user first (KeepsFirstUseHold). */
    private function panelRefusesWrites(int $status, array $body): void
    {
        Http::fake(fn ($request) => in_array($request->method(), ['PUT', 'POST', 'PATCH'], true)
            ? Http::response($body, $status)
            : Http::response(['username' => 'ali_1', 'status' => 'expired', 'expire' => now()->subHours(3)->getTimestamp()]));
    }

    private function writes(): int
    {
        return collect(Http::recorded())->filter(fn ($c) => $c[0]->method() === 'PUT')->count();
    }

    private function runGrace(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('bot:apply-grace')->assertSuccessful();
        }
    }

    public function test_an_account_deleted_on_the_panel_is_asked_about_once(): void
    {
        $account = $this->account();
        $this->panelRefusesWrites(404, ['detail' => 'User not found']);

        $this->runGrace(5);

        $this->assertSame(1, $this->writes(), 'a service the panel does not have must not be retried every run');
        $failed = $account->fresh()->meta['grace_failed'] ?? null;
        $this->assertIsArray($failed);
        $this->assertSame('not_found', $failed['reason']);
        $this->assertTrue($failed['gave_up']);
        $this->assertNotTrue($account->fresh()->meta['grace_granted'] ?? false, 'nothing was granted');
        Exceptions::assertNothingReported();
    }

    /** A real fault is still reported — only «the panel no longer has it» went quiet. */
    public function test_a_panel_fault_is_still_reported(): void
    {
        $this->account();
        $this->panelRefusesWrites(502, ['detail' => 'Bad Gateway']);

        $this->runGrace(1);

        Exceptions::assertReported(PanelRequestFailed::class);
    }

    /** PasarGuard refusing the date as a policy — the same answer on every retry. */
    #[DataProvider('validationStatuses')]
    public function test_a_panel_that_rejects_the_extension_is_not_asked_again(int $status): void
    {
        $account = $this->account('pasarguard');
        $this->panelRefusesWrites($status, ['detail' => 'Expire cannot exceed 1.17 months from now']);

        $this->runGrace(4);

        // PasarGuard tries its modern path and, on a 404/405 only, the legacy one — neither applies
        // to a validation refusal, so one run is one write.
        $this->assertSame(1, $this->writes());
        $this->assertSame('rejected', $account->fresh()->meta['grace_failed']['reason']);
    }

    /** The read before the extension already says the service is gone: that is an answer, not an outage. */
    public function test_an_account_the_read_cannot_find_is_asked_about_once(): void
    {
        $account = $this->account();
        Http::fake(fn () => Http::response(['detail' => 'User not found'], 404));

        $this->runGrace(1);
        $asked = count(Http::recorded());
        $this->runGrace(4);

        $this->assertCount($asked, Http::recorded(), 'and never again for this expiry');
        $this->assertTrue($account->fresh()->meta['grace_failed']['gave_up']);
    }

    /** @return array<string, array{0:int}> */
    public static function validationStatuses(): array
    {
        return ['bad request' => [400], 'unprocessable' => [422]];
    }

    /** A panel having a bad few minutes is retried — but not for ever. */
    public function test_a_transient_failure_is_retried_a_bounded_number_of_times(): void
    {
        $account = $this->account();
        $this->panelRefusesWrites(502, ['detail' => 'Bad Gateway']);

        $this->runGrace(2);
        $this->assertSame(2, $this->writes(), 'a 502 is worth another try');
        $this->assertFalse($account->fresh()->meta['grace_failed']['gave_up']);

        $this->runGrace(20);

        $this->assertLessThanOrEqual(8, $this->writes(), 'but not every fifteen minutes for two days');
        $this->assertTrue($account->fresh()->meta['grace_failed']['gave_up']);
        $this->assertSame('transient', $account->fresh()->meta['grace_failed']['reason']);
    }

    /** The record is about ONE expiry: once renewed and lapsed again, grace is tried afresh. */
    public function test_a_new_period_gets_a_fresh_attempt(): void
    {
        $account = $this->account();
        $this->panelRefusesWrites(404, ['detail' => 'User not found']);
        $this->runGrace(2);
        $this->assertSame(1, $this->writes());

        // Renewed, and lapsed again at a different moment.
        $account->forceFill(['expires_at' => now()->subHour()])->save();
        $this->runGrace(1);

        $this->assertSame(2, $this->writes());
    }
}
