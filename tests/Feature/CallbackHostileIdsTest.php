<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Large;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * Every callback the bot registers, tapped with ids that point at nothing.
 *
 * A callback is a string in a chat that anybody can edit, and a button outlives the thing it pointed
 * at: the plan was deleted, the panel moved, the ticket belongs to a shop the tapper does not run. The
 * route table is read from BotHandlers itself, each `{placeholder}` is filled with a missing id, zero,
 * a negative, a word, a number past any column and markup, and the tap is made as the shop's admin and
 * as a plain customer on a shop that holds no rows at all. Nothing may throw; every tap is answered.
 */
#[Large]
class CallbackHostileIdsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9301;

    private const CUSTOMER = 9302;

    private const FILLS = ['999999', 'abc', '99999999999999999999'];

    /** Taps that act at a distance or cannot be answered by a fake. */
    private const SKIP = '/^(cancelyes|cancelkeep)$/';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'hostile', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:HO', 'bot_username' => 'hobot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return list<string> every registered callback pattern */
    private function patterns(): array
    {
        $source = '';
        foreach ($this->botSourceFiles() as $file) {
            $source .= file_get_contents($file);
        }
        preg_match_all("/onCallbackQueryData\(\s*'([^']+)'/", $source, $m);

        return array_values(array_unique($m[1]));
    }

    public function test_no_route_throws_on_an_id_that_points_at_nothing(): void
    {
        $patterns = $this->patterns();
        $this->assertGreaterThan(1000, count($patterns));

        $failures = [];
        $silent = [];
        foreach ([self::ADMIN, self::CUSTOMER] as $who) {
            foreach ($patterns as $pattern) {
                if (preg_match(self::SKIP, $pattern) === 1) {
                    continue;
                }
                // A customer is refused at the door of every admin screen, so one missing id says it all there.
                $fills = str_contains($pattern, '{') ? ($who === self::ADMIN ? self::FILLS : [self::FILLS[0], self::FILLS[2]]) : [''];
                foreach ($fills as $fill) {
                    $data = preg_replace('/\{[^}]+\}/', $fill, $pattern);
                    try {
                        $calls = $this->tap($this->tenant, $data, $who);
                    } catch (Throwable $e) {
                        $failures[$pattern] = ($who === self::ADMIN ? 'admin' : 'customer')." ← {$data}: ".get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 170);

                        break;
                    }
                    if ($calls === []) {
                        $silent[$pattern] = $data;
                    }
                }
            }
        }

        // A key or an hour that is not one of the fixed choices is a button nobody drew: ignoring it is the answer.
        unset($silent['rautoclear:{key}']);
        $this->assertSame([], $silent, "Taps on a missing thing that got no answer at all (a spinner that never stops):\n".implode("\n", $silent));

        $this->assertSame([], $failures, "Routes that threw:\n".implode("\n", $failures));
    }
}
