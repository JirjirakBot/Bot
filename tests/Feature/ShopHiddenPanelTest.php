<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Support\JsonFlag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «نمایش در فروشگاه» off has to mean off — including on MySQL, where it did not.
 *
 * The scope read `whereNull` OR `= false` OR `= 0`. Laravel compiles a BOOLEAN binding on a JSON path
 * to a JSON-literal comparison, which is correct; an INT binding it compiles to
 * `json_unquote(json_extract(...)) = ?`, which on MySQL extracts the string `'true'` and compares it
 * numerically — and a non-numeric string casts to zero, so `'true' = 0` is TRUE. Every hidden panel
 * matched the «visible» scope. The seller's words: «نمایش در فروشگاه خاموش کردم ولی بازم نشون میده…
 * از بخش دسترسی گذاشتم رو نماینده تا مخفی شد» — `audience` is a real column, so it worked.
 *
 * ── Why part of this test is about SQL text ─────────────────────────────────────────────────
 *
 * The suite runs on sqlite, deliberately (tests/TestCase.php). sqlite's json_extract returns an
 * INTEGER, so the broken clause behaved exactly as it read there and no behavioural test could ever
 * have failed. The only way to pin a MySQL-only compilation difference from a sqlite suite is to
 * assert the shape of the query — so one test below reads the generated SQL and refuses the form that
 * was wrong. It is ugly on purpose: the alternative is a defect class that is invisible to the suite.
 */
class ShopHiddenPanelTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function panel(mixed $shopHidden, bool $absent = false): Panel
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "sh{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SH{$i}", 'bot_username' => "shbot{$i}",
            'branding' => ['admin_ids' => [1]],
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => "P{$i}",
            'base_url' => "http://p{$i}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => $absent ? ['other' => 'value'] : ['shop_hidden' => $shopHidden],
        ]);
    }

    /**
     * Every spelling the flag has ever been written in, read the same way by the scope and by the
     * model's own accessor — because the two disagreeing IS the bug.
     */
    public function test_the_scope_and_the_accessor_agree_on_every_stored_spelling(): void
    {
        $cases = [
            'boolean true' => [true, false],
            'boolean false' => [false, true],
            'integer 1' => [1, false],
            'integer 0' => [0, true],
            'string "1"' => ['1', false],
            'string "0"' => ['0', true],
        ];

        foreach ($cases as $label => [$stored, $shouldSell]) {
            $panel = $this->panel($stored);

            $this->assertSame($shouldSell, $panel->sellsInShop(), "sellsInShop() disagreed for {$label}");
            $this->assertSame(
                $shouldSell,
                Panel::shopVisible()->whereKey($panel->id)->exists(),
                "shopVisible() disagreed for {$label} — the scope and the accessor must not diverge",
            );
        }
    }

    /** The common case: a shop that has never touched the switch keeps selling. */
    public function test_a_panel_with_no_flag_at_all_still_sells(): void
    {
        $panel = $this->panel(null, absent: true);

        $this->assertTrue($panel->sellsInShop());
        $this->assertTrue(Panel::shopVisible()->whereKey($panel->id)->exists());
    }

    public function test_a_hidden_panel_is_excluded_from_a_list_of_several(): void
    {
        $selling = $this->panel(false);
        $hidden = $this->panel(true);

        $ids = Panel::shopVisible()->pluck('id')->all();

        $this->assertContains($selling->id, $ids);
        $this->assertNotContains($hidden->id, $ids, 'a hidden panel must not be sold from');
    }

    /**
     * The MySQL-only half, pinned as SQL because sqlite cannot express the failure.
     *
     * A numeric or string binding on a JSON path is the form that broke: it compiles to
     * `json_unquote(...) = ?` and MySQL then compares a JSON `true` to it numerically. The scope must
     * not contain a bare equality against 0 or 1 on this path.
     */
    public function test_the_scope_does_not_compare_the_json_flag_for_equality(): void
    {
        $sql = Panel::shopVisible()->toSql();
        $bindings = Panel::shopVisible()->getBindings();

        $this->assertStringContainsString('shop_hidden', $sql, 'the scope should still test the flag');
        $this->assertStringNotContainsString('= ?', $sql,
            'an equality binding on a JSON path is the MySQL trap this test exists for');
        $this->assertSame(JsonFlag::TRUTHY, array_values($bindings),
            'the flag must be tested against every spelling a JSON boolean can arrive as');
    }

    /** The primitive itself, both directions, so a second caller cannot get it subtly wrong. */
    public function test_the_json_flag_helper_matches_true_and_only_true(): void
    {
        $t = $this->panel(true);
        $f = $this->panel(false);
        $absent = $this->panel(null, absent: true);

        $isTrue = JsonFlag::isTrue(Panel::query(), 'meta->shop_hidden')->pluck('id')->all();
        $this->assertSame([$t->id], $isTrue);

        $isNotTrue = JsonFlag::isNotTrue(Panel::query(), 'meta->shop_hidden')->pluck('id')->all();
        $this->assertContains($f->id, $isNotTrue);
        $this->assertContains($absent->id, $isNotTrue, 'an absent flag is not a set flag');
        $this->assertNotContains($t->id, $isNotTrue);
    }
}
