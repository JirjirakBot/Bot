<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\CategoryLabel;
use App\Support\PlanLabel;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A product's premium emoji picked from keywords in its name. */
class ProductKeywordEmojiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'kw', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:KW', 'bot_username' => 'kwbot',
            'branding' => ['name' => 'Shop'],
        ]);
    }

    private function library(bool $enabled = true, ?bool $switch = null): void
    {
        PremiumEmoji::save($this->tenant, enabled: $enabled, keywordAuto: $switch, library: [
            'de' => ['id' => '111', 'fallback' => '🇩🇪', 'keywords' => ['آلمان', 'Germany']],
            'tg' => ['id' => '222', 'fallback' => '✈️', 'keywords' => ['تلگرام']],
            'tgp' => ['id' => '333', 'fallback' => '💎', 'keywords' => ['تلگرام پریمیوم']],
        ]);
    }

    private function plan(string $name): Plan
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    public function test_matching_is_whole_word_case_insensitive_and_longest_wins(): void
    {
        $this->library();
        $lib = PremiumEmoji::library($this->tenant);

        $this->assertSame('de', PremiumEmoji::matchKeyword('سرور آلمان ۱۰۰ گیگ', $lib)['name']);
        $this->assertSame('de', PremiumEmoji::matchKeyword('Fast GERMANY node', $lib)['name']);
        $this->assertNull(PremiumEmoji::matchKeyword('germanyx', $lib));
        $this->assertSame('tgp', PremiumEmoji::matchKeyword('تلگرام پریمیوم ۳ ماهه', $lib)['name']);
        $this->assertSame('tg', PremiumEmoji::matchKeyword('تلگرام', $lib)['name']);
    }

    public function test_plan_and_category_labels_get_the_emoji_only_when_they_have_none(): void
    {
        $this->library();

        $this->assertStringContainsString('<tg-emoji emoji-id="111">🇩🇪</tg-emoji>', PlanLabel::button($this->plan('آلمان')));
        $this->assertStringStartsWith('<tg-emoji emoji-id="111">', CategoryLabel::button(Category::first()));

        $own = $this->plan('🔥 آلمان ویژه');
        $this->assertStringNotContainsString('tg-emoji', PlanLabel::button($own));
    }

    public function test_it_is_a_no_op_without_keywords_or_with_the_switch_or_premium_off(): void
    {
        $plan = $this->plan('آلمان');
        $this->assertStringNotContainsString('tg-emoji', PlanLabel::button($plan));   // no library

        $this->library(switch: false);
        $this->assertStringNotContainsString('tg-emoji', PlanLabel::button($plan));

        $this->library(enabled: false);
        $this->assertStringNotContainsString('tg-emoji', PlanLabel::button($plan));
    }

    public function test_the_button_label_never_shows_raw_markup(): void
    {
        $this->library();
        $label = PlanLabel::button($this->plan('آلمان'));

        $this->assertStringNotContainsString('<tg-emoji', PremiumEmoji::strip($label));
        $this->assertStringContainsString('🇩🇪', PremiumEmoji::strip($label));
    }
}
