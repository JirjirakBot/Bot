<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «پشتیبانی از نام رنگی پنل در بخش تست» — a server's button colour and emoji, set on its panel card
 * and shown where customers pick a server: the free-test list and the buy list.
 */
class PanelDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function world(string $slug = 'vis'): array
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot',
            'switches' => ['buy_auto_skip' => false],   // these tests read the server list itself
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Germany',
            'base_url' => 'http://'.$slug.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return [$tenant, $panel->fresh()];
    }

    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => [
                'message_id' => 1, 'date' => 1000, 'text' => 's',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text, array $entities = [], int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ] + ($entities === [] ? [] : ['entities' => $entities])]);
    }

    /** The JSON of the button whose callback is `$callback`. */
    private function button(string $out, string $callback): ?array
    {
        foreach (explode("\n", $out) as $line) {
            $json = json_decode($line, true);
            foreach ((array) ($json['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $button) {
                    if (($button['callback_data'] ?? null) === $callback) {
                        return $button;
                    }
                }
            }
        }

        return null;
    }

    public function test_without_settings_the_lists_look_as_before(): void
    {
        [$tenant, $panel] = $this->world();

        $trial = $this->button($this->tap($tenant, 'menu:trial'), "trialpanel:{$panel->id}");
        $this->assertSame('🖥 Germany', $trial['text']);
        $this->assertArrayNotHasKey('style', $trial);
    }

    public function test_the_colour_and_emoji_reach_the_trial_and_buy_lists(): void
    {
        [$tenant, $panel] = $this->world();

        $this->tap($tenant, "pdcolor:success:{$panel->id}", self::ADMIN);
        $this->tap($tenant, "pdemoji:{$panel->id}", self::ADMIN);
        $this->say($tenant, '🇩🇪');

        $meta = $panel->fresh()->meta;
        $this->assertSame('success', $meta['display_color']);
        $this->assertSame('🇩🇪', $meta['display_emoji']);

        $trial = $this->button($this->tap($tenant, 'menu:trial'), "trialpanel:{$panel->id}");
        $this->assertSame('🇩🇪 Germany', $trial['text']);
        $this->assertSame('success', $trial['style']);

        $buy = $this->button($this->tap($tenant, 'menu:buy'), "buyp:{$panel->id}");
        $this->assertSame('🇩🇪 Germany', $buy['text']);
        $this->assertSame('success', $buy['style']);
    }

    public function test_a_premium_emoji_is_kept_as_its_tag(): void
    {
        [$tenant, $panel] = $this->world();

        $this->tap($tenant, "pdemoji:{$panel->id}", self::ADMIN);
        $this->say($tenant, '🔥', [['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => '5368324170671202286']]);

        $this->assertStringContainsString('5368324170671202286', (string) PanelDisplay::emoji($panel->fresh()));
    }

    public function test_text_is_not_an_emoji_and_is_asked_again(): void
    {
        [$tenant, $panel] = $this->world();

        $this->tap($tenant, "pdemoji:{$panel->id}", self::ADMIN);
        $out = $this->say($tenant, 'VIP');

        $this->assertStringContainsString('فقط یک ایموجی', $out);
        $this->assertNull(PanelDisplay::emoji($panel->fresh()));
    }

    public function test_the_emoji_can_be_removed_and_the_colour_cleared(): void
    {
        [$tenant, $panel] = $this->world();
        $panel->update(['meta' => ['display_emoji' => '⚡', 'display_color' => 'danger']]);

        $screen = $this->tap($tenant, "paneldisp:{$panel->id}", self::ADMIN);
        $this->assertStringContainsString("pdemojiclear:{$panel->id}", $screen);

        $this->tap($tenant, "pdemojiclear:{$panel->id}", self::ADMIN);
        $this->tap($tenant, "pdcolor:none:{$panel->id}", self::ADMIN);

        $this->assertNull(PanelDisplay::emoji($panel->fresh()));
        $this->assertNull(PanelDisplay::style($panel->fresh()));
    }

    /** «کاش میشد ایموجی اجباری این بخش رو حذف کنیم» — the 🖥 is no longer forced. */
    public function test_the_seller_can_show_the_name_with_no_emoji_at_all(): void
    {
        [$tenant, $panel] = $this->world();

        $this->assertStringContainsString("pdemojinone:{$panel->id}", $this->tap($tenant, "paneldisp:{$panel->id}", self::ADMIN));
        $this->tap($tenant, "pdemojinone:{$panel->id}", self::ADMIN);

        $panel = $panel->fresh();
        $this->assertTrue(PanelDisplay::hidesEmoji($panel));
        $this->assertNull(PanelDisplay::emoji($panel));
        $this->assertSame((string) $panel->name, PanelDisplay::label($panel));
        $this->assertStringNotContainsString(PanelDisplay::DEFAULT_EMOJI, (string) ($this->button($this->tap($tenant, 'menu:buy'), "buyp:{$panel->id}")['text'] ?? ''));

        // …and «برگرداندن به 🖥» brings the default back.
        $this->tap($tenant, "pdemojiclear:{$panel->id}", self::ADMIN);
        $this->assertStringStartsWith(PanelDisplay::DEFAULT_EMOJI, PanelDisplay::label($panel->fresh()));
    }

    public function test_a_customer_cannot_hide_the_emoji(): void
    {
        [$tenant, $panel] = $this->world();

        $this->tap($tenant, "pdemojinone:{$panel->id}", self::CUSTOMER);

        $this->assertFalse(PanelDisplay::hidesEmoji($panel->fresh()));
    }

    public function test_a_customer_or_another_shop_cannot_change_it(): void
    {
        [$tenant, $panel] = $this->world();
        [$other] = $this->world('other');

        $this->tap($tenant, "pdcolor:danger:{$panel->id}", self::CUSTOMER);
        $this->tap($other, "pdcolor:danger:{$panel->id}", self::ADMIN);

        $this->assertNull(PanelDisplay::style($panel->fresh()));
    }

    public function test_the_panel_card_links_to_the_display_screen(): void
    {
        [$tenant, $panel] = $this->world();

        $this->assertNotNull($this->button($this->tap($tenant, "panelsale:{$panel->id}", self::ADMIN), "paneldisp:{$panel->id}"));
    }
}
