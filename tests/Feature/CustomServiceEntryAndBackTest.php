<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «سرویس دلخواه» on a server's own pages (category list and plan list), and a way back from the
 * volume and name steps of its wizard.
 */
class CustomServiceEntryAndBackTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 700;

    private Tenant $tenant;

    private Panel $panel;

    private Location $location;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'cse', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CSE', 'bot_username' => 'csebot', 'webhook_secret' => 'cse',
            'branding' => ['name' => 'Shop', 'price_per_gb' => 1000, 'price_per_day' => 100],
            'switches' => ['custom_service' => true, 'service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'XUI', 'base_url' => 'http://x.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $other = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'd', 'is_visible' => true]);
        foreach ([$this->cat, $other] as $c) {
            Plan::create([
                'tenant_id' => $this->tenant->id, 'category_id' => $c->id, 'name' => 'P'.$c->id,
                'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'ip_limit' => 1,
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ])->locations()->sync([$this->location->id => ['price_delta' => 0]]);
        }
    }

    private function user(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function tap(string $data): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_servers_category_list_offers_the_custom_build_at_that_server(): void
    {
        $out = $this->tap("buyp:{$this->panel->id}");

        $this->assertStringContainsString("buypc:{$this->panel->id}:{$this->cat->id}", $out, 'two categories: the list is drawn');
        $this->assertStringContainsString("custom:loc:{$this->location->id}", $out);
    }

    public function test_the_servers_plan_list_offers_it_too(): void
    {
        $out = $this->tap("buypc:{$this->panel->id}:{$this->cat->id}");

        $this->assertStringContainsString("buypp:{$this->panel->id}:", $out);
        $this->assertStringContainsString("custom:loc:{$this->location->id}", $out);
    }

    public function test_the_category_plan_list_offers_the_shop_wide_entry(): void
    {
        $this->assertStringContainsString('custom:start', $this->tap("cat:{$this->cat->id}"));
    }

    public function test_no_entry_when_the_server_is_off_or_the_shop_switch_is_off(): void
    {
        $this->panel->update(['meta' => ['custom_off' => true]]);
        $this->assertStringNotContainsString('custom:loc:', $this->tap("buyp:{$this->panel->id}"));
        $this->assertStringNotContainsString('custom:loc:', $this->tap("buypc:{$this->panel->id}:{$this->cat->id}"));

        $this->panel->update(['meta' => []]);
        $this->tenant->update(['switches' => ['custom_service' => false, 'service_name' => false]]);
        $this->assertStringNotContainsString('custom:loc:', $this->tap("buyp:{$this->panel->id}"));
        $this->assertStringNotContainsString('custom:start', $this->tap("cat:{$this->cat->id}"));
    }

    public function test_the_volume_step_has_a_back_button_that_leaves_the_wizard(): void
    {
        $out = $this->tap('custom:start');
        $this->assertStringContainsString('wizback', $out);
        $this->assertSame('customgb', $this->user()->meta['awaiting']);

        $this->assertStringContainsString('wizback', $this->type('abc'), 'the retry keeps the way back');

        $this->tap('wizback');
        $this->assertNull($this->user()->meta['awaiting'] ?? null);
    }

    public function test_the_name_step_has_a_back_button_to_the_days_question(): void
    {
        $this->tap('custom:start');
        $this->type('10');
        $out = $this->type('30');
        $this->assertStringContainsString('wizback', $out);
        $this->assertSame('customname', $this->user()->meta['awaiting']);

        $back = $this->tap('wizback');
        $this->assertSame('customdays', $this->user()->meta['awaiting']);
        $this->assertStringContainsString('مدت', $back);
    }
}
