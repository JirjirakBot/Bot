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
use App\Services\ShopExport\ShopExporter;
use App\Support\PanelDisplay;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🚫 بدون ایموجی» — a server button with its name alone: the sentinel, who may set it, and every
 * place that reads it back.
 */
class PanelDisplayNoEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const NARROW = 901;   // an admin without the «panels» scope

    private const CUSTOMER = 7002;

    private ?string $exportDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    protected function tearDown(): void
    {
        if ($this->exportDir !== null) {
            File::deleteDirectory($this->exportDir);
        }
        parent::tearDown();
    }

    /** @return array{0:Tenant,1:Panel} */
    private function world(string $slug = 'noemo', array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot',
            'switches' => ['buy_auto_skip' => false],   // these tests read the server list itself
            'branding' => array_merge([
                'name' => 'Shop', 'admin_ids' => [self::ADMIN, self::NARROW],
                'admin_scopes' => [(string) self::NARROW => ['tickets']],
                'trial' => ['gb' => 1, 'days' => 1, 'max' => TrialPolicy::UNLIMITED],
            ], $branding),
        ]);
        foreach ([self::ADMIN, self::NARROW, self::CUSTOMER] as $tid) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $tid, 'first_name' => 'X']);
        }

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

    /** @return list<array<string,mixed>> */
    private function pipeline(Tenant $tenant, array $payload): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = TelegramRequests::decode($r['request']);
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): array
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

    private function say(Tenant $tenant, string $text, int $from = self::ADMIN): array
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function button(array $requests, string $callback): ?array
    {
        foreach ($requests as $r) {
            foreach ((array) ($r['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $button) {
                    if (($button['callback_data'] ?? null) === $callback) {
                        return $button;
                    }
                }
            }
        }

        return null;
    }

    private function texts(array $requests): string
    {
        return implode("\n", array_map(fn (array $r) => (string) ($r['text'] ?? ''), $requests));
    }

    private function hide(Panel $panel): Panel
    {
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['display_emoji' => PanelDisplay::NO_EMOJI])]);

        return $panel->fresh();
    }

    // ── the sentinel ────────────────────────────────────────────────────

    /** Padding or case on the stored value never turns the sentinel into a printed word. */
    public function test_the_sentinel_is_read_the_same_way_however_it_is_stored(): void
    {
        $panel = new Panel;
        $panel->name = 'Germany';

        foreach (['none', ' none ', 'NONE', 'None'] as $stored) {
            $panel->meta = ['display_emoji' => $stored];
            $this->assertTrue(PanelDisplay::hidesEmoji($panel), "«{$stored}» hides the emoji");
            $this->assertNull(PanelDisplay::emoji($panel), "«{$stored}» is not an emoji");
            $this->assertSame('Germany', PanelDisplay::label($panel), "«{$stored}» is never printed on the button");
        }
    }

    /** A server literally named «none», or named with an emoji, is just a name. */
    public function test_the_name_is_never_mistaken_for_the_sentinel(): void
    {
        $panel = new Panel;
        $panel->meta = [];
        $panel->name = 'none';
        $this->assertFalse(PanelDisplay::hidesEmoji($panel));
        $this->assertSame('🖥 none', PanelDisplay::label($panel));

        $panel->meta = ['display_emoji' => PanelDisplay::NO_EMOJI];
        $panel->name = '🇩🇪';
        $this->assertSame('🇩🇪', PanelDisplay::label($panel), 'an emoji-only name stands alone');
    }

    /**
     * With no emoji a name that cleans down to nothing would be an EMPTY button, and Telegram refuses
     * the whole keyboard over one — the test and buy menus would die for every customer.
     */
    public function test_a_name_that_cleans_to_nothing_keeps_the_default_emoji(): void
    {
        $panel = new Panel;
        $panel->meta = ['display_emoji' => PanelDisplay::NO_EMOJI];

        foreach (['', '   ', "\u{200E}", "\u{0007}\t"] as $name) {
            $panel->name = $name;
            $this->assertNotSame('', trim(PanelDisplay::label($panel)), 'a button label is never empty');
            $this->assertStringStartsWith(PanelDisplay::DEFAULT_EMOJI, PanelDisplay::label($panel));
        }
    }

    /** An admin cannot reach the sentinel by typing it: «none» is a word and is asked again. */
    public function test_typing_none_as_the_emoji_is_refused(): void
    {
        [$tenant, $panel] = $this->world();

        foreach (['none', 'NONE', ' none '] as $typed) {
            $this->tap($tenant, "pdemoji:{$panel->id}", self::ADMIN);
            $out = $this->say($tenant, $typed);
            $this->assertStringContainsString('فقط یک ایموجی', $this->texts($out));
            $this->assertArrayNotHasKey('display_emoji', $panel->fresh()->meta ?? []);
        }
    }

    // ── the admin screen ────────────────────────────────────────────────

    /** Hidden: the screen says so, offers an emoji and «🖥» back, and no second «بدون ایموجی». */
    public function test_the_display_screen_in_the_hidden_state(): void
    {
        [$tenant, $panel] = $this->world();
        $this->hide($panel);

        $screen = $this->tap($tenant, "paneldisp:{$panel->id}", self::ADMIN);

        $this->assertSame('Germany', $this->button($screen, "paneldisp:{$panel->id}")['text'], 'the preview is the bare name');
        $this->assertStringContainsString('🚫 بدون ایموجی', $this->texts($screen));
        $this->assertNull($this->button($screen, "pdemojinone:{$panel->id}"), 'already hidden: no button to hide it again');
        $this->assertNotNull($this->button($screen, "pdemojiclear:{$panel->id}"));
        $this->assertSame('😀 انتخاب ایموجی', $this->button($screen, "pdemoji:{$panel->id}")['text']);
    }

    /** Choosing an emoji after hiding replaces the sentinel — the two never coexist. */
    public function test_saving_an_emoji_after_hiding_shows_the_emoji(): void
    {
        [$tenant, $panel] = $this->world();
        $this->tap($tenant, "pdemojinone:{$panel->id}", self::ADMIN);
        $this->assertTrue(PanelDisplay::hidesEmoji($panel->fresh()));

        $this->tap($tenant, "pdemoji:{$panel->id}", self::ADMIN);
        $this->say($tenant, '⚡');

        $panel = $panel->fresh();
        $this->assertFalse(PanelDisplay::hidesEmoji($panel));
        $this->assertSame('⚡ Germany', PanelDisplay::label($panel));

        // …and hiding again from there drops the emoji.
        $this->tap($tenant, "pdemojinone:{$panel->id}", self::ADMIN);
        $this->assertSame('Germany', PanelDisplay::label($panel->fresh()));
    }

    /** Hiding keeps the colour: «بدون ایموجی» is about the emoji only. */
    public function test_hiding_the_emoji_keeps_the_colour_and_reaches_the_customer_lists(): void
    {
        [$tenant, $panel] = $this->world();
        $this->tap($tenant, "pdcolor:danger:{$panel->id}", self::ADMIN);
        $this->tap($tenant, "pdemojinone:{$panel->id}", self::ADMIN);

        $trial = $this->button($this->tap($tenant, 'menu:trial'), "trialpanel:{$panel->id}");
        $this->assertSame('Germany', $trial['text']);
        $this->assertSame('danger', $trial['style']);

        $buy = $this->button($this->tap($tenant, 'menu:buy'), "buyp:{$panel->id}");
        $this->assertSame('Germany', $buy['text']);
        $this->assertSame('danger', $buy['style']);
    }

    /** A server already tested reads «✅ name (تست‌شده)» with or without its emoji, and never «none». */
    public function test_a_tested_server_with_no_emoji_is_still_marked_tested(): void
    {
        [$tenant, $panel] = $this->world();
        $this->hide($panel);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $customer->forceFill(['meta' => TrialPolicy::stamp($customer, $panel->id)])->save();

        $label = (string) ($this->button($this->tap($tenant, 'menu:trial'), "trialpanel:{$panel->id}")['text'] ?? '');

        $this->assertSame('✅ Germany (تست‌شده)', $label);
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_an_admin_without_the_panels_scope_cannot_hide_it(): void
    {
        [$tenant, $panel] = $this->world();

        $out = $this->tap($tenant, "pdemojinone:{$panel->id}", self::NARROW);

        $this->assertFalse(PanelDisplay::hidesEmoji($panel->fresh()));
        $this->assertNotSame('', $this->texts($out), 'the refusal is said, not swallowed');
    }

    public function test_another_shops_admin_cannot_hide_this_shops_panel(): void
    {
        [, $panel] = $this->world();
        [$other] = $this->world('noemo2');

        $out = $this->tap($other, "pdemojinone:{$panel->id}", self::ADMIN);

        $this->assertFalse(PanelDisplay::hidesEmoji($panel->fresh()));
        $this->assertStringContainsString('پیدا نشد', $this->texts($out));
    }

    /** A reseller running their own bot forging the parent's panel id reaches nothing. */
    public function test_a_resellers_bot_cannot_hide_the_parents_panel(): void
    {
        [$parent, $panel] = $this->world();
        $sub = Tenant::create([
            'slug' => 'noemosub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:noemosub', 'bot_username' => 'noemosubbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub', 'admin_ids' => [8800]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8800, 'first_name' => 'R']);

        $this->tap($sub, "pdemojinone:{$panel->id}", 8800);

        $this->assertFalse(PanelDisplay::hidesEmoji($panel->fresh()));
    }

    /** A stale button on a deleted panel, and a forged non-numeric id, are answered and change nothing. */
    public function test_a_stale_tap_on_a_deleted_or_forged_panel(): void
    {
        [$tenant, $panel] = $this->world();
        $id = $panel->id;
        $panel->locations()->delete();
        $panel->delete();

        $out = $this->tap($tenant, "pdemojinone:{$id}", self::ADMIN);
        $this->assertStringContainsString('پیدا نشد', $this->texts($out));

        $out = $this->tap($tenant, 'pdemojinone:abc', self::ADMIN);
        $this->assertStringContainsString('پیدا نشد', $this->texts($out));
    }

    // ── the export ─────────────────────────────────────────────────────

    /** «none» is exported as the sentinel, a real emoji as itself, nothing as null. */
    public function test_the_export_names_each_state_of_the_button_emoji(): void
    {
        [$tenant, $hidden] = $this->world();
        $this->hide($hidden);
        $flag = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'France', 'base_url' => 'http://fr.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
            'meta' => ['display_emoji' => ' 🇫🇷 '],
        ]);
        $plain = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Spain', 'base_url' => 'http://es.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->exportDir = sys_get_temp_dir().'/noemo-export-'.bin2hex(random_bytes(4));
        app(ShopExporter::class)->build($tenant->fresh(), $this->exportDir, 10_000_000);
        $catalog = json_decode((string) file_get_contents($this->exportDir.'/catalog.json'), true, flags: JSON_THROW_ON_ERROR)['catalog'];

        $servers = collect($catalog['servers'])->keyBy('name');
        $this->assertSame(PanelDisplay::NO_EMOJI, $servers['Germany']['button_emoji']);
        $this->assertSame('Germany', $servers['Germany']['display'], 'the label a customer reads has no emoji');
        $this->assertSame('🇫🇷', $servers['France']['button_emoji'], 'trimmed, as the button shows it');
        $this->assertNull($servers['Spain']['button_emoji']);
        $this->assertSame('🖥 Spain', $servers['Spain']['display']);
    }
}
