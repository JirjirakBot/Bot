<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\PlanScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📝 توضیح همهٔ پلن‌ها» on a category's card — one description written to every plan on the shelf.
 *
 * What matters most is the blast radius: exactly this category's plans of exactly this shop, and only
 * after the seller has confirmed the count. Everything else is the plan card's own rule, reused.
 */
class CategoryPlanDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7301;

    private const CUSTOMER = 7302;

    private int $shops = 0;

    private function shop(string $type = 'seller', array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "cpd{$n}".uniqid(), 'name' => 'Shop', 'type' => $type, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:CPD{$n}", 'bot_username' => "cpdbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function category(Tenant $tenant, string $name, string $kind = 'vpn'): Category
    {
        return Category::create(['tenant_id' => $tenant->id, 'name' => $name, 'is_visible' => true, 'kind' => $kind]);
    }

    private function plan(Tenant $tenant, Category $category, string $name, ?string $description = null): Plan
    {
        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            'description' => $description,
        ]);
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
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function admin(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** @return array<int, ?string> plan id => description */
    private function descriptions(Plan ...$plans): array
    {
        return collect($plans)->mapWithKeys(fn (Plan $p) => [$p->id => $p->fresh()->description])->all();
    }

    // ── the write ────────────────────────────────────────────────────────

    public function test_the_card_offers_it_and_the_write_reaches_every_plan_of_this_category_only(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'یک‌ماهه');
        $other = $this->category($tenant, 'سه‌ماهه');
        $a = $this->plan($tenant, $shelf, '۲۰ گیگ');
        $b = $this->plan($tenant, $shelf, '۵۰ گیگ', 'قدیمی');
        $elsewhere = $this->plan($tenant, $other, 'دیگر', 'دست نزن');

        // Another shop with a category of its own — same shape, must not be touched.
        $rival = $this->shop();
        $rivalPlan = $this->plan($rival, $this->category($rival, 'یک‌ماهه'), 'رقیب', 'مال رقیب');
        // …and a row of the other shop's that points at THIS category id (a reseller copy, a bad
        // import): only the tenant column keeps it out, so that column has to be in the WHERE.
        $stray = Plan::create([
            'tenant_id' => $rival->id, 'category_id' => $shelf->id, 'name' => 'stray',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1,
            'visibility' => 'public', 'is_active' => true, 'description' => 'مال رقیب',
        ]);

        $card = $this->tap($tenant, "acat:{$shelf->id}");
        $this->assertStringContainsString("catdescask:{$shelf->id}", $card);
        $this->assertStringContainsString("catdescclrask:{$shelf->id}", $card, 'one plan has a description to clear');

        $prompt = $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->assertStringContainsString('۲', $prompt, 'the prompt says how many plans it reaches');
        $this->assertSame("catdesced:{$shelf->id}", $this->admin($tenant)->fresh()->meta['awaiting'] ?? null);

        $confirm = $this->type($tenant, "تحویل فوری\nپشتیبانی ۲۴ ساعته");
        $this->assertStringContainsString("catdescok:{$shelf->id}", $confirm);
        $this->assertStringContainsString('۱', $confirm, 'says how many existing descriptions get replaced');

        // Typing alone writes nothing — the overwrite waits for the confirmation.
        $this->assertSame([$a->id => null, $b->id => 'قدیمی'], $this->descriptions($a, $b));

        $done = $this->tap($tenant, "catdescok:{$shelf->id}");
        $this->assertStringContainsString("acat:{$shelf->id}", $done, 'back to the category');

        $text = "تحویل فوری\nپشتیبانی ۲۴ ساعته";
        $this->assertSame([$a->id => $text, $b->id => $text], $this->descriptions($a, $b), 'line breaks kept');
        $this->assertSame('دست نزن', $elsewhere->fresh()->description, 'another category untouched');
        $this->assertSame('مال رقیب', $rivalPlan->fresh()->description, 'another shop untouched');
        $this->assertSame('مال رقیب', $stray->fresh()->description, "another shop's row on this category id untouched");

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'category.plans_description_set')->firstOrFail();
        $this->assertSame(2, $log->changes['plans']);
        // What was overwritten is kept, so a regretted write can be put back by hand.
        $this->assertSame([$b->id], array_map('intval', array_keys($log->changes['replaced'])));
        $this->assertSame(['قدیمی'], array_values($log->changes['replaced']));

        $this->assertArrayNotHasKey('catdesc_wizard', $this->admin($tenant)->fresh()->meta ?? []);
    }

    /** The seller asked from the plan card, so the shortcut is there too. */
    public function test_the_plan_card_offers_the_whole_category_shortcut(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'یک ماهه');
        $plan = $this->plan($tenant, $category, '۳۰ گیگ');

        $this->assertStringContainsString("catdescask:{$category->id}", $this->tap($tenant, "planadv:{$plan->id}"));
    }

    public function test_a_repeated_confirmation_writes_nothing_more(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->type($tenant, 'اول');
        $this->tap($tenant, "catdescok:{$shelf->id}");
        $plan->update(['description' => 'دستی بعدی']);

        // The old confirmation is still in the chat; tapping it again must not replay the text.
        $out = $this->tap($tenant, "catdescok:{$shelf->id}");

        $this->assertStringContainsString('معتبر نیست', $out);
        $this->assertSame('دستی بعدی', $plan->fresh()->description);
    }

    public function test_a_text_held_for_one_category_cannot_be_confirmed_onto_another(): void
    {
        $tenant = $this->shop();
        $a = $this->category($tenant, 'A');
        $b = $this->category($tenant, 'B');
        $pa = $this->plan($tenant, $a, 'pa');
        $pb = $this->plan($tenant, $b, 'pb', 'مال B');

        $this->tap($tenant, "catdescask:{$a->id}");
        $this->type($tenant, 'برای A');
        $this->tap($tenant, "catdescok:{$b->id}");   // forged: the id of a different shelf

        $this->assertSame('مال B', $pb->fresh()->description);
        $this->assertNull($pa->fresh()->description);
    }

    public function test_an_empty_or_dash_answer_is_asked_again_rather_than_clearing_the_shelf(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $out = $this->type($tenant, '-');

        $this->assertStringContainsString('خالی', $out);
        $this->assertStringNotContainsString('catdescok:', $out);
        $this->assertSame("catdesced:{$shelf->id}", $this->admin($tenant)->fresh()->meta['awaiting'] ?? null, 'still armed');
        $this->assertSame('بماند', $plan->fresh()->description);
    }

    public function test_long_text_is_clamped_by_the_plan_cards_own_limit(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->type($tenant, str_repeat('ب', 900));
        $this->tap($tenant, "catdescok:{$shelf->id}");

        $this->assertSame(600, mb_strlen((string) $plan->fresh()->description));
    }

    /** Exactly the limit is kept whole; one past it is clamped — and the confirmation says so. */
    public function test_the_limit_is_exact_and_a_longer_text_is_announced_as_clamped(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $confirm = $this->type($tenant, str_repeat('ب', 600));
        $this->assertStringNotContainsString('✂️', $confirm, 'exactly 600 is not cut');
        $this->tap($tenant, "catdescok:{$shelf->id}");
        $this->assertSame(600, mb_strlen((string) $plan->fresh()->description));

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $confirm = $this->type($tenant, str_repeat('ج', 600).'د');
        $this->assertStringContainsString('✂️', $confirm, 'the seller hears that the end is not kept');
        $this->tap($tenant, "catdescok:{$shelf->id}");
        $this->assertSame(str_repeat('ج', 600), $plan->fresh()->description);
    }

    /** A message of nothing but invisible characters is empty, not an invisible paragraph on every invoice. */
    public function test_invisible_only_text_is_asked_again(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');

        foreach (["\u{00A0}\u{00A0}", "\u{200C}", "\u{200B}\n\u{FEFF}"] as $blank) {
            $this->tap($tenant, "catdescask:{$shelf->id}");
            $out = $this->type($tenant, $blank);
            $this->assertStringContainsString('خالی', $out);
            $this->assertStringNotContainsString('catdescok:', $out);
        }
        $this->assertSame('بماند', $plan->fresh()->description);
        $this->assertNull(PlanScreen::typedDescription("\u{00A0}-\u{200C}"), 'a dash wrapped in invisibles is still the dash');
    }

    /**
     * What is typed is stored as typed: «—» and «ـ» are text (only the bare «-» means «none» on a
     * single plan, and that is refused here), HTML-special characters are not mangled, inner
     * whitespace and line breaks survive.
     */
    public function test_dashes_and_markup_characters_are_text(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p');

        foreach (['—', 'ـ', "<b>تست</b> & <i>\n  سطر دوم"] as $text) {
            $this->tap($tenant, "catdescask:{$shelf->id}");
            $this->assertStringContainsString("catdescok:{$shelf->id}", $this->type($tenant, $text), $text);
            $this->tap($tenant, "catdescok:{$shelf->id}");
            $this->assertSame($text, $plan->fresh()->description);
        }
    }

    /** An old «✅ بله» for another shelf, still in the chat, must not throw away the text pending here. */
    public function test_a_stale_confirmation_for_another_category_leaves_the_pending_text_alone(): void
    {
        $tenant = $this->shop();
        $a = $this->category($tenant, 'A');
        $b = $this->category($tenant, 'B');
        $pa = $this->plan($tenant, $a, 'pa');
        $this->plan($tenant, $b, 'pb');

        $this->tap($tenant, "catdescask:{$a->id}");
        $this->type($tenant, 'برای A');
        $this->tap($tenant, "catdescok:{$b->id}");   // the old confirmation of an earlier run on B

        $this->assertSame(['category' => $a->id, 'text' => 'برای A'], $this->admin($tenant)->fresh()->meta['catdesc_wizard'] ?? null);
        $this->tap($tenant, "catdescok:{$a->id}");
        $this->assertSame('برای A', $pa->fresh()->description, 'the real confirmation still works');
    }

    /** Plans that left or joined the shelf between the prompt and the confirm: the write follows the shelf as it is. */
    public function test_the_write_follows_the_shelf_at_confirm_time(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $other = $this->category($tenant, 'B');
        $stays = $this->plan($tenant, $shelf, 'stays');
        $leaves = $this->plan($tenant, $shelf, 'leaves', 'قبلی');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->assertStringContainsString('روی ۲', $this->type($tenant, 'جدید'));
        $leaves->update(['category_id' => $other->id]);
        $joins = $this->plan($tenant, $shelf, 'joins');

        $done = $this->tap($tenant, "catdescok:{$shelf->id}");

        $this->assertStringContainsString('۲', $done, 'the count reported is the count written');
        $this->assertSame('جدید', $stays->fresh()->description);
        $this->assertSame('جدید', $joins->fresh()->description);
        $this->assertSame('قبلی', $leaves->fresh()->description, 'moved away before the confirm');
    }

    /** A reseller's own bot: no shortcut on the plan card, no prompt, and a forged bag writes nothing. */
    public function test_the_plan_card_shortcut_is_only_where_it_can_work(): void
    {
        $parent = $this->shop();
        $sub = $this->shop('reseller');
        $sub->update(['parent_tenant_id' => $parent->id]);
        $shelf = $this->category($sub, 'A');
        $plan = $this->plan($sub, $shelf, 'p', 'بماند');

        $this->assertStringNotContainsString('catdescask:', $this->tap($sub, "aplan:{$plan->id}"));
        $this->tap($sub, "catdescask:{$shelf->id}");
        $this->assertArrayNotHasKey('awaiting', $this->admin($sub)->fresh()->meta ?? []);

        $this->admin($sub)->update(['meta' => ['catdesc_wizard' => ['category' => $shelf->id, 'text' => 'هک']]]);
        $this->tap($sub, "catdescok:{$shelf->id}");
        $this->tap($sub, "catdescclrok:{$shelf->id}");
        $this->assertSame('بماند', $plan->fresh()->description);
    }

    public function test_an_empty_category_is_refused_up_front(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'خالی');

        $card = $this->tap($tenant, "acat:{$shelf->id}");
        $this->assertStringNotContainsString('catdescask:', $card, 'nothing to write to, no button');

        $out = $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->assertStringContainsString('ندارد', $out);
        $this->assertArrayNotHasKey('awaiting', $this->admin($tenant)->fresh()->meta ?? []);
    }

    // ── cancel ───────────────────────────────────────────────────────────

    public function test_cancelling_the_prompt_returns_to_the_category_and_writes_nothing(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $out = $this->tap($tenant, 'cancel');

        $this->assertStringContainsString("catdescask:{$shelf->id}", $out, 'back on the category card');
        $this->assertArrayNotHasKey('awaiting', $this->admin($tenant)->fresh()->meta ?? []);
        $this->assertSame('بماند', $plan->fresh()->description);
    }

    public function test_declining_the_confirmation_drops_the_text_and_writes_nothing(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $this->type($tenant, 'جدید');
        $out = $this->tap($tenant, "catdescno:{$shelf->id}");

        $this->assertStringContainsString("catdescask:{$shelf->id}", $out, 'back on the category card');
        $this->assertArrayNotHasKey('catdesc_wizard', $this->admin($tenant)->fresh()->meta ?? []);

        // …and the confirmation left in the chat is dead now.
        $this->tap($tenant, "catdescok:{$shelf->id}");
        $this->assertSame('بماند', $plan->fresh()->description);
    }

    // ── clear ────────────────────────────────────────────────────────────

    public function test_clear_all_asks_first_then_empties_only_this_categorys_descriptions(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $other = $this->category($tenant, 'B');
        $a = $this->plan($tenant, $shelf, 'a', 'یک');
        $b = $this->plan($tenant, $shelf, 'b', 'دو');
        $c = $this->plan($tenant, $shelf, 'c');
        $keep = $this->plan($tenant, $other, 'k', 'بماند');

        $ask = $this->tap($tenant, "catdescclrask:{$shelf->id}");
        $this->assertStringContainsString("catdescclrok:{$shelf->id}", $ask);
        $this->assertStringContainsString('۲', $ask, 'states how many descriptions go');
        $this->assertSame('یک', $a->fresh()->description, 'asking deletes nothing');

        $this->tap($tenant, "catdescclrok:{$shelf->id}");

        $this->assertSame([$a->id => null, $b->id => null, $c->id => null], $this->descriptions($a, $b, $c));
        $this->assertSame('بماند', $keep->fresh()->description);
        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'category.plans_description_cleared')->firstOrFail();
        $this->assertSame(2, $log->changes['plans']);

        $card = $this->tap($tenant, "acat:{$shelf->id}");
        $this->assertStringNotContainsString('catdescclrask:', $card, 'nothing left to clear, no button');
    }

    // ── who may ──────────────────────────────────────────────────────────

    public function test_a_customer_cannot_write_or_clear(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C', 'meta' => [
            // Even with a bag forged into their own meta.
            'catdesc_wizard' => ['category' => $shelf->id, 'text' => 'هک'],
        ]]);

        $this->tap($tenant, "catdescask:{$shelf->id}", self::CUSTOMER);
        $this->tap($tenant, "catdescok:{$shelf->id}", self::CUSTOMER);
        $this->tap($tenant, "catdescclrok:{$shelf->id}", self::CUSTOMER);

        $this->assertSame('بماند', $plan->fresh()->description);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $this->assertArrayNotHasKey('awaiting', $customer->meta ?? []);
    }

    public function test_another_shops_admin_cannot_reach_this_shops_category_by_id(): void
    {
        $victim = $this->shop();
        $shelf = $this->category($victim, 'A');
        $plan = $this->plan($victim, $shelf, 'p', 'بماند');

        $attacker = $this->shop();
        $this->plan($attacker, $this->category($attacker, 'X'), 'x');

        $out = $this->tap($attacker, "catdescask:{$shelf->id}");
        $this->assertStringContainsString('پیدا نشد', $out);

        // A bag pointing at the victim's category, confirmed from the attacker's own bot.
        $this->admin($attacker)->update(['meta' => ['catdesc_wizard' => ['category' => $shelf->id, 'text' => 'هک']]]);
        $this->tap($attacker, "catdescok:{$shelf->id}");
        $this->tap($attacker, "catdescclrok:{$shelf->id}");

        $this->assertSame('بماند', $plan->fresh()->description);
    }

    public function test_an_admin_without_the_catalog_scope_is_refused_even_mid_flow(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $plan = $this->plan($tenant, $shelf, 'p', 'بماند');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        // Narrowed to support after the step was armed.
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [(string) self::ADMIN => ['support']]])]);
        $tenant->refresh();

        $out = $this->type($tenant, 'جدید');
        $this->assertStringNotContainsString('catdescok:', $out);

        $this->admin($tenant)->update(['meta' => ['catdesc_wizard' => ['category' => $shelf->id, 'text' => 'جدید']]]);
        $this->tap($tenant, "catdescok:{$shelf->id}");
        $this->tap($tenant, "catdescclrok:{$shelf->id}");

        $this->assertSame('بماند', $plan->fresh()->description);
    }

    public function test_a_stale_category_is_answered_not_crashed_on(): void
    {
        $tenant = $this->shop();
        $shelf = $this->category($tenant, 'A');
        $this->plan($tenant, $shelf, 'p');

        $this->tap($tenant, "catdescask:{$shelf->id}");
        $shelf->delete();   // deleted from another device while the prompt was open

        $out = $this->type($tenant, 'جدید');
        $this->assertStringContainsString('پیدا نشد', $out);
        $this->assertArrayNotHasKey('awaiting', $this->admin($tenant)->fresh()->meta ?? []);

        foreach (['catdescask', 'catdescok', 'catdescno', 'catdescclrask', 'catdescclrok'] as $action) {
            $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "{$action}:{$shelf->id}"), $action);
        }
    }

    }
