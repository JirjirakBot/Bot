<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The single door every tenant bot comes through.
 *
 * Nothing exercised it before: no test covered the secret comparison, the tenant-active gate or
 * the replay guard, even though this is the one endpoint on the install that is unauthenticated
 * by design and reachable by anyone who guesses a URL. It is also the highest-traffic code path in
 * the system, so a regression here does not degrade one feature — it takes every bot offline.
 */
class WebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    /**
     * One fake PER TOKEN, mirroring production.
     *
     * A single shared fake across every tenant is not what the system does — each shop has its own
     * token, so BotFactory builds each one its own Nutgram, and a bot's handlers close over exactly
     * one tenant. Sharing one instance here made the harness able to do something production cannot,
     * and the cross-tenant test then passed or failed for reasons about the harness rather than the
     * controller.
     *
     * @var array<string, Nutgram>
     */
    private array $fakes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(function (string $token) {
            // The first tenant made in a test keeps `$this->fakeBot`, so the assertions that read it
            // go on working unchanged.
            return $this->fakes[$token] ??= ($this->fakes === [] ? $this->fakeBot : Nutgram::fake());
        });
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
            // A unique token per shop, because the token IS the bot's identity — two tenants sharing
            // one is a state the system cannot reach, and it is what let this harness hand two
            // shops the same Nutgram.
            'currency' => 'IRT', 'bot_token' => '123456:TEST-'.uniqid(), 'bot_username' => 'testbot',
            'webhook_secret' => 'secret-'.uniqid(),
            'branding' => ['admin_ids' => [999]],
        ], $attrs));
    }

    /** @return array<string, mixed> */
    private function update(int $id = 1, int $from = 5001): array
    {
        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'date' => time(),
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Ali'],
                'text' => '/start',
            ],
        ];
    }

    private function deliver(Tenant $tenant, array $update, ?string $secretHeader = null)
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secretHeader ?? $tenant->webhook_secret])
            ->postJson("/bot/webhook/{$tenant->webhook_secret}", $update);
    }

    public function test_a_signed_update_from_telegram_is_accepted(): void
    {
        $tenant = $this->tenant();

        $this->deliver($tenant, $this->update())->assertNoContent();

        // The update really was processed, not merely acknowledged.
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $tenant->id, 'telegram_id' => 5001]);
    }

    /** Nutgram throws on a rich paragraph that is one formatted piece, and the update went with it. */
    public function test_an_update_carrying_a_fully_formatted_rich_message_is_still_processed(): void
    {
        $tenant = $this->tenant();
        $update = $this->update();
        $update['message']['reply_to_message'] = [
            'message_id' => 77, 'date' => time(), 'chat' => $update['message']['chat'],
            'rich_message' => ['blocks' => [['type' => 'paragraph', 'text' => ['type' => 'bold', 'text' => 'Sale']]]],
        ];

        $this->deliver($tenant, $update)->assertNoContent();

        $this->assertDatabaseHas('bot_users', ['tenant_id' => $tenant->id, 'telegram_id' => 5001]);
    }

    /** Telegram dates a message it no longer shows us 0; its buttons must go on editing it. */
    public function test_a_tap_on_a_message_telegram_no_longer_shows_still_edits_that_message(): void
    {
        $tenant = $this->tenant();
        $this->deliver($tenant, $this->update());

        $this->deliver($tenant, ['update_id' => 2, 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'menu:main',
            'from' => ['id' => 5001, 'is_bot' => false, 'first_name' => 'Ali'],
            'message' => ['message_id' => 4321, 'date' => 0, 'chat' => ['id' => 5001, 'type' => 'private']],
        ]])->assertNoContent();

        $edited = array_filter($this->fakeBot->getRequestHistory(), fn (array $r): bool => str_contains((string) $r['request']->getUri(), 'editMessageText')
            && (TelegramRequests::decodeOf($r)['message_id'] ?? null) === 4321);
        $this->assertNotEmpty($edited);
    }

    /** The URL secret alone is not enough: Telegram echoes it back in a header, and both must match. */
    public function test_an_update_without_the_secret_header_is_refused(): void
    {
        $tenant = $this->tenant();

        $this->deliver($tenant, $this->update(), secretHeader: 'wrong-secret')->assertForbidden();

        $this->assertDatabaseMissing('bot_users', ['tenant_id' => $tenant->id, 'telegram_id' => 5001]);
    }

    public function test_an_unknown_webhook_secret_is_a_404(): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'nope'])
            ->postJson('/bot/webhook/no-such-secret', $this->update())
            ->assertNotFound();
    }

    /** A suspended shop must stop serving, not merely stop selling. */
    public function test_a_suspended_tenant_stops_accepting_updates(): void
    {
        $tenant = $this->tenant(['status' => 'suspended']);

        $this->deliver($tenant, $this->update())->assertForbidden();
    }

    /**
     * Telegram re-delivers an update whenever it does not get a prompt 200, so the same update_id
     * can arrive more than once. Processing it twice would run the handler twice — a second
     * purchase, a second wallet movement — so it is claimed exactly once.
     */
    public function test_a_redelivered_update_is_acknowledged_but_not_processed_twice(): void
    {
        $tenant = $this->tenant();

        $this->deliver($tenant, $this->update(id: 77))->assertNoContent();
        $before = count($this->fakeBot->getRequestHistory());

        $this->deliver($tenant, $this->update(id: 77))->assertNoContent();

        $this->assertSame($before, count($this->fakeBot->getRequestHistory()), 'the replay produced no new work');
    }

    /** …while a genuinely different update from the same person is still processed. */
    public function test_a_different_update_id_is_processed_normally(): void
    {
        $tenant = $this->tenant();

        $this->deliver($tenant, $this->update(id: 78))->assertNoContent();
        $before = count($this->fakeBot->getRequestHistory());

        $this->deliver($tenant, $this->update(id: 79))->assertNoContent();

        $this->assertGreaterThan($before, count($this->fakeBot->getRequestHistory()));
    }

    /** The replay key is per tenant, so two bots can carry the same update_id without colliding. */
    public function test_the_replay_guard_does_not_leak_across_tenants(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();

        $this->deliver($a, $this->update(id: 90, from: 6001))->assertNoContent();
        $this->deliver($b, $this->update(id: 90, from: 6002))->assertNoContent();

        $this->assertDatabaseHas('bot_users', ['tenant_id' => $a->id, 'telegram_id' => 6001]);
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $b->id, 'telegram_id' => 6002]);
    }

    /**
     * A request killed mid-run (a deploy restarting the worker) never answers, and Telegram redelivers.
     * An hour-long claim taken BEFORE the run dropped that redelivery, so a Stars payment was spent
     * with nothing built. The claim is short while the run is in flight and long only once it is over.
     */
    public function test_the_replay_claim_is_short_until_the_update_has_been_handled(): void
    {
        $tenant = $this->tenant();
        $writes = [];
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$writes) {
            if (str_starts_with($e->key, 'tg:update:')) {
                $writes[] = $e->seconds;
            }
        });

        $this->deliver($tenant, $this->update(id: 95))->assertNoContent();

        $this->assertCount(2, $writes);
        $this->assertLessThanOrEqual(60, $writes[0], 'the in-flight claim expires soon enough for a redelivery');
        $this->assertSame(3600, $writes[1], 'a handled update stays claimed for the hour');
    }

    /**
     * A handler that throws must still return 200. Telegram retries a non-200 indefinitely, so an
     * error on one update would otherwise become a redelivery loop for that bot.
     */
    public function test_an_unprocessable_update_is_still_acknowledged(): void
    {
        $tenant = $this->tenant();

        // Well-formed JSON in a shape the hydrator cannot turn into an Update.
        $this->deliver($tenant, ['update_id' => 5, 'message' => 'this is not a message object'])
            ->assertNoContent();
    }

    /** Resolution is cached by secret; a rotated secret must not keep working from the cache. */
    public function test_the_tenant_lookup_is_keyed_by_the_secret_it_resolved(): void
    {
        $tenant = $this->tenant();
        $this->deliver($tenant, $this->update(id: 101))->assertNoContent();

        $old = $tenant->webhook_secret;
        $tenant->update(['webhook_secret' => 'rotated-'.uniqid()]);
        Cache::forget('tenant:whsec:'.Tenant::webhookLookup($old));

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $old])
            ->postJson("/bot/webhook/{$old}", $this->update(id: 102))
            ->assertNotFound();
    }

    /**
     * The master switch reaches a customer — the second proof that global middleware is attached.
     *
     * These two tests exist as a pair on purpose. The bug they guard was not «the ban check is
     * wrong»; it was that NO global middleware ran at all, because the controller called
     * processUpdate() instead of run() and so skipped the preflight that attaches them. One gate
     * could fail for its own reasons; two failing together names the mechanism.
     */
    public function test_a_shop_with_the_bot_switched_off_serves_no_customer(): void
    {
        $tenant = $this->tenant(['switches' => ['bot' => false]]);

        $this->deliver($tenant, $this->update(id: 120, from: 7002))->assertNoContent();

        $this->assertStringContainsString('خاموش', $this->sent(), 'the customer is told, not ignored');
        $this->assertStringNotContainsString('menu:buy', $this->sent());
    }

    /** …but an admin still gets in, or a shop switched off could never be switched back on. */
    public function test_an_admin_can_still_reach_a_bot_that_is_switched_off(): void
    {
        $tenant = $this->tenant(['switches' => ['bot' => false]]);

        $this->deliver($tenant, $this->update(id: 121, from: 999))->assertNoContent();

        $this->assertStringNotContainsString('خاموش', $this->sent());
    }

    /** Everything the fake bot sent, as text. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /**
     * A banned customer gets the ban notice, not the menu — enforced before any handler runs.
     *
     * The ban has to be forced past mass assignment. `is_banned` is in BotUser::$guarded, so the
     * `create(['is_banned' => true])` this test used to do banned nobody: it passed because an
     * unbanned stranger's first `/start` does not render «menu:buy` either, which is the least
     * useful reason a test can pass. Asserting the ban NOTICE rather than the absence of a button
     * is what makes it about the gate.
     */
    public function test_a_banned_user_is_stopped_at_the_door(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7001]);
        $user->forceFill(['is_banned' => true])->save();

        $this->deliver($tenant, $this->update(id: 110, from: 7001))->assertNoContent();

        // Read the request BODIES. json_encode() of the history entries serialises the Guzzle
        // objects as `{"request":{},"response":{}}` — no payload in it at all — so the original
        // «assertStringNotContainsString('menu:buy')» was searching an empty haystack and could
        // never have failed, whatever the bot sent.
        $bodies = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $bodies .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        $this->assertStringNotContainsString('menu:buy', $bodies, 'a banned user must not be shown the shop');
        $this->assertStringContainsString('مسدود', $bodies, 'and is told why, rather than met with silence');
    }
}
