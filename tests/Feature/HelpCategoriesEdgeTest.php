<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The FAQ categories against the data real shops already have: a long uncategorised FAQ from the
 * previous release, more categories than one screen holds, and premium emoji in a category's name.
 */
class HelpCategoriesEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 920;

    private const CUSTOMER = 5020;

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'hce', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:HCE', 'bot_username' => 'hcebot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** @return list<array{q: string, a: string}> the previous release's shape: no id, no cat */
    private static function legacyFaqs(int $n): array
    {
        return array_map(fn (int $i) => ['q' => "سؤال {$i}", 'a' => "پاسخ {$i}"], range(1, $n));
    }

    public function test_the_previous_releases_help_still_renders_for_the_customer_untouched(): void
    {
        $tenant = $this->shop([
            'faqs' => self::legacyFaqs(3),
            'apps' => [['name' => 'v2rayNG', 'url' => 'https://ng.test'], ['name' => 'no link']],
        ]);

        $help = $this->tap($tenant, 'menu:help', self::CUSTOMER);

        // Positional refs until the admin list stamps ids; nothing is written by a customer's read.
        $this->assertStringContainsString('"callback_data":"faq:0"', $help);
        $this->assertStringContainsString('"callback_data":"faq:2"', $help);
        $this->assertStringNotContainsString('helpcat:', $help);
        $this->assertStringContainsString('📥 v2rayNG', $help);
        $this->assertStringNotContainsString('no link', $help, 'an app with no link is not a button');
        $this->assertArrayNotHasKey('id', $tenant->fresh()->branding['faqs'][0]);

        $answer = $this->tap($tenant, 'faq:1', self::CUSTOMER);
        $this->assertStringContainsString('پاسخ 2', $answer);
    }

    /**
     * A shop with a long FAQ from before categories creates its first category and opens «بدون دسته»
     * to sort its questions into it. Every one of them has to be reachable there — the 21st question
     * onwards used to be cut off with «۲۰ سؤال اول نشان داده شده است», so it could never be moved.
     */
    public function test_every_uncategorised_question_can_be_reached_to_move_it(): void
    {
        $tenant = $this->shop([
            'faq_categories' => [['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '', 'color' => '']],
            'faqs' => self::legacyFaqs(25),
        ]);

        $first = $this->tap($tenant, 'hcat:none');
        $ids = array_column($tenant->fresh()->branding['faqs'], 'id');
        $this->assertCount(25, $ids);
        $this->assertStringContainsString("faqmv:{$ids[0]}", $first);
        $this->assertStringNotContainsString("faqmv:{$ids[24]}", $first, 'one page at a time');
        $this->assertStringContainsString('hcatq:none:1', $first, 'with a pager to the rest');
        $this->assertLessThanOrEqual(100, substr_count($first, '"text"'));

        $last = $this->tap($tenant, 'hcatq:none:2');
        $this->assertStringContainsString("faqmv:{$ids[24]}", $last);

        $this->tap($tenant, "faqmv:{$ids[24]}");
        $this->tap($tenant, "faqmvto:{$ids[24]}:hcat01");
        $this->assertSame('hcat01', $tenant->fresh()->branding['faqs'][24]['cat']);
    }

    public function test_more_categories_than_one_screen_are_paged_for_the_admin(): void
    {
        $categories = array_map(fn (int $i) => ['id' => 'hc'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'name' => "دسته {$i}", 'emoji' => '', 'color' => ''], range(1, 60));
        $tenant = $this->shop(['faq_categories' => $categories]);

        $first = $this->tap($tenant, 'hcats');

        // Two buttons a category: sixty of them on one keyboard was 120 buttons, which Telegram refuses whole.
        $this->assertLessThanOrEqual(100, substr_count($first, '"callback_data"'));
        $this->assertStringContainsString('hcat:hc0001', $first);
        $this->assertStringContainsString('hcatadd', $first, 'the ➕ heads every page');
        $this->assertStringContainsString('hcatlist:1', $first);

        $last = $this->tap($tenant, 'hcatlist:5');
        $this->assertStringContainsString('hcat:hc0060', $last);
        $this->assertStringContainsString('hcatadd', $last);
        $this->assertStringContainsString('hcat:none', $last);

        // A stale or hand-made page number lands on a real page.
        $this->assertStringContainsString('hcat:hc0060', $this->tap($tenant, 'hcatlist:99'));
    }

    /** One button a category, so the two pickers broke at ~97 categories — paged like the list. */
    public function test_the_new_question_and_move_pickers_are_paged_too(): void
    {
        $categories = array_map(fn (int $i) => ['id' => 'hc'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'name' => "دسته {$i}", 'emoji' => '', 'color' => ''], range(1, 110));
        $tenant = $this->shop(['faq_categories' => $categories, 'faqs' => [['id' => 'hq0001', 'q' => 'س', 'a' => 'پ']]]);

        $new = $this->tap($tenant, 'hfaqadd');
        $this->assertLessThanOrEqual(100, substr_count($new, '"callback_data"'));
        $this->assertStringContainsString('faqnewcat:hc0001', $new);
        $this->assertStringContainsString('faqnewcat:none', $new, '«بدون دسته» on every page');
        $this->assertStringContainsString('faqnewpg:1', $new);
        $last = $this->tap($tenant, 'faqnewpg:10');
        $this->assertStringContainsString('faqnewcat:hc0110', $last);
        $this->tap($tenant, 'faqnewcat:hc0110');
        $this->assertSame(['cat' => 'hc0110'], BotUser::where('telegram_id', self::ADMIN)->first()->meta['help_wizard']);

        $move = $this->tap($tenant, 'faqmv:hq0001');
        $this->assertLessThanOrEqual(100, substr_count($move, '"callback_data"'));
        $this->assertStringContainsString('faqmvpg:hq0001:1', $move);
        $this->assertStringContainsString('faqmvto:hq0001:none', $move);
        $page = $this->tap($tenant, 'faqmvpg:hq0001:10');
        $this->assertStringContainsString('faqmvto:hq0001:hc0110', $page);
        $this->tap($tenant, 'faqmvto:hq0001:hc0110');
        $this->assertSame('hc0110', $tenant->fresh()->branding['faqs'][0]['cat']);
    }

    public function test_the_customer_pages_through_categories_and_comes_back_to_the_right_page(): void
    {
        $categories = [];
        $faqs = [];
        foreach (range(1, 12) as $i) {
            $id = 'hc'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $categories[] = ['id' => $id, 'name' => "دسته {$i}", 'emoji' => '', 'color' => ''];
            $faqs[] = ['id' => 'hq'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'q' => "سؤال {$i}", 'a' => "پاسخ {$i}", 'cat' => $id];
        }
        $tenant = $this->shop(['faq_categories' => $categories, 'faqs' => $faqs]);

        $page1 = $this->tap($tenant, 'menu:help', self::CUSTOMER);
        $this->assertStringContainsString('helpcat:hc0001', $page1);
        $this->assertStringNotContainsString('helpcat:hc0012', $page1);
        $this->assertStringContainsString('helppg:1', $page1);

        $page2 = $this->tap($tenant, 'helppg:1', self::CUSTOMER);
        $this->assertStringContainsString('helpcat:hc0012', $page2);

        $category = $this->tap($tenant, 'helpcat:hc0012', self::CUSTOMER);
        $this->assertStringContainsString('faq:hq0012', $category);
        $this->assertStringContainsString('"callback_data":"helppg:1"', $category, 'back to the page the category is on');

        $answer = $this->tap($tenant, 'faq:hq0012', self::CUSTOMER);
        $this->assertStringContainsString('"callback_data":"helpcat:hc0012"', $answer);
    }

    public function test_a_premium_emoji_category_name_is_never_cut_through_its_tag(): void
    {
        $tag = PremiumEmoji::tag('5368324170671202286', '🔌');
        $name = str_repeat('راه‌اندازی ', 6);
        $tenant = $this->shop([
            'faq_categories' => [
                ['id' => 'hcat01', 'name' => $name.$tag, 'emoji' => $tag, 'color' => ''],
                ['id' => 'hcat02', 'name' => 'دیگر', 'emoji' => '', 'color' => ''],
            ],
            'faqs' => [['id' => 'hq0001', 'q' => 'س', 'a' => 'پ', 'cat' => 'hcat01'], ['id' => 'hq0002', 'q' => 'س۲', 'a' => 'پ', 'cat' => 'hcat02']],
        ]);

        foreach ([$this->tap($tenant, 'menu:help', self::CUSTOMER), $this->tap($tenant, 'hcats')] as $screen) {
            foreach ($this->buttonTexts($screen) as $label) {
                // Either whole tags or none: a label ending in «<tg-emoji emoji-id="53» is printed raw.
                $this->assertSame(substr_count($label, '<tg-emoji'), substr_count($label, '</tg-emoji>'), $label);
            }
        }
        $this->assertStringContainsString('"callback_data":"helpcat:hcat01"', $this->tap($tenant, 'menu:help', self::CUSTOMER));
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @return list<string> */
    private function buttonTexts(string $out): array
    {
        $labels = [];
        foreach (explode("\n", trim($out)) as $line) {
            $body = json_decode($line, true) ?: [];
            $markup = is_string($body['reply_markup'] ?? null) ? json_decode($body['reply_markup'], true) : ($body['reply_markup'] ?? []);
            foreach ((array) ($markup['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $button) {
                    $labels[] = (string) ($button['text'] ?? '');
                }
            }
        }

        return $labels;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            }
        }

        return $out;
    }
}
