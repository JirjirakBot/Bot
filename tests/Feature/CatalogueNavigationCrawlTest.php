<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * Walks the catalogue the way a person does — every button, from the shop's front doors — and
 * fails on anything a person would hit: a tap that throws, a tap nobody answers, a screen with no way
 * back, a button that points at something «not found» the moment after it was drawn.
 *
 * The static checks in BotUiIntegrityTest prove a handler EXISTS for a callback; this proves the
 * handler, given the data a real shop has, draws a screen that leads somewhere. One shop holds every
 * shape the catalogue can take: VPN categories with and without duration tabs, a hidden category, an
 * inactive plan, a product group with an inner category, hand-delivered products with an order form,
 * a stocked pool, a sold-out pool, a dollar-priced product, and a hidden product category.
 */
class CatalogueNavigationCrawlTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8801;

    private const CUSTOMER = 8802;

    /** Taps that would spend money, delete, or end the walk somewhere else entirely. */
    private const SKIP = '/(del|clr|clear|remove|rm|reject|approve|refund|pay|wallet|card|crypto|stars|gw|gateway|broadcast|send|clone|toggle|import|export|confirm|ok:|ok$|reset|wipe|purge|restore|logout|ban|migrate)/i';

    private const MAX_TAPS = 2500;

    /** Out of the catalogue: tapped if a screen offers them, never walked further. */
    private const LEAVES = '/^(cancel|menu:(?!buy$|store$)|ordrep|ticket|report|trial|account|invite|support|help|admin:(?!cats$|plans$|manual$))/';

    /** The roots: reached by a back button, never walked from (they lead out of the catalogue). */
    private const ROOTS = ['menu:main', 'admin:menu', 'admin:home', 'admin', 'admin:vpn', 'admin:catalog', 'admin:digital', 'menu:start'];

    private Tenant $tenant;

    /** @var array<int, string> ids the seed made that a customer must never be shown */
    private array $hiddenNames = [];

    protected function setUp(): void
    {
        parent::setUp();

        PlatformSetting::put('usd_irt_rate', '100000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        PlatformSetting::put('usd_irt_rate_source', 'nobitex');

        $this->tenant = Tenant::create([
            'slug' => 'crawl', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CRAWL', 'bot_username' => 'crawlbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['service_name' => false, 'buy_auto_skip' => false, 'virtual_services' => true, 'sales' => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust', 'username' => 'cust']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);

        // ── VPN ──
        $tabs = $this->category('پرو', ['intro' => 'مناسب گیم']);
        $this->vpn($tabs, '20 گیگ', 30, 160000, $node);
        $this->vpn($tabs, '60 گیگ', 60, 420000, $node);
        $this->vpn($tabs, 'پلن خاموش', 30, 99000, $node, ['is_active' => false]);
        $this->hiddenNames[] = 'پلن خاموش';
        $single = $this->category('اقتصادی', ['subtitle' => 'حجم محدود']);
        $this->vpn($single, '10 گیگ', 30, 90000, $node);
        $hiddenVpn = $this->category('دسته مخفی وی‌پی‌ان', ['is_visible' => false]);
        $this->vpn($hiddenVpn, 'پلن دسته مخفی', 30, 50000, $node);
        $this->hiddenNames[] = 'دسته مخفی وی‌پی‌ان';

        // ── Digital ──
        $group = $this->category('هوش مصنوعی', ['kind' => 'product', 'intro' => 'ابزارهای هوش مصنوعی']);
        $inner = $this->category('ChatGPT', ['kind' => 'product', 'parent_id' => $group->id, 'intro' => 'اشتراک رسمی']);
        $formPlan = $this->product($inner, 'ChatGPT Plus', ['price_currency' => 'USD', 'price_foreign' => 25, 'price_retail' => 2500000]);
        PlanField::create(['tenant_id' => $this->tenant->id, 'plan_id' => $formPlan->id, 'key' => 'email', 'label' => 'ایمیل', 'type' => 'email', 'is_required' => true, 'sort_order' => 1]);
        PlanField::create(['tenant_id' => $this->tenant->id, 'plan_id' => $formPlan->id, 'key' => 'pass', 'label' => 'رمز', 'type' => 'text', 'is_required' => true, 'sort_order' => 2]);
        $this->product($group, 'Gemini Pro', []);

        $pool = $this->category('اکانت آماده', ['kind' => 'product']);
        $stocked = $this->product($pool, 'اسپاتیفای', []);
        ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $stocked->id, 'config' => 'code-1']);
        $this->product($pool, 'نتفلیکس ناموجود', []);
        $this->product($pool, 'محصول خاموش', ['is_active' => false]);
        $this->hiddenNames[] = 'محصول خاموش';

        $tg = $this->category('تلگرام', ['kind' => 'product']);
        $stars = $this->category('استارز', ['kind' => 'product', 'parent_id' => $tg->id]);
        $starsPlan = $this->product($stars, '۵۰ استارز', []);
        PlanField::create(['tenant_id' => $this->tenant->id, 'plan_id' => $starsPlan->id, 'key' => 'to', 'label' => 'یوزرنیم گیرنده', 'type' => 'tg_username', 'is_required' => true, 'sort_order' => 1]);

        $hiddenProducts = $this->category('دسته محصول مخفی', ['kind' => 'product', 'is_visible' => false]);
        $this->product($hiddenProducts, 'محصول دسته مخفی', []);
        $this->hiddenNames[] = 'دسته محصول مخفی';
    }

    public function test_every_customer_button_from_the_buy_doors_leads_somewhere(): void
    {
        $report = $this->crawl(['menu:buy', 'menu:store', 'buyproducts'], self::CUSTOMER);

        $this->assertSame([], $report['errors'], "Taps that threw:\n".implode("\n", $report['errors']));
        $this->assertSame([], $report['silent'], "Taps nobody answered:\n".implode("\n", $report['silent']));
        $this->assertSame([], $report['deadEnds'], "Screens with no way back:\n".implode("\n", $report['deadEnds']));
        $this->assertSame([], $report['stale'], "Fresh buttons that answered «not found»:\n".implode("\n", $report['stale']));
        $this->assertSame([], $report['leaks'], "Hidden or inactive items shown to a customer:\n".implode("\n", $report['leaks']));
        $this->assertGreaterThan(10, $report['taps'], 'the walk actually walked');
    }

    public function test_every_admin_catalogue_button_leads_somewhere(): void
    {
        $report = $this->crawl(['admin:cats', 'admin:plans', 'admin:manual'], self::ADMIN);

        $this->assertSame([], $report['errors'], "Taps that threw:\n".implode("\n", $report['errors']));
        $this->assertSame([], $report['silent'], "Taps nobody answered:\n".implode("\n", $report['silent']));
        $this->assertSame([], $report['deadEnds'], "Screens with no way back:\n".implode("\n", $report['deadEnds']));
        $this->assertSame([], $report['stale'], "Fresh buttons that answered «not found»:\n".implode("\n", $report['stale']));
        $this->assertGreaterThan(30, $report['taps'], 'the walk actually walked');
    }

    // ── the walker ───────────────────────────────────────────────────────

    /**
     * @param  list<string>  $starts
     * @return array{taps:int, errors:list<string>, silent:list<string>, deadEnds:list<string>, stale:list<string>, leaks:list<string>}
     */
    private function crawl(array $starts, int $from): array
    {
        $queue = array_map(fn (string $s) => [$s, '(start)'], $starts);
        $seen = array_fill_keys($starts, true);
        $report = ['taps' => 0, 'visited' => [], 'errors' => [], 'silent' => [], 'deadEnds' => [], 'stale' => [], 'leaks' => []];

        while ($queue !== [] && $report['taps'] < self::MAX_TAPS) {
            [$data, $parent] = array_shift($queue);
            if (in_array($data, self::ROOTS, true)) {
                continue;
            }
            $report['taps']++;
            $report['visited'][] = $data;

            try {
                $requests = $this->tap($data, $from);
            } catch (Throwable $e) {
                $report['errors'][] = "{$data} (from {$parent}): ".get_class($e).': '.mb_substr($e->getMessage(), 0, 200);

                continue;
            }

            if ($requests === []) {
                $report['silent'][] = "{$data} (from {$parent})";

                continue;
            }

            foreach ($requests as [$method, $body]) {
                if ($method === 'answerCallbackQuery' && ($body['show_alert'] ?? false)
                    && preg_match('/پیدا نشد|قدیمی|دیگر وجود ندارد/u', (string) ($body['text'] ?? '')) === 1) {
                    $report['stale'][] = "{$data} (from {$parent}): ".($body['text'] ?? '');
                }

                $keyboard = $body['reply_markup']['inline_keyboard'] ?? null;
                if (! in_array($method, ['editMessageText', 'sendMessage', 'editMessageReplyMarkup', 'editMessageCaption', 'sendPhoto'], true)) {
                    continue;
                }

                $text = (string) ($body['text'] ?? $body['caption'] ?? '');
                $labels = [];
                $callbacks = [];
                foreach ((array) $keyboard as $row) {
                    foreach ((array) $row as $button) {
                        $labels[] = (string) ($button['text'] ?? '');
                        if (isset($button['callback_data'])) {
                            $callbacks[] = (string) $button['callback_data'];
                        }
                    }
                }

                if ($from === self::CUSTOMER) {
                    foreach ($this->hiddenNames as $hidden) {
                        if (str_contains($text, $hidden) || str_contains(implode('|', $labels), $hidden)) {
                            $report['leaks'][] = "{$data} shows «{$hidden}»";
                        }
                    }
                }

                // A screen is a dead end when nothing on it leads back up: no «🔙», «🏠», «❌ لغو»,
                // «بازگشت» or menu button. A message with no keyboard at all is a notice, not a screen.
                if ($keyboard !== null && $callbacks !== [] && preg_match(self::LEAVES, $data) !== 1) {
                    $hasBack = (bool) array_filter($labels, fn (string $l) => preg_match('/🔙|🏠|❌|✖️|بازگشت|لغو|انصراف|منوی اصلی|↩️/u', $l) === 1);
                    if (! $hasBack) {
                        $report['deadEnds'][] = "{$data} (from {$parent}) → «".mb_substr(strtok($text, "\n") ?: '', 0, 60).'»';
                    }
                }

                foreach (preg_match(self::LEAVES, $data) === 1 ? [] : $callbacks as $next) {
                    if (isset($seen[$next]) || preg_match(self::SKIP, $next) === 1) {
                        continue;
                    }
                    $seen[$next] = true;
                    $queue[] = [$next, $data];
                }
            }
        }

        foreach (['errors', 'silent', 'deadEnds', 'stale', 'leaks'] as $k) {
            $report[$k] = array_values(array_unique($report[$k]));
        }
        if (getenv('CRAWL_DUMP')) {
            file_put_contents(getenv('CRAWL_DUMP').'-'.$from.'.json', json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return $report;
    }

    /** @return list<array{0:string, 1:array<string,mixed>}> */
    private function tap(string $data, int $from): array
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
                    'message_id' => 1, 'date' => 1000, 'text' => 'x',
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $path = $r['request']->getUri()->getPath();
                $out[] = [basename($path), TelegramRequests::decode($r['request'])];
            }
        }

        return $out;
    }

    // ── seed helpers ─────────────────────────────────────────────────────

    private function category(string $name, array $attrs = []): Category
    {
        return Category::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => $name, 'is_visible' => true], $attrs));
    }

    private function vpn(Category $cat, string $name, int $days, int $price, Location $node, array $attrs = []): Plan
    {
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => $days, 'data_limit_gb' => 50, 'price_retail' => $price,
            'is_active' => true, 'visibility' => 'public',
        ], $attrs));
        $plan->locations()->attach($node->id);

        return $plan;
    }

    private function product(Category $cat, string $name, array $attrs = []): Plan
    {
        return Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
            'is_manual' => true, 'kind' => 'product', 'protocols' => ['manual'],
        ], $attrs));
    }
}
