<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\HelpEntries;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The tutorials redesign: FAQ categories as a collection of their own, and each app as a card.
 *
 * What must hold: a question never disappears because its category did (it becomes «بدون دسته»),
 * stable ids survive every move, and the customer's help stays exactly as it was until the shop
 * actually has questions in two groups.
 */
class HelpCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 910;

    private const CUSTOMER = 5010;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "hc{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:HC{$n}", 'bot_username' => "hcbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function categories(Tenant $tenant): array
    {
        return $tenant->fresh()->branding['faq_categories'] ?? [];
    }

    private function faqs(Tenant $tenant): array
    {
        return $tenant->fresh()->branding['faqs'] ?? [];
    }

    // ── categories: the collection ──────────────────────────────────────

    public function test_a_category_is_created_one_field_at_a_time_and_the_colour_is_picked(): void
    {
        $tenant = $this->shop();

        $list = $this->tap($tenant, 'hcats');
        $this->assertStringContainsString('hcatadd', $list, 'the ➕ is always there');

        $this->tap($tenant, 'hcatadd');
        $this->assertSame('hcatname', $this->awaiting());
        $this->type($tenant, 'اتصال');
        $this->assertSame('hcatemoji', $this->awaiting());

        $refused = $this->type($tenant, 'abc');
        $this->assertStringContainsString('ایموجی', $refused);
        $this->assertSame('hcatemoji', $this->awaiting(), 'a word is not an emoji; the step stays armed');

        $picker = $this->type($tenant, '🔌');
        $this->assertStringContainsString('hcatnewcol:success', $picker, 'the colour is a picker');
        $this->assertSame([], $this->categories($tenant), 'nothing written until the last step');

        $this->tap($tenant, 'hcatnewcol:success');

        $category = $this->categories($tenant)[0];
        $this->assertSame(['اتصال', '🔌', Ui::CONFIRM], [$category['name'], $category['emoji'], $category['color']]);
        $this->assertTrue(HelpEntries::isId($category['id']));
    }

    public function test_a_categorys_name_emoji_colour_and_place_are_edited_on_its_card(): void
    {
        $tenant = $this->shop(['faq_categories' => [
            ['id' => 'hcat01', 'name' => 'اول', 'emoji' => '', 'color' => ''],
            ['id' => 'hcat02', 'name' => 'دوم', 'emoji' => '', 'color' => ''],
        ]]);

        $card = $this->tap($tenant, 'hcat:hcat02');
        foreach (['hcatname:hcat02', 'hcatemoji:hcat02', 'hcatcolor:hcat02', 'hcatmv:hcat02:up', 'hcatdelask:hcat02', 'faqnewcat:hcat02'] as $button) {
            $this->assertStringContainsString($button, $card);
        }

        $this->tap($tenant, 'hcatname:hcat02');
        $this->type($tenant, 'دوم تازه');
        $this->tap($tenant, 'hcatemoji:hcat02');
        $this->type($tenant, '📱');
        $this->tap($tenant, 'hcatcolset:hcat02:primary');
        $this->tap($tenant, 'hcatmv:hcat02:up');

        $categories = $this->categories($tenant);
        $this->assertSame(['hcat02', 'hcat01'], array_column($categories, 'id'), 'moved up, ids kept');
        $this->assertSame(['دوم تازه', '📱', Ui::PRIMARY], [$categories[0]['name'], $categories[0]['emoji'], $categories[0]['color']]);
    }

    public function test_deleting_a_category_keeps_its_questions_as_uncategorised(): void
    {
        $tenant = $this->shop([
            'faq_categories' => [['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '', 'color' => '']],
            'faqs' => [['id' => 'hq0001', 'q' => 'س', 'a' => 'پ', 'cat' => 'hcat01'], ['id' => 'hq0002', 'q' => 'س۲', 'a' => 'پ۲']],
        ]);

        $ask = $this->tap($tenant, 'hcatdelask:hcat01');
        $this->assertStringContainsString('بدون دسته', $ask, 'the confirm says where the questions go');
        $this->assertCount(1, $this->categories($tenant), 'asking deletes nothing');

        $this->tap($tenant, 'hcatdel:hcat01');

        $this->assertSame([], $this->categories($tenant));
        $faqs = $this->faqs($tenant);
        $this->assertSame(['hq0001', 'hq0002'], array_column($faqs, 'id'), 'no question lost, ids kept');
        $this->assertArrayNotHasKey('cat', $faqs[0]);
    }

    public function test_a_stranger_cannot_touch_the_categories(): void
    {
        $tenant = $this->shop(['faq_categories' => [['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '', 'color' => '']]]);

        $this->tap($tenant, 'hcatdel:hcat01', self::CUSTOMER);
        $this->tap($tenant, 'hcatadd', self::CUSTOMER);

        $this->assertCount(1, $this->categories($tenant));
        $this->assertNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? null);
    }

    // ── a question's category ───────────────────────────────────────────

    public function test_with_categories_a_new_question_picks_one_first(): void
    {
        $tenant = $this->shop(['faq_categories' => [['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '🔌', 'color' => '']]]);

        $picker = $this->tap($tenant, 'hfaqadd');
        $this->assertStringContainsString('faqnewcat:hcat01', $picker);
        $this->assertStringContainsString('faqnewcat:none', $picker);

        $this->tap($tenant, 'faqnewcat:hcat01');
        $this->type($tenant, 'چطور وصل شوم؟');
        $this->type($tenant, 'این‌طور.');
        $this->tap($tenant, 'faqnewcat:none');
        $this->type($tenant, 'بی‌دسته؟');
        $this->type($tenant, 'بله.');

        $faqs = $this->faqs($tenant);
        $this->assertSame('hcat01', $faqs[0]['cat']);
        $this->assertArrayNotHasKey('cat', $faqs[1], '«بدون دسته» is simply no category');
    }

    public function test_editing_a_questions_text_keeps_its_category_and_moving_it_keeps_its_id(): void
    {
        $tenant = $this->shop([
            'faq_categories' => [['id' => 'hcat01', 'name' => 'الف', 'emoji' => '', 'color' => ''], ['id' => 'hcat02', 'name' => 'ب', 'emoji' => '', 'color' => '']],
            'faqs' => [['id' => 'hq0001', 'q' => 'س', 'a' => 'پ', 'cat' => 'hcat01']],
        ]);

        $this->tap($tenant, 'faqedit:hq0001');
        $this->type($tenant, 'س تازه');
        $this->type($tenant, 'پ تازه');
        $this->assertSame(['hq0001', 'س تازه', 'hcat01'], [$this->faqs($tenant)[0]['id'], $this->faqs($tenant)[0]['q'], $this->faqs($tenant)[0]['cat']]);

        $this->assertStringContainsString('faqmvto:hq0001:hcat02', $this->tap($tenant, 'faqmv:hq0001'));
        $this->tap($tenant, 'faqmvto:hq0001:hcat02');
        $this->assertSame(['hq0001', 'hcat02'], [$this->faqs($tenant)[0]['id'], $this->faqs($tenant)[0]['cat']]);

        $this->tap($tenant, 'faqmvto:hq0001:none');
        $this->assertArrayNotHasKey('cat', $this->faqs($tenant)[0]);
    }

    // ── the customer's help ─────────────────────────────────────────────

    public function test_with_one_group_the_customer_sees_the_questions_directly(): void
    {
        $tenant = $this->shop([
            'faq_categories' => [['id' => 'hcat01', 'name' => 'الف', 'emoji' => '', 'color' => ''], ['id' => 'hcat02', 'name' => 'ب', 'emoji' => '', 'color' => '']],
            // Every question in ONE category — a category screen would be an extra tap for nothing.
            'faqs' => [['id' => 'hq0001', 'q' => 'س۱', 'a' => 'پ', 'cat' => 'hcat01'], ['id' => 'hq0002', 'q' => 'س۲', 'a' => 'پ', 'cat' => 'hcat01']],
        ]);

        $help = $this->tap($tenant, 'menu:help', self::CUSTOMER);

        $this->assertStringContainsString('faq:hq0001', $help);
        $this->assertStringNotContainsString('helpcat:', $help);
    }

    public function test_with_two_groups_the_customer_goes_categories_then_questions_and_back(): void
    {
        $tenant = $this->shop([
            'faq_categories' => [['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '🔌', 'color' => Ui::CONFIRM], ['id' => 'hcat02', 'name' => 'خالی', 'emoji' => '', 'color' => '']],
            'faqs' => [
                ['id' => 'hq0001', 'q' => 'چطور وصل شوم؟', 'a' => 'این‌طور', 'cat' => 'hcat01'],
                // Written before categories existed: «سایر سؤال‌ها», nothing migrated.
                ['id' => 'hq0002', 'q' => 'قدیمی', 'a' => 'پ'],
            ],
        ]);

        $help = $this->tap($tenant, 'menu:help', self::CUSTOMER);
        $this->assertStringContainsString('helpcat:hcat01', $help);
        $this->assertStringContainsString('helpcat:none', $help, 'the legacy question is still reachable');
        $this->assertStringNotContainsString('helpcat:hcat02', $help, 'an empty category is not offered');
        $this->assertStringContainsString('"style":"success"', $help, 'in the colour the seller picked');
        $this->assertStringNotContainsString('faq:hq0001', $help);

        $category = $this->tap($tenant, 'helpcat:hcat01', self::CUSTOMER);
        $this->assertStringContainsString('faq:hq0001', $category);
        $this->assertStringNotContainsString('faq:hq0002', $category);

        $answer = $this->tap($tenant, 'faq:hq0001', self::CUSTOMER);
        $this->assertStringContainsString('این‌طور', $answer);
        $this->assertStringContainsString('helpcat:hcat01', $answer, 'back goes to the question\'s own category');
    }

    public function test_a_category_that_is_gone_falls_back_to_the_help_screen(): void
    {
        $tenant = $this->shop(['faqs' => [['id' => 'hq0001', 'q' => 'س', 'a' => 'پ']]]);

        $body = $this->tap($tenant, 'helpcat:hzzzz9', self::CUSTOMER);

        $this->assertStringContainsString('دیگر سؤالی ندارد', $body);
        $this->assertStringContainsString('faq:hq0001', $body);
    }

    // ── apps ────────────────────────────────────────────────────────────

    public function test_a_new_app_is_offered_a_platform_and_its_card_sets_colour_and_order(): void
    {
        $tenant = $this->shop(['apps' => [['id' => 'happ01', 'name' => 'Old', 'url' => 'https://old.test']]]);

        $this->tap($tenant, 'happadd');
        $this->type($tenant, 'v2rayNG');
        $saved = $this->type($tenant, 'https://ng.test/app.apk');
        $new = $tenant->fresh()->branding['apps'][1]['id'];
        $this->assertStringContainsString("appplatset:{$new}:android", $saved, 'the platform is asked as a tap');

        $this->tap($tenant, "appplatset:{$new}:android");
        $card = $this->tap($tenant, "appcard:{$new}");
        foreach (["appedit:{$new}", "appplat:{$new}", "appcolor:{$new}", "appmv:{$new}:up", "appdelask:{$new}"] as $button) {
            $this->assertStringContainsString($button, $card);
        }
        $this->tap($tenant, "appcolset:{$new}:danger");
        $this->tap($tenant, "appmv:{$new}:up");

        $apps = $tenant->fresh()->branding['apps'];
        $this->assertSame([$new, 'happ01'], array_column($apps, 'id'));
        $this->assertSame(['android', Ui::DESTRUCTIVE], [$apps[0]['platform'], $apps[0]['color']]);

        // Editing its name and link keeps what the wizard does not ask.
        $this->tap($tenant, "appedit:{$new}");
        $this->type($tenant, 'v2rayNG 2');
        $this->type($tenant, 'https://ng.test/2.apk');
        $this->assertSame(['android', Ui::DESTRUCTIVE, 'v2rayNG 2'], [$tenant->fresh()->branding['apps'][0]['platform'], $tenant->fresh()->branding['apps'][0]['color'], $tenant->fresh()->branding['apps'][0]['name']]);
    }

    public function test_the_customer_gets_the_apps_grouped_by_platform_in_their_colours(): void
    {
        $tenant = $this->shop(['apps' => [
            ['id' => 'happ01', 'name' => 'Legacy', 'url' => 'https://legacy.test'],
            ['id' => 'happ02', 'name' => 'Streisand', 'url' => 'https://ios.test', 'platform' => 'ios'],
            ['id' => 'happ03', 'name' => 'NG', 'url' => 'https://android.test', 'platform' => 'android', 'color' => Ui::PRIMARY],
        ]]);

        $help = $this->tap($tenant, 'menu:help', self::CUSTOMER);

        $android = strpos($help, 'android.test');
        $ios = strpos($help, 'ios.test');
        $legacy = strpos($help, 'legacy.test');
        $this->assertTrue($android < $ios && $ios < $legacy, 'Android, then iOS, then the ones with no platform');
        $this->assertStringContainsString('"style":"primary"', $help);
        $this->assertStringContainsString('📥 Legacy', $help, 'an app saved before platforms reads as it did');
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function awaiting(): ?string
    {
        return BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;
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

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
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
