<?php

namespace Tests\Feature;

use App\Bot\Kernel\ReplyNav;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «1 کاربر · 250,000 | 200GB تومان» — reported from a live shop: on the phone the price and the
 * volume swapped places and «تومان» sat beside the volume, but only on the shelf whose plan names do
 * not already say their size. Inside an RTL line «200GB | 250,000» is one left-to-right run, drawn as
 * a block, so a reader going right to left met the price first. See PlanLabel::RLM.
 */
class PlanLabelDirectionTest extends TestCase
{
    use RefreshDatabase;

    private const RLM = "\u{200F}";

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'bidi', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BIDI', 'bot_username' => 'bidibot',
            'branding' => ['name' => 'Shop'],
        ]);
    }

    private function plan(string $name, ?float $gb, int $price): Plan
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    public function test_the_volume_and_the_price_are_walled_off_from_each_other(): void
    {
        $label = PlanLabel::button($this->plan('1 کاربر', 200, 250000));

        // Exactly the reported row, with a mark on both sides of every separator …
        $this->assertSame(
            self::RLM.'1 کاربر'.self::RLM.' · '.self::RLM.'200GB'.self::RLM.' | '.self::RLM.'250,000 تومان',
            $label,
        );

        // … which is the property that matters: no Latin/digit run may touch the «|» with only
        // neutrals between them, or «200GB | 250,000» becomes one LTR block again.
        $this->assertDoesNotMatchRegularExpression('/GB\s*\|\s*\d/u', $label);
    }

    public function test_a_latin_plan_name_still_opens_a_right_to_left_line(): void
    {
        // A line's direction comes from its first strong character; «VIP» would make it LTR and put
        // «تومان» on the wrong end. The leading mark is the first strong character instead.
        $label = PlanLabel::button($this->plan('VIP', 50, 90000));

        $this->assertStringStartsWith(self::RLM.'VIP', $label);
    }

    public function test_the_marks_are_invisible_to_the_person_reading_the_row(): void
    {
        $label = PlanLabel::button($this->plan('1 کاربر', 200, 250000));

        $this->assertSame('1 کاربر · 200GB | 250,000 تومان', ReplyNav::withoutDirectionMarks($label));
    }

    public function test_a_bottom_keyboard_label_is_found_with_or_without_the_marks(): void
    {
        $label = PlanLabel::button($this->plan('1 کاربر', 200, 250000));
        $user = BotUser::create([
            'tenant_id' => $this->tenant->id, 'telegram_id' => 5151,
        ]);

        // The map key is whatever ReplyNav stores; read it back through the real constant.
        $mapKey = (new \ReflectionClassConstant(ReplyNav::class, 'MAP'))->getValue();
        $user->update(['meta' => [$mapKey => [$label => 'plan:7']]]);

        // Sent back exactly as drawn …
        $this->assertSame('plan:7', ReplyNav::actionFor($user->fresh(), $label));
        // … by a client that dropped the invisible marks …
        $this->assertSame('plan:7', ReplyNav::actionFor($user->fresh(), '1 کاربر · 200GB | 250,000 تومان'));

        // … and a keyboard drawn BEFORE the marks existed still answers a tap on the new label.
        $user->update(['meta' => [$mapKey => ['1 کاربر · 200GB | 250,000 تومان' => 'plan:8']]]);
        $this->assertSame('plan:8', ReplyNav::actionFor($user->fresh(), $label));

        // A different row is still a different row.
        $this->assertNull(ReplyNav::actionFor($user->fresh(), '1 کاربر · 200GB | 260,000 تومان'));
    }
}
