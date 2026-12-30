<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/**
 * Every button a reseller's own bot draws for its reseller, tapped once.
 *
 * A screen open to a reseller that links to an owner-only one gives a button that answers with the
 * reseller menu instead of what it says («✏️ تغییر نام دکمه» did, on every button of the menu). Nobody
 * sees that from the code of either screen alone, so this walks the bot the way a reseller would.
 */
class ResellerBotDeadButtonsTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    /** A sentence only the reseller menu says. */
    private const MENU = 'شما سرویس‌ها را از کاتالوگ فروشنده اصلی می‌سازید';

    /** These say «back», or sit on the menu itself: the menu is the right answer. */
    private const RETURNS_TO_MENU = ['admin:menu', 'admin:toggle:trial', 'cancel', 'wizback'];

    public function test_no_button_of_a_reseller_bot_falls_back_to_the_menu(): void
    {
        Http::fake();
        Queue::fake();
        $this->buildResellerWorld();

        $from = ['admin:menu' => null];
        $shapes = [];
        $queue = ['admin:menu'];
        $dead = [];
        while ($queue !== []) {
            $data = array_shift($queue);
            DB::beginTransaction();   // each tap on the same world: a toggle must not hide what comes next
            try {
                $out = $this->tap($this->sub->fresh(), $data, self::RESELLER);
            } finally {
                DB::rollBack();
            }
            if (str_contains($out, self::MENU) && ! in_array($data, self::RETURNS_TO_MENU, true)) {
                $dead[] = "{$data} (from {$from[$data]})";

                continue;
            }
            preg_match_all('/"callback_data":"([^"]+)"/', $out, $m);
            foreach (array_unique($m[1]) as $next) {
                $next = stripslashes($next);
                // One of each kind: «rcuu:1» stands for every customer card.
                $shape = preg_replace('/\d+/', '#', $next);
                if (isset($from[$next]) || isset($shapes[$shape])) {
                    continue;
                }
                $from[$next] = $data;
                $shapes[$shape] = true;
                $queue[] = $next;
            }
        }

        $this->assertGreaterThan(300, count($from), 'the walk really went through the bot');
        $this->assertSame([], $dead);
    }
}
