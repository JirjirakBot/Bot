<?php

namespace Tests\Unit;

use App\Support\MainMenuLayout;
use PHPUnit\Framework\TestCase;

class MainMenuLayoutTest extends TestCase
{
    public function test_normalize_keeps_each_known_button_once_and_repairs_invalid_data(): void
    {
        $layout = MainMenuLayout::normalize([
            'rows' => [
                ['wallet', 'buy', 'wallet', 'unknown'],
                'broken-row',
            ],
            'styles' => [
                'wallet' => 'success',
                'buy' => 'purple',
                'unknown' => 'danger',
            ],
            'hidden' => ['wallet', 'wallet', 'unknown', 123],
        ]);

        $flat = array_merge(...$layout['rows']);

        $this->assertSame(['wallet', 'buy'], $layout['rows'][0]);
        $this->assertSame(array_keys(MainMenuLayout::BUTTONS), array_values(array_intersect(array_keys(MainMenuLayout::BUTTONS), $flat)));
        $this->assertCount(count(MainMenuLayout::BUTTONS), array_unique($flat));
        $this->assertSame(['wallet' => 'success'], $layout['styles']);
        // …plus the default-off buttons the normalizer appended to a layout that did not hold them.
        $this->assertSame(['wallet', ...MainMenuLayout::DEFAULT_HIDDEN], $layout['hidden']);
    }

    public function test_buttons_can_move_without_changing_row_shapes(): void
    {
        $layout = MainMenuLayout::defaults();
        $moved = MainMenuLayout::move($layout, 'wallet', 'previous');

        $this->assertSame(['wallet', 'services'], $moved['rows'][2]);
        $this->assertSame(array_map('count', $layout['rows']), array_map('count', $moved['rows']));
        $this->assertSame($moved, MainMenuLayout::move($moved, 'buy', 'previous'));
    }

    public function test_button_can_toggle_between_shared_and_own_row(): void
    {
        $layout = MainMenuLayout::defaults();
        $detached = MainMenuLayout::toggleOwnRow($layout, 'wallet');

        $this->assertSame(['services'], $detached['rows'][2]);
        $this->assertSame(['wallet'], $detached['rows'][3]);
        $this->assertSame($layout, MainMenuLayout::toggleOwnRow($detached, 'wallet'));
    }

    public function test_styles_and_dynamic_visibility_are_normalized(): void
    {
        $layout = MainMenuLayout::withStyle(MainMenuLayout::defaults(), 'buy', 'primary');
        $layout = MainMenuLayout::withStyle($layout, 'support', 'danger');

        $this->assertSame('primary', MainMenuLayout::style($layout, 'buy'));
        $this->assertSame('danger', MainMenuLayout::style($layout, 'support'));
        $this->assertSame([['buy'], ['wallet'], ['support']], MainMenuLayout::visibleRows($layout, ['buy', 'wallet', 'support']));

        $reset = MainMenuLayout::withStyle($layout, 'buy', 'default');
        $this->assertNull(MainMenuLayout::style($reset, 'buy'));
    }

    public function test_button_visibility_can_be_disabled_and_restored(): void
    {
        $layout = MainMenuLayout::toggleVisible(MainMenuLayout::defaults(), 'wallet');

        $this->assertFalse(MainMenuLayout::isVisible($layout, 'wallet'));
        $this->assertSame([['buy'], ['services']], MainMenuLayout::visibleRows($layout, ['buy', 'wallet', 'services']));

        $restored = MainMenuLayout::toggleVisible($layout, 'wallet');
        $this->assertTrue(MainMenuLayout::isVisible($restored, 'wallet'));
        $this->assertSame(MainMenuLayout::defaults(), $restored);
    }

    /**
     * A layout saved before «🛍 سرویس‌های آماده» existed gets it appended OFF — once. Normalizing the
     * result again (every read does) must neither move it nor change its state, and the seller's
     * own hidden buttons stay exactly as they were.
     */
    public function test_a_default_off_button_joins_an_old_layout_switched_off_exactly_once(): void
    {
        $old = ['rows' => [['buy'], ['wallet', 'services']], 'styles' => [], 'hidden' => ['lottery']];

        $once = MainMenuLayout::normalize($old);
        $twice = MainMenuLayout::normalize($once);

        $this->assertSame($once, $twice, 'normalize() is idempotent');
        $flat = array_merge(...$once['rows']);
        $this->assertSame(1, count(array_keys($flat, 'store', true)));
        $this->assertSame([['miniapp'], ['store']], array_slice($once['rows'], -2), 'appended on its own row, in default order, at the end');
        $this->assertSame(['lottery', 'store', 'miniapp'], $once['hidden']);
        $this->assertFalse(MainMenuLayout::isVisible($old, 'store'));
    }

    /** Switched on, it stays on through every later normalize, move and recolour. */
    public function test_a_default_off_button_switched_on_stays_on(): void
    {
        $on = MainMenuLayout::toggleVisible(MainMenuLayout::normalize(['rows' => [['buy']]]), 'store');
        $this->assertTrue(MainMenuLayout::isVisible($on, 'store'));

        $later = MainMenuLayout::withStyle(MainMenuLayout::move(MainMenuLayout::normalize($on), 'store', 'previous'), 'store', 'primary');

        $this->assertTrue(MainMenuLayout::isVisible($later, 'store'));
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::normalize(MainMenuLayout::normalize($later)), 'store'));
        $this->assertSame('primary', MainMenuLayout::style($later, 'store'));

        // …and off again is off, without the default fighting the seller in either direction.
        $off = MainMenuLayout::toggleVisible($later, 'store');
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::normalize($off), 'store'));
        $this->assertSame(1, count(array_keys(MainMenuLayout::normalize($off)['hidden'], 'store', true)));
    }

    /** A layout that names it in its rows is the seller's own arrangement: no default applies. */
    public function test_a_layout_that_already_holds_the_button_keeps_its_own_state(): void
    {
        $layout = MainMenuLayout::normalize(['rows' => [['store', 'buy']], 'hidden' => []]);

        $this->assertTrue(MainMenuLayout::isVisible($layout, 'store'));
        $this->assertSame(['store', 'buy'], $layout['rows'][0]);
        $this->assertContains('store', MainMenuLayout::defaults()['hidden'], 'the shipped default is off');
    }

    /** The owner-approved default menu (redesign item 1), with the mini-app button off (item 3). */
    public function test_the_default_menu_is_the_redesigned_one(): void
    {
        $layout = MainMenuLayout::normalize([]);

        $this->assertSame(
            [['buy'], ['trial'], ['services', 'wallet'], ['invite', 'support'], ['lottery'], ['help'], ['account'], ['miniapp'], ['store']],
            $layout['rows'],
        );
        $this->assertSame(['store', 'miniapp'], $layout['hidden']);
        $this->assertArrayNotHasKey('orders', MainMenuLayout::BUTTONS, '«سوابق خرید» lives inside «حساب کاربری»');
        $this->assertArrayNotHasKey('reseller', MainMenuLayout::BUTTONS, '«درخواست نمایندگی» lives inside «حساب کاربری»');
        $this->assertSame('📚 راهنما', MainMenuLayout::BUTTONS['help']);
    }

    /** A saved layout that is just the old default written back carries no choice — it gets the new one. */
    public function test_an_untouched_legacy_layout_gets_the_new_defaults(): void
    {
        $legacy = [
            'rows' => [['buy'], ['trial'], ['services', 'wallet'], ['orders'], ['invite', 'support'], ['lottery'], ['help'], ['miniapp'], ['reseller'], ['account'], ['store']],
            'styles' => [],
            'hidden' => ['store'],
        ];

        $this->assertSame(MainMenuLayout::normalize([]), MainMenuLayout::normalize($legacy));
    }

    /** …but a seller's own arrangement survives: unknown ids are dropped, everything else stays. */
    public function test_a_customised_legacy_layout_keeps_the_sellers_choices(): void
    {
        $custom = [
            'rows' => [['wallet'], ['buy'], ['orders'], ['miniapp'], ['reseller']],
            'styles' => ['buy' => 'primary'],
            'hidden' => ['trial'],
        ];

        $layout = MainMenuLayout::normalize($custom);

        $this->assertSame([['wallet'], ['buy'], ['miniapp']], array_slice($layout['rows'], 0, 3));
        $this->assertTrue(MainMenuLayout::isVisible($layout, 'miniapp'), 'a seller who had the mini-app button on keeps it');
        $this->assertFalse(MainMenuLayout::isVisible($layout, 'trial'));
        $this->assertSame('primary', $layout['styles']['buy']);
        $this->assertNotContains('orders', array_merge(...$layout['rows']));
    }
}
