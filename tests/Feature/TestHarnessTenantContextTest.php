<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * The harness itself: a test update runs inside its tenant's context, the way the webhook runs it,
 * and a job it queues runs outside, the way Horizon runs it.
 *
 * Pinned because the failure it guards is silent. Without the context the BelongsToTenant scope
 * filters nothing, so a reseller sub-bot's read of its parent's scoped rows that forgot
 * acrossTenants() passes every test and returns nothing in production — which is how the reseller
 * order form shipped without its questions. If this goes red, the other two hundred bot tests have
 * quietly stopped testing tenant isolation.
 */
class TestHarnessTenantContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_bare_process_update_runs_inside_the_tenant_it_was_registered_for(): void
    {
        $tenant = $this->tenant('shop');
        $seen = $this->contextsDuring(fn () => $this->dispatch($tenant, preflight: false));

        $this->assertNotEmpty($seen, 'the /start handler queried nothing — the probe is not probing');
        $this->assertSame([$tenant->id], array_values(array_unique($seen)), 'every query of the update ran in its tenant');
        $this->assertNull(TenantContext::currentId(), 'and the context ends with the update');
    }

    public function test_through_preflight_the_global_middleware_runs_inside_it_too(): void
    {
        $tenant = $this->tenant('shop');
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'U', 'is_banned' => true]);

        // A banned user: the ban gate — a GLOBAL middleware — answers and nothing else runs, so
        // every query seen is the middleware's own.
        $seen = $this->contextsDuring(fn () => $this->dispatch($tenant, preflight: true));

        $this->assertNotEmpty($seen);
        $this->assertSame([$tenant->id], array_values(array_unique($seen)));
    }

    public function test_a_sub_bot_runs_in_its_own_tenant_not_its_parents(): void
    {
        $parent = $this->tenant('parent');
        $sub = $this->tenant('sub', ['type' => 'reseller', 'parent_tenant_id' => $parent->id]);

        $seen = $this->contextsDuring(fn () => $this->dispatch($sub, preflight: false));

        $this->assertSame([$sub->id], array_values(array_unique($seen)));
    }

    public function test_a_screen_driven_directly_runs_inside_the_tenant(): void
    {
        $tenant = $this->tenant('shop');
        $bot = Nutgram::fake();
        $probe = new class
        {
            public ?int $seen = null;

            public function show($context): void
            {
                $this->seen = TenantContext::currentId();
            }
        };
        app()->instance($probe::class, $probe);

        $this->onScreen($probe::class, 'show', $bot, $tenant);

        $this->assertSame($tenant->id, $probe->seen);
    }

    public function test_a_queued_job_runs_outside_any_tenant_like_a_horizon_worker(): void
    {
        $tenant = $this->tenant('shop');
        $seen = 'not run';

        TenantContext::for($tenant, function () use (&$seen) {
            dispatch(function () {
                cache()->put('probe', TenantContext::currentId() ?? 'none');
            });
        });
        $seen = cache()->get('probe');

        $this->assertSame('none', $seen);
    }

    /** @return list<int|null> the tenant context in force at every query $work ran */
    private function contextsDuring(\Closure $work): array
    {
        $seen = [];
        DB::listen(function () use (&$seen) {
            $seen[] = TenantContext::currentId();
        });
        $work();

        return $seen;
    }

    private function dispatch(Tenant $tenant, bool $preflight): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        if ($preflight) {
            $method = new ReflectionMethod(Nutgram::class, 'preflight');
            $method->setAccessible(true);
            $method->invoke($bot);
        }
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1, 2_000_000_000),
            'message' => [
                'message_id' => 1, 'date' => time(), 'text' => '/start',
                'chat' => ['id' => 4242, 'type' => 'private'],
                'from' => ['id' => 4242, 'is_bot' => false, 'first_name' => 'U'],
                'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
            ],
        ], Update::class));
    }

    private function tenant(string $slug, array $extra = []): Tenant
    {
        return Tenant::create($extra + [
            'slug' => $slug, 'name' => $slug, 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:{$slug}", 'bot_username' => "{$slug}bot",
            'branding' => ['name' => $slug, 'admin_ids' => [1]],
        ]);
    }
}
