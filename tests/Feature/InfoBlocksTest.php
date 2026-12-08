<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\InfoBlock;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\InfoBlocks;
use App\Support\InvoiceView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Info blocks — FAQ / tip / warning / description / perk cards on a plan and on a category: the
 * admin collection (list, add wizard, view, edit each field, reorder, delete) and what the customer
 * sees (the bot invoice and the mini-app catalogue).
 */
class InfoBlocksTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9301;

    private const CUSTOMER = 9302;

    private const TOKEN = '123456:IB_TOKEN';

    private const EMOJI_ID = '5456140674028019486';

    private Tenant $tenant;

    private Category $category;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'ibshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'ibbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
        $this->category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->category->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function block(array $attrs = []): InfoBlock
    {
        return InfoBlock::create(array_merge([
            'tenant_id' => $this->tenant->id, 'plan_id' => $this->plan->id,
            'type' => 'tip', 'title' => 'نکته', 'body' => 'متن', 'sort_order' => 1,
        ], $attrs));
    }

    // ── the collection ───────────────────────────────────────────────────────────────────────

    public function test_both_cards_offer_the_list_and_the_list_always_has_an_add_button(): void
    {
        $this->assertStringContainsString('ibp:'.$this->plan->id, $this->tap('planadv:'.$this->plan->id));
        $this->assertStringContainsString('ibc:'.$this->category->id, $this->tap('acat:'.$this->category->id));

        $list = $this->tap('ibp:'.$this->plan->id);
        $this->assertStringContainsString('ibpnew:'.$this->plan->id, $list);

        $b = $this->block();
        $list = $this->tap('ibp:'.$this->plan->id);
        $this->assertStringContainsString('ibv:'.$b->id, $list);
        $this->assertStringContainsString('ibdelask:'.$b->id, $list);
    }

    public function test_the_add_wizard_is_type_then_title_then_body_and_keeps_premium_emoji(): void
    {
        $types = $this->tap('ibpnew:'.$this->plan->id);
        foreach (array_keys(InfoBlock::TYPES) as $type) {
            $this->assertStringContainsString('ibtype:'.$type, $types);
        }

        $this->tap('ibtype:faq');
        $this->assertSame('ibtitle:p:'.$this->plan->id, $this->admin()->meta['awaiting'] ?? null);

        $emoji = [['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID]];
        $this->say('🎧 روی آیفون کار می‌کند؟', $emoji);
        $this->assertSame('ibbody:p:'.$this->plan->id, $this->admin()->meta['awaiting'] ?? null);
        $this->say("بله.\nبا اپ Streisand");

        $block = InfoBlock::sole();
        $this->assertSame($this->tenant->id, (int) $block->tenant_id);
        $this->assertSame($this->plan->id, (int) $block->plan_id);
        $this->assertNull($block->category_id);
        $this->assertSame('faq', $block->type);
        $this->assertStringStartsWith('<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji>', $block->title);
        $this->assertSame("بله.\nبا اپ Streisand", $block->body);
        $this->assertArrayNotHasKey('info_wizard', $this->admin()->meta ?? []);
    }

    /**
     * A title within the 80-glyph limit can be far longer than 255 characters once its premium emoji
     * are stored as `<tg-emoji>` tags (~50 characters each). The column was varchar(255), so on MySQL
     * (strict mode) a title with a handful of premium emoji threw «Data too long» at the last step
     * and the block was lost; sqlite does not enforce the length, hence the column-type assertion.
     */
    public function test_a_title_full_of_premium_emoji_fits_the_column(): void
    {
        $this->tap('ibpnew:'.$this->plan->id);
        $this->tap('ibtype:tip');

        $entities = [];
        for ($i = 0; $i < 6; $i++) {
            $entities[] = ['type' => 'custom_emoji', 'offset' => $i * 2, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID];
        }
        $this->say('🎧🎧🎧🎧🎧🎧 نصب روی آیفون', $entities);
        $this->say('متن');

        $block = InfoBlock::sole();
        $this->assertGreaterThan(255, mb_strlen($block->title), 'precondition: stored with the tags');
        $this->assertSame('text', Schema::getColumnType('info_blocks', 'title'), 'a varchar(255) title rejects this on MySQL');
    }

    /** «📋 کپی این پلن» copies every column of the plan — and now its blocks, which live elsewhere. */
    public function test_copying_a_plan_copies_its_blocks_and_leaves_the_originals(): void
    {
        $this->block(['type' => 'faq', 'title' => 'سؤال', 'body' => 'جواب', 'sort_order' => 1]);
        $this->block(['type' => 'warning', 'title' => 'هشدار', 'body' => 'فقط اندروید', 'sort_order' => 2]);

        $this->tap('planclone:'.$this->plan->id);

        $copy = Plan::where('tenant_id', $this->tenant->id)->whereKeyNot($this->plan->id)->sole();
        $this->assertSame(
            [['faq', 'سؤال', 'جواب', 1], ['warning', 'هشدار', 'فقط اندروید', 2]],
            $copy->infoBlocks()->get()->map(fn ($b) => [$b->type, $b->title, $b->body, (int) $b->sort_order])->all(),
        );
        $this->assertTrue($copy->infoBlocks()->get()->every(fn ($b) => (int) $b->tenant_id === $this->tenant->id && $b->category_id === null));
        $this->assertSame(2, $this->plan->infoBlocks()->count(), 'the original keeps its own');
    }

    public function test_a_category_gets_its_own_blocks(): void
    {
        $this->tap('ibcnew:'.$this->category->id);
        $this->tap('ibtype:warning');
        $this->say('فقط اندروید');
        $this->say('روی iOS پشتیبانی نمی‌شود');

        $block = InfoBlock::sole();
        $this->assertSame($this->category->id, (int) $block->category_id);
        $this->assertNull($block->plan_id);
        $this->assertSame('warning', $block->type);
    }

    public function test_every_step_is_cancelable_back_to_the_list(): void
    {
        $router = app(CancelRouter::class);
        foreach (['ibtype', 'ibtitle', 'ibbody'] as $step) {
            $this->assertSame('ibp:12', $router->destination("{$step}:p:12", true));
            $this->assertSame('ibc:7', $router->destination("{$step}:c:7", true));
        }
        $this->assertSame('ibv:5', $router->destination('ibedtitle:5', true));
        $this->assertTrue($router->handles('ibp:12'));
        $this->assertTrue($router->handles('ibv:5'));

        $this->tap('ibpnew:'.$this->plan->id);
        $this->tap('ibtype:tip');
        $out = $this->tap('cancel');
        $this->assertSame(0, InfoBlock::count());
        $this->assertStringContainsString('ibpnew:'.$this->plan->id, $out, 'cancel lands on the list');
    }

    public function test_typing_at_the_type_step_shows_the_buttons_again(): void
    {
        $this->tap('ibpnew:'.$this->plan->id);

        $out = $this->say('نکته');

        $this->assertStringContainsString('ibtype:tip', $out);
        $this->assertSame('ibtype:p:'.$this->plan->id, $this->admin()->meta['awaiting'] ?? null);
    }

    public function test_a_title_too_long_is_refused_and_the_step_stays_armed(): void
    {
        $this->tap('ibpnew:'.$this->plan->id);
        $this->tap('ibtype:tip');
        $this->say(str_repeat('ا', InfoBlock::MAX_TITLE + 1));

        $this->assertSame('ibtitle:p:'.$this->plan->id, $this->admin()->meta['awaiting'] ?? null);
        $this->assertSame(0, InfoBlock::count());
    }

    public function test_each_field_can_be_edited_from_the_view(): void
    {
        $b = $this->block();

        $view = $this->tap('ibv:'.$b->id);
        foreach (["ibet:{$b->id}", "ibetitle:{$b->id}", "ibebody:{$b->id}", "ibdelask:{$b->id}"] as $cb) {
            $this->assertStringContainsString($cb, $view);
        }

        $this->tap("ibsett:{$b->id}:perk");
        $this->tap("ibsett:{$b->id}:bogus");
        $this->assertSame('perk', $b->fresh()->type);

        $this->tap('ibetitle:'.$b->id);
        $this->say('عنوان تازه');
        $this->assertSame('عنوان تازه', $b->fresh()->title);

        $this->tap('ibebody:'.$b->id);
        $this->say("خط اول\nخط دوم");
        $this->assertSame("خط اول\nخط دوم", $b->fresh()->body);
    }

    public function test_blocks_reorder(): void
    {
        $a = $this->block(['title' => 'A', 'sort_order' => 1]);
        $b = $this->block(['title' => 'B', 'sort_order' => 2]);

        $this->tap('ibdown:'.$a->id);

        $this->assertSame(['B', 'A'], $this->plan->infoBlocks()->pluck('title')->all());

        $this->tap('ibup:'.$a->id);
        $this->assertSame(['A', 'B'], $this->plan->infoBlocks()->pluck('title')->all());
    }

    public function test_delete_asks_first_then_removes(): void
    {
        $b = $this->block();

        $ask = $this->tap('ibdelask:'.$b->id);
        $this->assertStringContainsString('ibdel:'.$b->id, $ask);
        $this->assertNotNull($b->fresh());

        $this->tap('ibdel:'.$b->id);
        $this->assertNull($b->fresh());
    }

    public function test_another_shops_block_and_plan_are_out_of_reach(): void
    {
        $other = Tenant::create(['slug' => 'o'.uniqid(), 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $cat = Category::create(['tenant_id' => $other->id, 'name' => 'X', 'is_visible' => true]);
        $theirPlan = Plan::create([
            'tenant_id' => $other->id, 'category_id' => $cat->id, 'name' => 'x', 'duration_days' => 30,
            'data_limit_gb' => 1, 'protocols' => ['vless'], 'price_retail' => 1, 'visibility' => 'public', 'is_active' => true,
        ]);
        $theirs = InfoBlock::create(['tenant_id' => $other->id, 'plan_id' => $theirPlan->id, 'type' => 'tip', 'title' => 't', 'body' => 'b']);

        $this->tap('ibdel:'.$theirs->id);
        $this->tap("ibsett:{$theirs->id}:warning");
        $body = $this->tap('ibpnew:'.$theirPlan->id);

        $this->assertNotNull($theirs->fresh());
        $this->assertSame('tip', $theirs->fresh()->type);
        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_customer_cannot_touch_blocks(): void
    {
        $b = $this->block();

        $this->tap('ibdel:'.$b->id, self::CUSTOMER);

        $this->assertNotNull($b->fresh());
    }

    public function test_deleting_the_plan_takes_its_blocks_with_it(): void
    {
        $this->block();

        Plan::whereKey($this->plan->id)->delete();   // a builder delete — the FK does the work

        $this->assertSame(0, InfoBlock::count());
    }

    public function test_the_cap_per_owner_holds(): void
    {
        for ($i = 0; $i < InfoBlock::MAX_PER_OWNER; $i++) {
            $this->block(['sort_order' => $i]);
        }

        $out = $this->tap('ibpnew:'.$this->plan->id);

        $this->assertStringContainsString('حداکثر', $out);
        $this->assertArrayNotHasKey('info_wizard', $this->admin()->meta ?? []);
    }

    // ── what the customer sees ───────────────────────────────────────────────────────────────

    public function test_the_invoice_shows_plan_then_category_blocks_escaped_and_folded(): void
    {
        $this->block(['type' => 'faq', 'title' => 'A & <B>', 'body' => 'پاسخ']);
        InfoBlock::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category->id, 'type' => 'warning', 'title' => 'هشدار دسته', 'body' => 'متن دسته']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->admin()->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ]);

        $text = InvoiceView::text($order);

        $this->assertStringContainsString('<blockquote expandable>', $text);
        $this->assertStringContainsString('A &amp; &lt;B&gt;', $text, 'seller text is escaped in an HTML message');
        $this->assertLessThan(strpos($text, 'هشدار دسته'), strpos($text, 'A &amp;'), 'the plan comes before its category');
    }

    public function test_a_long_list_is_held_to_the_budget_and_says_what_was_left_out(): void
    {
        for ($i = 0; $i < InfoBlock::MAX_PER_OWNER; $i++) {
            $this->block(['title' => "عنوان {$i}", 'body' => str_repeat('متن طولانی ', 70), 'sort_order' => $i]);
        }

        $html = InfoBlocks::invoiceHtml($this->plan->fresh());

        $this->assertLessThan(InfoBlocks::BUDGET + 400, mb_strlen(strip_tags($html)));
        $this->assertStringContainsString('مورد دیگر', $html);
        $this->assertStringContainsString('…', $html, 'a long body is cut, and says so');
    }

    public function test_a_cut_never_lands_inside_a_premium_emoji_tag(): void
    {
        $tag = '<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji>';
        $this->block(['body' => str_repeat('س', InfoBlocks::BODY_CUT - 1).$tag.str_repeat('س', 50)]);

        $html = InfoBlocks::invoiceHtml($this->plan->fresh());

        $this->assertSame(substr_count($html, '<tg-emoji'), substr_count($html, '</tg-emoji>'));
    }

    public function test_the_mini_app_catalogue_carries_the_blocks_as_plain_text(): void
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $this->plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);
        $this->block(['type' => 'faq', 'title' => '<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji> <script>x</script>', 'body' => 'پاسخ']);
        InfoBlock::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category->id, 'type' => 'perk', 'title' => 'مزیت', 'body' => 'سریع']);

        $res = $this->postJson("/app/{$this->tenant->slug}/api/catalog", ['initData' => $this->initData(self::CUSTOMER)]);

        $res->assertOk();
        $cat = $res->json('panels.0.categories.0');
        $this->assertSame('perk', $cat['blocks'][0]['type']);
        $plan = $cat['plans'][0];
        $this->assertSame('faq', $plan['blocks'][0]['type']);
        $this->assertSame('🎧 <script>x</script>', $plan['blocks'][0]['title'], 'glyph instead of the tag; escaping is the page\'s job');
    }

    public function test_the_mini_app_shows_category_and_plan_names_without_the_emoji_tag(): void
    {
        // The bot renders `<tg-emoji>` as a premium emoji; the page printed the tag itself.
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $this->plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);
        $tag = '<tg-emoji emoji-id="'.self::EMOJI_ID.'">🔥</tg-emoji>';
        $this->category->update(['name' => $tag.' ویژه']);
        $this->plan->update(['name' => $tag.' ۵۰ گیگ']);

        $cat = $this->postJson("/app/{$this->tenant->slug}/api/catalog", ['initData' => $this->initData(self::CUSTOMER)])
            ->assertOk()->json('panels.0.categories.0');

        $this->assertSame('🔥 ویژه', $cat['name']);
        $this->assertSame('🔥 ۵۰ گیگ', $cat['plans'][0]['name']);
    }

    public function test_the_mini_app_escapes_every_block_field_it_renders(): void
    {
        $js = file_get_contents(resource_path('js/miniapp-v2/flow-buy.js'));

        // The plan's own blocks, then its category's, reach the details sheet through one renderer…
        $this->assertStringContainsString('(pl.blocks || []).concat(x.cat.blocks || [])', $js);
        $this->assertStringContainsString('infoNotes(blocks)', $js);
        // …whose every field goes through a Note component PARAMETER (Title/Body are escaped by the component),
        // never through `_html`, which is the one way to inject markup.
        preg_match('/const infoNotes = .*?\n/s', $js, $renderer);
        $this->assertNotEmpty($renderer, 'the info-block renderer is gone');
        $this->assertStringContainsString('Title: [b.icon, b.title || b.label]', $renderer[0]);
        $this->assertStringContainsString('Body: fmt.text(b.body)', $renderer[0]);
        $this->assertStringNotContainsString('_html', $renderer[0], 'a block field would reach the page unescaped');
        $this->assertStringNotContainsString('innerHTML', $renderer[0]);
        // Bloom/PlanInformation: a FAQ is its own tinted card (the blue one), told apart from a tip or a warning.
        $this->assertStringContainsString("faq: 'Sky'", $js, 'a FAQ has lost its own card');
        // …and the component escapes what it is given.
        $this->assertStringContainsString('esc(p[k] == null ? d : p[k])', file_get_contents(resource_path('js/miniapp-v2/components.js')));
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->first();
    }

    private function initData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(string $text, array $entities = []): string
    {
        $message = [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ];
        if ($entities !== []) {
            $message['entities'] = $entities;
        }

        return $this->dispatch(['message' => $message]);
    }
}
