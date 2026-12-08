<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\Fake;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * BotContext — the identity seam Stage 2 hangs off.
 *
 * It replaces two static properties on BotHandlers that hand-rolled a request scope: the resolved
 * BotUser was cached in `$userMemo` and invalidated by comparing update ids, because a static method
 * has nowhere else to keep per-update state. Under Octane those statics outlive the request, so the
 * correctness of every user() call rested on that comparison. A context is created per update and
 * discarded with it, so the cache is a private field — nothing to invalidate, nothing to leak.
 */
class BotContextTest extends TestCase
{
    use RefreshDatabase;

    /** Several tests build more than one shop; slug, token and username are all unique. */
    private int $shops = 0;

    private function tenant(array $branding = []): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop'], $branding),
        ]);
    }

    /** A fake bot that reports a given Telegram id, the way an update would. */
    private function context(Tenant $tenant, int $telegramId = 555): BotContext
    {
        $bot = Nutgram::fake();
        $bot->setRunningMode(new Fake);
        // Nutgram::fake() has no update until one is processed; the context only needs userId(),
        // which the fake resolves from the injected update. Simulate that directly.
        $bot->processUpdate((new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Ali', 'username' => 'ali'],
                'text' => 'hi',
            ],
        ], Update::class));

        return new BotContext($bot, $tenant);
    }

    public function test_the_user_is_resolved_once_and_reused(): void
    {
        $ctx = $this->context($this->tenant());

        $first = $ctx->user();
        $second = $ctx->user();

        $this->assertSame($first, $second, 'The same context must not hit the database twice.');
        $this->assertSame(1, BotUser::count(), 'A second resolution must not create a second row.');
    }

    public function test_a_first_time_visitor_joins_the_default_group(): void
    {
        $tenant = $this->tenant();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'عادی', 'is_default' => true]);

        $this->assertSame($group->id, (int) $this->context($tenant)->user()->group_id);
    }

    public function test_the_new_member_announcement_is_claimable_exactly_once(): void
    {
        // The reason this method exists rather than callers reading wasRecentlyCreated: that flag
        // stays true for the model's lifetime, and user() is called several times per handler — so a
        // caller announcing on it would notify the admins repeatedly for one arrival.
        $ctx = $this->context($this->tenant());

        $this->assertTrue($ctx->claimNewMemberAnnouncement(), 'first sight should be announceable');
        $this->assertFalse($ctx->claimNewMemberAnnouncement(), 'and never again');
        $this->assertFalse($ctx->claimNewMemberAnnouncement());
    }

    public function test_a_returning_visitor_is_never_announced(): void
    {
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'Ali']);

        $this->assertFalse($this->context($tenant)->claimNewMemberAnnouncement());
    }

    public function test_admin_authority_comes_from_the_tenant_branding(): void
    {
        $this->assertTrue($this->context($this->tenant(['admin_ids' => [555]]))->isAdmin());
        $this->assertFalse($this->context($this->tenant(['admin_ids' => [999]]))->isAdmin());
        // Ids are compared numerically — branding written by hand often carries them as strings.
        $this->assertTrue($this->context($this->tenant(['admin_ids' => ['555']]))->isAdmin());
    }

    public function test_a_reseller_sub_bot_resolves_policy_to_its_parent(): void
    {
        $parent = $this->tenant();
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:SUB', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => [],
        ]);

        $ctx = $this->context($sub->fresh());

        $this->assertTrue($ctx->isReseller());
        $this->assertSame($parent->id, $ctx->source()->id, 'catalog and policy belong to the parent seller');
        // A plain seller is its own source.
        $this->assertSame($parent->id, $this->context($parent)->source()->id);
    }

    public function test_forgetting_the_user_forces_a_fresh_read(): void
    {
        $ctx = $this->context($this->tenant());
        $ctx->user();

        BotUser::where('telegram_id', 555)->update(['first_name' => 'Renamed']);
        $this->assertNotSame('Renamed', $ctx->user()->first_name, 'still the cached instance');

        $ctx->forgetUser();
        $this->assertSame('Ali', $ctx->user()->first_name, 'updateOrCreate rewrites the name from the update');
    }
}
