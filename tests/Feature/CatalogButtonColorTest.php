<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\ReplyNav;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\ButtonColor;
use App\Support\ReplyMenu;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🖌 رنگ دکمه» — a seller colours one plan's or one category's button, and the customer sees it.
 */
class CatalogButtonColorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9101;

    private const CUSTOMER = 9102;

    private Tenant $tenant;

    private Panel $panel;

    private Location $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'cbc', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CBC', 'bot_username' => 'cbcbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $this->node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
    }

    // ── the helper ───────────────────────────────────────────────────────────────────────────

    public function test_only_the_three_telegram_styles_are_kept(): void
    {
        $this->assertSame(Ui::PRIMARY, ButtonColor::normalize('primary'));
        $this->assertSame(Ui::CONFIRM, ButtonColor::normalize('success'));
        $this->assertSame(Ui::DESTRUCTIVE, ButtonColor::normalize('danger'));
        $this->assertNull(ButtonColor::normalize(''));
        $this->assertNull(ButtonColor::normalize('purple'));
        $this->assertNull(ButtonColor::fromKey('none'));
        $this->assertFalse(ButtonColor::fromKey('purple'));
    }

    // ── admin: plan ──────────────────────────────────────────────────────────────────────────

    public function test_the_plan_card_offers_the_picker_and_it_saves_and_clears(): void
    {
        $plan = $this->plan($this->category('A'), 'ویژه');

        $this->assertStringContainsString('pcolor:'.$plan->id, $this->tap('planadv:'.$plan->id, self::ADMIN));
        $picker = $this->tap('pcolor:'.$plan->id, self::ADMIN);
        foreach (['none', 'primary', 'success', 'danger'] as $key) {
            $this->assertStringContainsString("pcolorset:{$plan->id}:{$key}", $picker);
        }

        $this->tap("pcolorset:{$plan->id}:success", self::ADMIN);
        $this->assertSame('success', $plan->fresh()->button_style);

        $this->tap("pcolorset:{$plan->id}:none", self::ADMIN);
        $this->assertNull($plan->fresh()->button_style);
    }

    public function test_a_forged_colour_or_another_shops_plan_is_refused(): void
    {
        $plan = $this->plan($this->category('A'), 'p');
        $other = Tenant::create(['slug' => 'o'.uniqid(), 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $theirCat = Category::create(['tenant_id' => $other->id, 'name' => 'X', 'is_visible' => true]);
        $theirs = Plan::create([
            'tenant_id' => $other->id, 'category_id' => $theirCat->id, 'name' => 'x', 'duration_days' => 30, 'data_limit_gb' => 1,
            'protocols' => ['vless'], 'price_retail' => 1, 'visibility' => 'public', 'is_active' => true,
        ]);

        $this->tap("pcolorset:{$plan->id}:purple", self::ADMIN);
        $this->tap("pcolorset:{$theirs->id}:danger", self::ADMIN);

        $this->assertNull($plan->fresh()->button_style);
        $this->assertNull($theirs->fresh()->button_style);
    }

    public function test_a_customer_cannot_colour_anything(): void
    {
        $plan = $this->plan($this->category('A'), 'p');

        $this->tap("pcolorset:{$plan->id}:danger");

        $this->assertNull($plan->fresh()->button_style);
    }

    // ── admin: category ──────────────────────────────────────────────────────────────────────

    public function test_the_category_card_offers_the_picker_and_a_red_delete(): void
    {
        $cat = $this->category('A');

        $card = $this->tap('acat:'.$cat->id, self::ADMIN);
        $this->assertStringContainsString('catcolor:'.$cat->id, $card);
        $this->assertSame(Ui::DESTRUCTIVE, $this->button($card, 'catdelask:'.$cat->id)['style'] ?? null, 'delete is red like every other destructive button');

        $this->tap("catcolorset:{$cat->id}:primary", self::ADMIN);
        $this->assertSame('primary', $cat->fresh()->button_style);

        $this->tap("catcolorset:{$cat->id}:bogus", self::ADMIN);
        $this->assertSame('primary', $cat->fresh()->button_style);
    }

    // ── what the customer sees ───────────────────────────────────────────────────────────────

    public function test_the_customers_category_and_plan_buttons_carry_the_colour(): void
    {
        $cat = $this->category('A', ['button_style' => 'success']);
        $plain = $this->category('B');
        $hot = $this->plan($cat, 'ویژه', ['button_style' => 'danger']);
        $calm = $this->plan($cat, 'عادی', ['price_retail' => 2000]);
        $this->plan($plain, 'دیگر');

        $cats = $this->tap("buyp:{$this->panel->id}");
        $this->assertSame('success', $this->button($cats, "buypc:{$this->panel->id}:{$cat->id}")['style'] ?? null);
        $this->assertArrayNotHasKey('style', $this->button($cats, "buypc:{$this->panel->id}:{$plain->id}") ?? [], 'no colour unless chosen');

        $plans = $this->tap("buypc:{$this->panel->id}:{$cat->id}");
        $this->assertSame('danger', $this->button($plans, "buypp:{$this->panel->id}:{$hot->id}")['style'] ?? null);
        $this->assertArrayNotHasKey('style', $this->button($plans, "buypp:{$this->panel->id}:{$calm->id}") ?? []);
    }

    public function test_the_bottom_reply_menu_carries_the_colour_too(): void
    {
        ReplyMenu::setEnabled($this->tenant, true);
        $cat = $this->category('A', ['button_style' => 'primary']);
        $this->plan($cat, 'p');

        $bot = Nutgram::fake();
        $bot->processUpdate((new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 1, 'date' => 1000, 'text' => 'hi',
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ], Update::class));

        $keyboard = app(ReplyNav::class)->install(new BotContext($bot, $this->tenant->fresh()), "buyp:{$this->panel->id}");

        $found = null;
        foreach ($keyboard?->keyboard ?? [] as $row) {
            foreach ($row as $button) {
                if (str_contains((string) $button->text, 'A')) {
                    $found = $button;
                }
            }
        }
        $this->assertNotNull($found, 'the reply keyboard lists the category');
        $this->assertSame('primary', $found->style);
    }

    /**
     * A sold-out plan on the bottom keyboard: no colour, «⛔️», as inline.
     *
     * The inline list has always drawn it that way; the reply keyboard listed it as an ordinary buy
     * button, and with a colour a green «buy» on a plan that cannot be bought.
     */
    public function test_a_sold_out_plan_on_the_bottom_menu_is_neither_coloured_nor_a_buy_button(): void
    {
        ReplyMenu::setEnabled($this->tenant, true);
        $cat = $this->category('A');
        $gone = $this->plan($cat, 'تمام‌شده', ['button_style' => 'success', 'stock' => 0]);
        $this->plan($cat, 'موجود', ['button_style' => 'success', 'price_retail' => 2000]);

        $bot = Nutgram::fake();
        $bot->processUpdate((new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 1, 'date' => 1000, 'text' => 'hi',
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ], Update::class));
        $keyboard = app(ReplyNav::class)->install(new BotContext($bot, $this->tenant->fresh()), "buypc:{$this->panel->id}:{$cat->id}");

        $styles = [];
        foreach ($keyboard?->keyboard ?? [] as $row) {
            foreach ($row as $button) {
                $styles[(string) $button->text] = $button->style;
            }
        }
        $soldOut = collect($styles)->filter(fn ($s, $text) => str_contains($text, 'تمام‌شده'));
        $inStock = collect($styles)->filter(fn ($s, $text) => str_contains($text, 'موجود') && ! str_contains($text, 'تمام‌شده'));
        $this->assertCount(1, $soldOut);
        $this->assertStringStartsWith('⛔️', (string) $soldOut->keys()->first());
        $this->assertNull($soldOut->first(), 'a sold-out button is never coloured');
        $this->assertSame('success', $inStock->first());

        $callbacks = ReplyNav::installedCallbacks(BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::CUSTOMER)->first());
        // A sold-out plan is a «⛔️» row on the same server path, not a buy button of its own kind.
        $this->assertContains("buypp:{$this->panel->id}:{$gone->id}", $callbacks);
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function category(string $name, array $attrs = []): Category
    {
        return Category::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => $name, 'is_visible' => true], $attrs));
    }

    private function plan(Category $cat, string $name, array $attrs = []): Plan
    {
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
        $plan->locations()->syncWithoutDetaching([$this->node->id => ['price_delta' => 0]]);

        return $plan;
    }

    /** The inline button carrying this callback, from any request in the output. */
    private function button(string $out, string $callback): ?array
    {
        foreach (explode("\n", $out) as $line) {
            $body = json_decode(trim($line), true);
            if (! is_array($body)) {
                continue;
            }
            $markup = is_string($body['reply_markup'] ?? null) ? json_decode($body['reply_markup'], true) : ($body['reply_markup'] ?? null);
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    if (($button['callback_data'] ?? null) === $callback) {
                        return $button;
                    }
                }
            }
        }

        return null;
    }

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
