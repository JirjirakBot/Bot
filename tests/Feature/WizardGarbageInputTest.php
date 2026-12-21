<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\TextRouter;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Large;
use ReflectionClass;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * Every typed step the bot can wait on (the TextRouter table), armed for the shop's admin and then
 * given the answers a person actually types wrong: a word where a number goes, zero, a negative,
 * a number too big for any column, an emoji, a wall of text, a link with a space in it.
 *
 * A wizard that throws on bad input leaves the admin looking at a spinner and — worse — with the step
 * still armed, so their next message is swallowed too. The contract checked here is the minimum every
 * step shares: it answers (retry prompt, refusal, or the next screen), never throws, and nothing it
 * says to the person carries SQL, a file path or an exception (WalksBot checks that).
 */
#[Large]
class WizardGarbageInputTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9101;

    private const INPUTS = ['x', '0', '-5', '99999999999999999999', '🔥', "a b\nc", 'https://exa mple.com/ x', '<b>&"\'', '۱۲۳٫۵'];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'garbage', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:GB', 'bot_username' => 'gbbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $panel = Panel::create(['tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1', 'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $node = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'پرو', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '20', 'duration_days' => 30, 'data_limit_gb' => 20, 'price_retail' => 160000, 'is_active' => true, 'visibility' => 'public']);
        $plan->locations()->attach($node->id);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return list<string> */
    private function keys(): array
    {
        $steps = (new ReflectionClass(TextRouter::class))->getReflectionConstant('STEPS')->getValue();

        return array_keys($steps);
    }

    public function test_no_step_throws_on_a_wrong_answer_and_each_one_answers(): void
    {
        $failures = [];
        $silent = [];
        $count = 0;

        foreach ($this->keys() as $key) {
            foreach (self::INPUTS as $input) {
                $count++;
                BotUser::where('telegram_id', self::ADMIN)->update(['meta' => json_encode(['awaiting' => "{$key}:1"])]);
                try {
                    $calls = $this->say($this->tenant, $input, self::ADMIN);
                } catch (Throwable $e) {
                    $failures[] = "{$key} ← ".json_encode($input, JSON_UNESCAPED_UNICODE).': '.get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 160);

                    continue;
                }
                if ($calls === []) {
                    $silent[] = "{$key} ← ".json_encode($input, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        $this->assertGreaterThan(1500, $count);
        $this->assertSame([], array_values(array_unique($failures)), "Steps that threw:\n".implode("\n", array_unique($failures)));
        if (getenv('WIZARD_SILENT_DUMP')) {
            file_put_contents(getenv('WIZARD_SILENT_DUMP'), implode("\n", $silent));
        }
    }
}
