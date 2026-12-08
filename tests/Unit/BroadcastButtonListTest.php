<?php

namespace Tests\Unit;

use App\Support\BroadcastButton;
use PHPUnit\Framework\TestCase;

/**
 * The list shape of BroadcastButton, read back from anything that was ever stored.
 */
class BroadcastButtonListTest extends TestCase
{
    private const BUY = ['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید'];

    private const WALLET = ['kind' => 'menu', 'id' => 'wallet', 'label' => 'کیف پول'];

    public function test_nothing_is_an_empty_list_and_stores_as_null(): void
    {
        foreach ([null, [], 'x', 5] as $raw) {
            $this->assertSame([], BroadcastButton::normalizeList($raw));
            $this->assertNull(BroadcastButton::forStorage($raw));
        }
        $this->assertSame('بدون دکمه', BroadcastButton::summary(null));
    }

    public function test_the_legacy_single_button_is_a_list_of_one(): void
    {
        $this->assertSame([self::BUY], BroadcastButton::normalizeList(self::BUY));
        $this->assertSame([[self::BUY]], BroadcastButton::rows(self::BUY));
        $this->assertSame('خرید', BroadcastButton::summary(self::BUY));

        $raffle = ['kind' => 'raffle', 'id' => 7, 'label' => '🎟 شرکت'];
        $rows = BroadcastButton::keyboardRows($raffle);
        $this->assertSame('rafjoin:7', $rows[0][0]->callback_data);
    }

    public function test_rows_follow_the_same_row_flag(): void
    {
        $list = [self::BUY, self::WALLET + ['same_row' => true], ['kind' => 'url', 'label' => 'L', 'url' => 'https://a.b']];

        $rows = BroadcastButton::rows($list);

        $this->assertCount(2, $rows);
        $this->assertSame(['buy', 'wallet'], array_column($rows[0], 'id'));
        $this->assertSame('https://a.b', $rows[1][0]['url']);
        $this->assertSame('۳ دکمه در ۲ ردیف', BroadcastButton::summary($list));
    }

    public function test_the_first_button_never_joins_a_previous_row(): void
    {
        $list = BroadcastButton::normalizeList([self::BUY + ['same_row' => true]]);

        $this->assertArrayNotHasKey('same_row', $list[0]);
    }

    public function test_a_full_row_spills_into_a_new_one(): void
    {
        $list = array_fill(0, BroadcastButton::MAX_PER_ROW + 1, self::BUY + ['same_row' => true]);

        $rows = BroadcastButton::rows($list);

        $this->assertCount(BroadcastButton::MAX_PER_ROW, $rows[0]);
        $this->assertCount(1, $rows[1]);
        $this->assertArrayNotHasKey('same_row', BroadcastButton::normalizeList($list)[BroadcastButton::MAX_PER_ROW]);
    }

    public function test_invalid_items_are_dropped_and_the_total_is_capped(): void
    {
        $list = array_merge(
            [['kind' => 'url', 'label' => 'bad', 'url' => 'javascript:alert(1)'], ['kind' => 'menu', 'id' => 'nope', 'label' => 'x']],
            array_fill(0, BroadcastButton::MAX_BUTTONS + 5, self::BUY),
        );

        $this->assertCount(BroadcastButton::MAX_BUTTONS, BroadcastButton::normalizeList($list));
    }

    public function test_keyboard_rows_deep_link_menus_for_a_channel(): void
    {
        $rows = BroadcastButton::keyboardRows([self::BUY, self::WALLET + ['same_row' => true]], '@shopbot');

        $this->assertCount(1, $rows);
        $this->assertSame('https://t.me/shopbot?start=menu_buy', $rows[0][0]->url);
        $this->assertSame('https://t.me/shopbot?start=menu_wallet', $rows[0][1]->url);
    }

    /**
     * Telegram refuses a button whose URL it cannot parse — per recipient, so one bad link fails
     * every message of the broadcast. Only the scheme used to be checked.
     */
    public function test_a_link_telegram_would_refuse_is_refused_here(): void
    {
        foreach ([
            'https://t.me/shop کانال ما',   // pasted with its caption
            'https://exa mple.com',
            "https://example.com/\tx",
            'https://',                      // no host
            'http:///path',
            'tg://',
            'javascript:alert(1)',
            'ftp://x.y',
            'https://'.str_repeat('a', 2050).'.com',
        ] as $bad) {
            $this->assertNull(BroadcastButton::url($bad), var_export($bad, true));
        }

        $this->assertSame('https://t.me/shop', BroadcastButton::url('  t.me/shop  '));
        $this->assertSame('https://t.me/shop_ch', BroadcastButton::url('@shop_ch'));
        $this->assertSame('https://example.com/راهنما?a=1', BroadcastButton::url('https://example.com/راهنما?a=1'));
        $this->assertSame('tg://resolve?domain=shop', BroadcastButton::url('tg://resolve?domain=shop'));
    }

    /**
     * A scheduled row or queued job is validated on the way OUT as well: a link stored before the
     * check tightened drops out of the keyboard instead of failing every recipient, and the rest of
     * the buttons still go.
     */
    public function test_a_stored_link_that_is_no_longer_valid_drops_out_and_the_rest_deliver(): void
    {
        $rows = BroadcastButton::keyboardRows([
            self::BUY,
            ['kind' => 'url', 'label' => 'بد', 'url' => 'https://t.me/x y', 'same_row' => true],
            self::WALLET + ['same_row' => true],
        ]);

        $this->assertSame([['menu:buy', 'menu:wallet']], array_map(fn ($r) => array_map(fn ($b) => $b->callback_data, $r), $rows));
    }

    /** A label that is only whitespace, markup-looking text, or a newline never breaks the keyboard. */
    public function test_labels_are_cleaned_and_an_empty_one_drops_the_button(): void
    {
        $this->assertSame([], BroadcastButton::normalizeList([['kind' => 'menu', 'id' => 'buy', 'label' => "  \n\t "]]));

        $list = BroadcastButton::normalizeList([['kind' => 'menu', 'id' => 'buy', 'label' => "<b>خرید</b>\nفوری"]]);
        $this->assertSame('<b>خرید</b> فوری', $list[0]['label'], 'kept as text: a button label is never parsed as HTML');

        $long = BroadcastButton::normalizeList([['kind' => 'menu', 'id' => 'buy', 'label' => str_repeat('خ', 80)]]);
        $this->assertSame(BroadcastButton::MAX_LABEL, mb_strlen($long[0]['label']));
    }

    public function test_a_button_id_is_kept_in_the_draft_and_never_leaves_it(): void
    {
        $uid = BroadcastButton::uid();
        $this->assertMatchesRegularExpression('/^b[a-z0-9]{5}$/', $uid);
        $this->assertNotSame($uid, BroadcastButton::uid([$uid]));

        $list = BroadcastButton::normalizeList([
            self::BUY + ['uid' => $uid],
            self::WALLET + ['uid' => $uid],          // a duplicate id is not an id
            ['kind' => 'url', 'label' => 'L', 'url' => 'https://a.b', 'uid' => '3'], // nor a bare position
        ]);
        $this->assertSame($uid, $list[0]['uid']);
        $this->assertArrayNotHasKey('uid', $list[1]);
        $this->assertArrayNotHasKey('uid', $list[2]);

        $this->assertSame($uid, BroadcastButton::forDraft([self::BUY + ['uid' => $uid]])[0]['uid']);
        $this->assertSame([self::BUY], BroadcastButton::forStorage([self::BUY + ['uid' => $uid]]), 'a job or a scheduled row carries no ids');
    }

    public function test_same_compares_destination_and_wording_not_layout_or_id(): void
    {
        $this->assertTrue(BroadcastButton::same(self::BUY, self::BUY + ['same_row' => true, 'uid' => 'babcde']));
        $this->assertFalse(BroadcastButton::same(self::BUY, self::WALLET));
        $this->assertFalse(BroadcastButton::same(['kind' => 'url', 'label' => 'L', 'url' => 'https://a.b'], ['kind' => 'url', 'label' => 'L', 'url' => 'https://a.c']));
    }
}
