<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * bot:recheck-reachability — undoing the «blocked» stamps a stranger's bot left on a shop's customers.
 *
 * TelegramSender's old bot cache handed one shop's queued sends to another shop's bot; that bot's
 * «chat not found» was filed as «this customer blocked us», and Segment::reachable() has skipped
 * them since. The command asks again through the shop's OWN bot with an invisible sendChatAction,
 * and clears the stamp only where Telegram says the chat is open.
 */
class RecheckReachabilityCommandTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fake;

    /** @var list<string> every token a bot was built for */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(function (string $token) {
            $this->tokens[] = $token;

            return $this->fake;
        });
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(string $token = '111:OWN', array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'rr'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $token, 'bot_username' => 'rrbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ], $attrs));
    }

    private function customer(Tenant $tenant, int $telegramId, ?string $blockedAt = '2026-10-10 12:00:00'): BotUser
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C']);
        $user->forceFill(['blocked_bot_at' => $blockedAt])->save();

        return $user;
    }

    private function queue(int $status, ?string $description = null): void
    {
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);

        $handler->append(new Response($status, [], json_encode($status === 200
            ? ['ok' => true, 'result' => true]
            : ['ok' => false, 'error_code' => $status, 'description' => $description])));
    }

    /** @return list<array<string, mixed>> what reached Telegram, method included */
    private function probes(): array
    {
        return array_map(
            fn (array $entry) => ['method' => (string) $entry['request']->getUri()] + TelegramRequests::decode($entry['request']),
            $this->fake->getRequestHistory(),
        );
    }

    private function stamped(BotUser $user): bool
    {
        return $user->fresh()->blocked_bot_at !== null;
    }

    public function test_a_dry_run_counts_and_sends_nothing(): void
    {
        $tenant = $this->shop();
        $a = $this->customer($tenant, 501);
        $b = $this->customer($tenant, 502, '2026-10-12 08:00:00');
        $this->customer($tenant, 503, null);

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id])
            ->expectsOutputToContain('customers: 3, stamped «blocked»: 2')
            ->expectsOutputToContain('would probe: 2 customer(s)')
            ->expectsOutputToContain('Dry run: nothing was sent')
            ->assertSuccessful();

        $this->assertSame([], $this->fake->getRequestHistory());
        $this->assertSame([], $this->tokens, 'not even a bot is built on a dry run');
        $this->assertTrue($this->stamped($a));
        $this->assertTrue($this->stamped($b));
    }

    public function test_apply_clears_only_the_customers_the_shops_own_bot_reaches(): void
    {
        $tenant = $this->shop('111:OWN');
        $open = $this->customer($tenant, 601);
        $blocked = $this->customer($tenant, 602);
        $deleted = $this->customer($tenant, 603);
        $unknown = $this->customer($tenant, 604);
        $stranger = $this->customer($tenant, 605);
        $flaky = $this->customer($tenant, 606);
        $this->customer($tenant, 607, null); // reachable already: not probed

        $this->queue(200);
        $this->queue(403, 'Forbidden: bot was blocked by the user');
        $this->queue(403, 'Forbidden: user is deactivated');
        $this->queue(400, 'Bad Request: chat not found');
        $this->queue(403, "Forbidden: bot can't initiate conversation with a user");
        $this->queue(500, 'Internal Server Error');

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->assertSuccessful();

        $probes = $this->probes();
        $this->assertSame([601, 602, 603, 604, 605, 606], array_column($probes, 'chat_id'));
        $this->assertSame(['sendChatAction'], array_values(array_unique(array_column($probes, 'method'))));
        $this->assertSame(['typing'], array_values(array_unique(array_column($probes, 'action'))));
        $this->assertSame(['111:OWN'], array_values(array_unique($this->tokens)), 'only the shop\'s own bot');

        $this->assertFalse($this->stamped($open), 'Telegram said the chat is open');
        foreach ([$blocked, $deleted, $unknown, $stranger, $flaky] as $kept) {
            $this->assertTrue($this->stamped($kept), "#{$kept->telegram_id} keeps its stamp");
        }
    }

    public function test_the_summary_says_why_each_stamp_was_kept(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 701);
        $this->customer($tenant, 702);
        $this->queue(200);
        $this->queue(403, 'Forbidden: bot was blocked by the user');

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->expectsTable(['outcome', 'customers'], [
                ['reachable — stamp cleared', 1],
                ['blocked the bot (kept)', 1],
                ['account deleted (kept)', 0],
                ['chat not found (kept)', 0],
                ['never started the bot (kept)', 0],
                ['other permanent refusal (kept)', 0],
                ['error / no rate slot — not decided (kept)', 0],
            ])
            ->assertSuccessful();
    }

    public function test_another_shops_customers_are_neither_probed_nor_cleared(): void
    {
        $tenant = $this->shop('111:OWN');
        $other = $this->shop('222:OTHER');
        $mine = $this->customer($tenant, 801);
        $theirs = $this->customer($other, 802);
        $sameId = $this->customer($other, 801); // the same person, stamped by the other shop

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->assertSuccessful();

        $this->assertSame([801], array_column($this->probes(), 'chat_id'));
        $this->assertSame(['111:OWN'], array_values(array_unique($this->tokens)));
        $this->assertFalse($this->stamped($mine));
        $this->assertTrue($this->stamped($theirs));
        $this->assertTrue($this->stamped($sameId), 'the other shop\'s stamp on the same person stays');
    }

    public function test_a_suspended_shop_is_refused_and_nothing_is_sent(): void
    {
        $tenant = $this->shop('111:OWN', ['status' => 'suspended']);
        $user = $this->customer($tenant, 901);

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->expectsOutputToContain('is not active')
            ->assertFailed();

        $this->assertSame([], $this->fake->getRequestHistory());
        $this->assertTrue($this->stamped($user));
    }

    public function test_a_reseller_bot_under_a_suspended_seller_is_refused(): void
    {
        $seller = $this->shop('111:SELLER', ['status' => 'suspended']);
        $reseller = $this->shop('333:SUB', ['type' => 'reseller', 'parent_tenant_id' => $seller->id]);
        $user = $this->customer($reseller, 911);

        $this->artisan('bot:recheck-reachability', ['tenant' => $reseller->id, '--apply' => true])
            ->assertFailed();

        $this->assertSame([], $this->fake->getRequestHistory());
        $this->assertTrue($this->stamped($user));
    }

    public function test_since_leaves_older_stamps_alone(): void
    {
        $tenant = $this->shop();
        $old = $this->customer($tenant, 1001, '2026-09-01 10:00:00');
        $recent = $this->customer($tenant, 1002, '2026-10-15 10:00:00');

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true, '--since' => '2026-10-01'])
            ->assertSuccessful();

        $this->assertSame([1002], array_column($this->probes(), 'chat_id'));
        $this->assertTrue($this->stamped($old));
        $this->assertFalse($this->stamped($recent));
    }

    public function test_limit_probes_at_most_that_many(): void
    {
        $tenant = $this->shop();
        $first = $this->customer($tenant, 1101);
        $second = $this->customer($tenant, 1102);
        $third = $this->customer($tenant, 1103);

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true, '--limit' => 2])
            ->assertSuccessful();

        $this->assertSame([1101, 1102], array_column($this->probes(), 'chat_id'));
        $this->assertFalse($this->stamped($first));
        $this->assertFalse($this->stamped($second));
        $this->assertTrue($this->stamped($third));
    }

    public function test_a_revoked_token_stops_the_run_without_judging_anyone(): void
    {
        $tenant = $this->shop();
        $first = $this->customer($tenant, 1201);
        $second = $this->customer($tenant, 1202);
        $this->queue(401, 'Unauthorized');

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->expectsOutputToContain('refused')
            ->assertFailed();

        $this->assertCount(1, $this->probes(), 'stops at the first 401');
        $this->assertTrue($this->stamped($first));
        $this->assertTrue($this->stamped($second));
    }

    public function test_every_probe_waits_for_the_shops_rate_gate(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant, 1301);

        // The shop's bucket is spent for the next few seconds and nobody may wait: no probe fits.
        config(['services.telegram.broadcast_rate' => 28, 'services.telegram.wait_budget' => 0]);
        $now = (int) floor(microtime(true));
        for ($i = 0; $i <= 3; $i++) {
            Cache::put("tgrate:{$tenant->id}:".($now + $i), 1000, 10);
        }

        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--apply' => true])
            ->assertSuccessful();

        $this->assertSame([], $this->fake->getRequestHistory());
        $this->assertTrue($this->stamped($user), 'an undecided probe never clears');
    }

    public function test_an_unknown_shop_or_a_bad_date_is_refused(): void
    {
        $this->artisan('bot:recheck-reachability', ['tenant' => 999_999])->assertFailed();

        $tenant = $this->shop();
        $this->artisan('bot:recheck-reachability', ['tenant' => $tenant->id, '--since' => 'not-a-date'])
            ->assertFailed();
    }
}
