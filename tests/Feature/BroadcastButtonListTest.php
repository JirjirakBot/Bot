<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Kernel\WizardState;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ChannelPostJob;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Support\BroadcastButton;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔘 دکمه‌های زیر پیام» — several glass buttons under one broadcast, in rows.
 *
 * A broadcast used to carry exactly one button. The list keeps that shape readable everywhere it
 * still exists (a queued job, a scheduled row, the raffle announcement) and adds a list view with ➕,
 * 🗑 and a row switch, so a seller can put «🛒 خرید» and «🎁 دعوت» side by side and a channel link
 * underneath — and see exactly that keyboard in the preview before anything is sent.
 */
class BroadcastButtonListTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "bl{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:BL{$n}", 'bot_username' => "blbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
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
                $out .= $r['request']->getUri()->getPath()."\n".TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    private function draftButtons(string $key = 'pending_broadcast'): array
    {
        return BroadcastButton::normalizeList($this->admin()->meta[$key]['button'] ?? null);
    }

    /** The id the list editor gave the button at `$index`. */
    private function uidAt(int $index, string $key = 'pending_broadcast'): string
    {
        $uid = $this->admin()->meta[$key]['button'][$index]['uid'] ?? null;
        $this->assertIsString($uid, "button {$index} has an id");

        return $uid;
    }

    private function compose(Tenant $tenant): void
    {
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'حراج آخر هفته');
    }

    /** The inline keyboard of the FIRST `$method` request in a dispatch dump that carried one. */
    private function keyboardIn(string $body, string $method): array
    {
        $found = null;
        $lines = explode("\n", $body);
        foreach ($lines as $i => $line) {
            if ($found === null && ($line === $method || str_ends_with($line, '/'.$method)) && isset($lines[$i + 1])) {
                $json = json_decode($lines[$i + 1], true);
                $markup = is_string($json['reply_markup'] ?? null) ? json_decode($json['reply_markup'], true) : ($json['reply_markup'] ?? null);
                if (isset($markup['inline_keyboard'])) {
                    $found = $markup['inline_keyboard'];
                }
            }
        }
        $this->assertNotNull($found, "no {$method} with a keyboard in:\n{$body}");

        return $found;
    }

    private function labels(array $keyboard): array
    {
        return array_map(fn (array $row) => array_map(fn (array $b) => $b['text'], $row), $keyboard);
    }

    // ── the list and the add wizard ──────────────────────────────────────

    public function test_the_list_always_offers_add_and_starts_empty(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $body = $this->tap($tenant, 'bcbutton');

        $this->assertStringContainsString('bcbtnadd', $body);
        $this->assertStringContainsString('هنوز دکمه‌ای اضافه نشده است', $body);
    }

    public function test_the_wizard_adds_two_buttons_in_two_rows(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        // 1st: a menu preset. The first button has nowhere to sit but a row of its own, so it is
        // added without a placement question.
        $picker = $this->tap($tenant, 'bcbtnadd');
        $this->assertStringContainsString('bcbtn:buy', $picker);
        $this->assertStringContainsString('bcbtnurl', $picker);
        $list = $this->tap($tenant, 'bcbtn:buy');
        $this->assertStringContainsString('bcbtnrm:'.$this->uidAt(0), $list);
        $this->assertCount(1, $this->draftButtons());

        // 2nd: a link — label, then URL, then where it goes.
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, '📣 کانال ما');
        $placement = $this->type($tenant, 'https://t.me/ourchannel');
        $this->assertStringContainsString('bcbtnplace:same', $placement);
        $this->assertStringContainsString('bcbtnplace:new', $placement);
        $this->assertCount(1, $this->draftButtons(), 'nothing is added until it is placed');

        $this->tap($tenant, 'bcbtnplace:new');

        $rows = BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']);
        $this->assertCount(2, $rows);
        $this->assertSame('buy', $rows[0][0]['id']);
        $this->assertSame('https://t.me/ourchannel', $rows[1][0]['url']);
        $this->assertArrayNotHasKey('bcbtn_wizard', $this->admin()->meta);
        $this->assertNull($this->admin()->meta['awaiting'] ?? null);

        // And that is what the job is handed.
        $this->tap($tenant, 'bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => count(BroadcastButton::rows($job->button)) === 2
            && count(BroadcastButton::normalizeList($job->button)) === 2);
    }

    public function test_a_button_can_sit_beside_the_one_before_and_the_preview_shows_that_keyboard(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:same');

        $this->assertCount(1, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));

        // The test send is the real delivery aimed at the admin: its keyboard is the recipients'.
        $body = $this->tap($tenant, 'bctest');
        $keyboard = $this->keyboardIn($body, 'sendMessage');
        $this->assertCount(2, $keyboard[0], 'both buttons on one row');
        $this->assertSame('menu:buy', $keyboard[0][0]['callback_data']);
        $this->assertSame('menu:wallet', $keyboard[0][1]['callback_data']);
    }

    public function test_a_full_row_does_not_offer_to_join_it(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtn:buy');
        foreach (['wallet', 'invite'] as $id) {
            $this->tap($tenant, 'bcbtnadd');
            $this->tap($tenant, "bcbtn:{$id}");
            $this->tap($tenant, 'bcbtnplace:same');
        }
        $this->assertCount(1, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));

        // The row holds MAX_PER_ROW, so the fourth goes straight to a new row with no question.
        $this->tap($tenant, 'bcbtnadd');
        $body = $this->tap($tenant, 'bcbtn:help');
        $this->assertStringNotContainsString('bcbtnplace:', $body);
        $this->assertCount(2, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));
    }

    public function test_removing_one_button_keeps_the_rest(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:same');

        $body = $this->tap($tenant, 'bcbtnrm:'.$this->uidAt(0));

        $left = $this->draftButtons();
        $this->assertCount(1, $left);
        $this->assertSame('wallet', $left[0]['id']);
        $this->assertArrayNotHasKey('same_row', $left[0], 'the first button can never join a previous row');
        $this->assertStringContainsString('دکمه حذف شد', $body);

        // A stale 🗑 for a button already gone is refused, not applied to whatever took its place.
        $stale = $this->tap($tenant, 'bcbtnrm:bzzzzz');
        $this->assertStringContainsString('فهرست قدیمی بود', $stale);
        $this->assertCount(1, $this->draftButtons());
    }

    public function test_a_button_can_be_moved_between_rows(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:new');
        $this->assertCount(2, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));

        $this->tap($tenant, 'bcbtnrow:'.$this->uidAt(1));
        $this->assertCount(1, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));

        $this->tap($tenant, 'bcbtnrow:'.$this->uidAt(1));
        $this->assertCount(2, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']));
    }

    /**
     * 🗑 on an OLDER copy of the list — still on screen above the current one — must remove the
     * button it was drawn next to, not whatever has since moved into that position.
     */
    public function test_a_tap_from_an_older_copy_of_the_list_acts_on_its_own_button(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:new');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:invite');
        $this->tap($tenant, 'bcbtnplace:new');

        // The old copy: buy, wallet, invite. Remove «buy» from the current one…
        [$buy, $wallet, $invite] = [$this->uidAt(0), $this->uidAt(1), $this->uidAt(2)];
        $this->tap($tenant, "bcbtnrm:{$buy}");

        // …then tap the old copy's 🗑 next to «invite»: invite goes, wallet stays.
        $this->tap($tenant, "bcbtnrm:{$invite}");
        $this->assertSame(['wallet'], array_column($this->draftButtons(), 'id'));

        // The old copy's «buy» is gone already: refused, and that message redrawn as the list is now.
        $stale = $this->tap($tenant, "bcbtnrm:{$buy}");
        $this->assertStringContainsString('فهرست قدیمی بود', $stale);
        $this->assertStringContainsString("bcbtnrm:{$wallet}", $stale, 'the refreshed list');
        $this->assertSame(['wallet'], array_column($this->draftButtons(), 'id'));
    }

    /** A message drawn before ids existed carries a bare position; it must not act on a guess. */
    public function test_a_legacy_positional_tap_is_refused_with_a_refreshed_list(): void
    {
        $tenant = $this->shop();
        // A draft composed before ids: no `uid` anywhere.
        $this->admin()->update(['meta' => ['pending_broadcast' => [
            'seg' => 'all', 'message' => 'm', 'photo' => null, 'no_preview' => false, 'parse_mode' => null,
            'button' => [['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید'], ['kind' => 'menu', 'id' => 'wallet', 'label' => 'کیف', 'same_row' => true]],
        ]]]);

        foreach (['bcbtnrm:0', 'bcbtnrow:1'] as $old) {
            $body = $this->tap($tenant, $old);
            $this->assertStringContainsString('فهرست قدیمی بود', $body, $old);
        }
        $this->assertSame(['buy', 'wallet'], array_column($this->draftButtons(), 'id'));
        $this->assertCount(1, BroadcastButton::rows($this->admin()->meta['pending_broadcast']['button']), 'layout untouched');
        $this->assertFalse($this->admin()->meta['pending_broadcast']['buttons_by_admin'] ?? false, 'handing out ids is not the admin arranging buttons');

        // The refreshed list gave the legacy buttons ids, and those work — within Telegram's 64 bytes.
        $list = $this->tap($tenant, 'bcbutton');
        $wallet = $this->uidAt(1);
        $this->assertStringContainsString("bcbtnrm:{$wallet}", $list);
        $this->assertLessThanOrEqual(64, strlen("cpbtnrow:{$wallet}"));
        $this->tap($tenant, "bcbtnrm:{$wallet}");
        $this->assertSame(['buy'], array_column($this->draftButtons(), 'id'));
    }

    /** A double tap on a menu preset — the second arriving before the picker is redrawn. */
    public function test_a_double_tap_on_a_preset_adds_it_once(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtnadd');

        $this->tap($tenant, 'bcbtn:buy');
        $second = $this->tap($tenant, 'bcbtn:buy');

        $this->assertCount(1, $this->draftButtons());
        $this->assertStringContainsString('همین حالا در فهرست هست', $second);

        // The same link typed twice is refused at the URL step too.
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, 'کانال');
        $this->type($tenant, 'https://t.me/chan');
        $this->tap($tenant, 'bcbtnplace:new');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, 'کانال');
        $again = $this->type($tenant, 'https://t.me/chan');
        $this->assertStringContainsString('همین حالا در فهرست هست', $again);
        $this->assertCount(2, $this->draftButtons());
    }

    /**
     * The ids are the admin's handle on the draft, nothing more: the job, the scheduled row, the
     * and the test send all get the buttons without them.
     */
    public function test_the_button_ids_never_leave_the_draft(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:same');
        $uid = $this->uidAt(1);

        $this->assertStringNotContainsString($uid, $this->tap($tenant, 'bctest'), 'the test send');

        $this->tap($tenant, 'bcschedgo:6');
        $row = ScheduledBroadcast::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame([], array_filter(array_column($row->button, 'uid')), 'the scheduled row');

        $this->tap($tenant, 'bcseg:all');
        $this->type($tenant, 'حراج دوم');
        $this->tap($tenant, 'bcbtn:buy');
        $this->assertIsString($this->uidAt(0));
        $this->tap($tenant, 'bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->button !== null
            && array_filter(array_column($job->button, 'uid')) === []);
    }

    public function test_all_buttons_can_be_removed_at_once(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:new');
        $this->tap($tenant, 'bcbtnnone');

        $this->assertNull($this->admin()->meta['pending_broadcast']['button']);
    }

    public function test_the_list_is_capped(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        // Ten different buttons (one identical to another would be refused as a double tap).
        for ($i = 0; $i < BroadcastButton::MAX_BUTTONS; $i++) {
            $this->tap($tenant, 'bcbtnadd');
            $this->tap($tenant, 'bcbtnurl');
            $this->type($tenant, "لینک {$i}");
            $this->type($tenant, "https://example.com/{$i}");
            $this->tap($tenant, 'bcbtnplace:new'); // refused harmlessly when no question was asked
        }
        $this->assertCount(BroadcastButton::MAX_BUTTONS, $this->draftButtons());

        $refused = $this->tap($tenant, 'bcbtnadd');
        $this->assertStringContainsString('سقف', $refused);
        $this->tap($tenant, 'bcbtn:wallet');
        $this->assertCount(BroadcastButton::MAX_BUTTONS, $this->draftButtons());
    }

    public function test_a_bad_link_is_refused_and_the_step_stays_armed(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);

        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, 'سایت');
        foreach (['not a link', 'ftp://x.y', 'javascript:alert(1)'] as $bad) {
            $this->assertStringContainsString('معتبر نیست', $this->type($tenant, $bad));
        }
        $this->assertSame('bcbtnurl', $this->admin()->meta['awaiting']);

        $this->type($tenant, 'tg://resolve?domain=shop');
        $this->assertSame('tg://resolve?domain=shop', $this->draftButtons()[0]['url']);
    }

    // ── abandoning the wizard ───────────────────────────────────────────

    public function test_cancelling_the_link_wizard_keeps_the_message_and_its_buttons(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');

        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, 'کانال');
        $body = $this->tap($tenant, 'cancel');

        $meta = $this->admin()->meta;
        $this->assertSame('حراج آخر هفته', $meta['pending_broadcast']['message'] ?? null, 'the composed message survives');
        $this->assertCount(1, $this->draftButtons());
        $this->assertArrayNotHasKey('bcbtn_wizard', $meta);
        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertStringContainsString('bcbtnadd', $body, 'back on the button list');
    }

    /**
     * The message can be sent or discarded from the preview while the link wizard is still open (the
     * preview is right above it). A link typed after that has nothing to go under — and used to be
     * answered «✅ دکمه اضافه شد» over an empty list.
     */
    public function test_a_link_typed_after_the_message_was_discarded_says_so(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtnurl');
        $this->type($tenant, 'کانال');

        $this->tap($tenant, 'bccancel'); // «❌ لغو» on the preview above
        $body = $this->type($tenant, 'https://t.me/chan');

        $this->assertStringNotContainsString('اضافه شد', $body);
        $this->assertStringContainsString('پیامی برای ارسال نیست', $body);
        $meta = $this->admin()->meta;
        $this->assertArrayNotHasKey('bcbtn_wizard', $meta);
        $this->assertNull($meta['awaiting'] ?? null);
    }

    public function test_cancelling_at_placement_adds_nothing(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');

        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbutton'); // «❌ لغو» on the placement question

        $this->assertCount(1, $this->draftButtons());
        $this->assertArrayNotHasKey('bcbtn_wizard', $this->admin()->meta);

        $late = $this->tap($tenant, 'bcbtnplace:same');
        $this->assertStringContainsString('دیگر معتبر نیست', $late);
        $this->assertCount(1, $this->draftButtons());
    }

    /**
     * «⏱ زمان دلخواه» is a typed step on a broadcast that is already composed. Its cancel went to the
     * top of the broadcast screen and cleared the draft on the way — the message, its photo and every
     * button gone because the admin changed their mind about the hour.
     */
    public function test_cancelling_the_custom_schedule_hour_keeps_the_broadcast(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');

        $this->tap($tenant, 'bcschedcustom');
        $this->assertSame('schedhours', $this->admin()->meta['awaiting']);
        $body = $this->tap($tenant, 'cancel');

        $meta = $this->admin()->meta;
        $this->assertSame('حراج آخر هفته', $meta['pending_broadcast']['message'] ?? null);
        $this->assertCount(1, $this->draftButtons());
        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertStringContainsString('bcsend', $body, 'back on the preview, ready to send');
    }

    private function draftPost(Tenant $tenant): void
    {
        $this->admin()->update(['meta' => ['pending_post' => [
            'targets' => [], 'message' => 'پست آماده', 'photo' => null, 'parse_mode' => null,
            'no_preview' => false, 'pin' => true,
            'button' => [['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید'], ['kind' => 'url', 'label' => 'کانال', 'url' => 'https://t.me/c', 'same_row' => true]],
        ]]]);
    }

    /**
     * Every typed step reachable from a composed post — a new photo, a custom hour, connecting
     * another channel from «📡 تغییر کانال‌ها», «✍️ نوشتن دوباره» — cancels to a screen that offers
     * the draft back. Clearing it on the way meant the post, its pin and its buttons were lost.
     */
    public function test_cancelling_any_step_of_a_composed_post_keeps_the_post(): void
    {
        $tenant = $this->shop();

        foreach (['cpphoto' => 'cpphoto', 'cpschedcustom' => 'cpschedhours', 'cpadd' => 'cpcapture', null => 'chanpost'] as $entry => $step) {
            $this->draftPost($tenant);
            if ($entry !== '') {
                $this->tap($tenant, $entry);
            } else {
                app(WizardState::class)->arm($this->admin(), 'chanpost');
            }
            $this->assertSame($step, $this->admin()->meta['awaiting'] ?? null, "{$step} armed");

            $this->tap($tenant, 'cancel');

            $meta = $this->admin()->meta;
            $this->assertSame('پست آماده', $meta['pending_post']['message'] ?? null, "{$step}: the post survives");
            $this->assertCount(2, $this->draftButtons('pending_post'), "{$step}: with its buttons");
            $this->assertTrue($meta['pending_post']['pin'] ?? false, "{$step}: and its pin");
            $this->assertNull($meta['awaiting'] ?? null, "{$step}: the step itself is closed");
        }
    }

    /** «🧪 ارسال آزمایشی» of a photo broadcast carries the same rows under the photo. */
    public function test_the_test_send_of_a_photo_broadcast_carries_every_row(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['pending_broadcast' => [
            'seg' => 'all', 'message' => 'کپشن', 'photo' => 'AgACphoto', 'no_preview' => false, 'parse_mode' => null,
            'button' => [
                ['kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید'],
                ['kind' => 'menu', 'id' => 'wallet', 'label' => '👛 کیف', 'same_row' => true],
                ['kind' => 'url', 'label' => '📣 کانال', 'url' => 'https://t.me/chan'],
            ],
        ]]]);

        $body = $this->tap($tenant, 'bctest');

        // A photo goes up as multipart; its reply_markup is one form field.
        $this->assertSame(1, preg_match('/sendPhoto\n.*?name="reply_markup"\r\n\r\n(\{.*?\})\r\n--/s', $body, $m), 'the photo carries a keyboard');
        $this->assertSame([['🛒 خرید', '👛 کیف'], ['📣 کانال']], $this->labels(json_decode($m[1], true)['inline_keyboard']));
        $this->assertStringContainsString('ارسال آزمایشی', $body);
    }

    // ── what leaves the composer ───────────────────────────────────────

    public function test_a_scheduled_broadcast_carries_the_whole_list(): void
    {
        $tenant = $this->shop();
        $this->compose($tenant);
        $this->tap($tenant, 'bcbtn:buy');
        $this->tap($tenant, 'bcbtnadd');
        $this->tap($tenant, 'bcbtn:wallet');
        $this->tap($tenant, 'bcbtnplace:same');

        $this->tap($tenant, 'bcschedgo:6');

        $row = ScheduledBroadcast::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertCount(2, $row->button);
        $this->assertSame([['buy', 'wallet']], array_map(
            fn (array $r) => array_column($r, 'id'),
            BroadcastButton::rows($row->button),
        ));
    }

    public function test_a_channel_post_gets_the_same_list_with_deep_links(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['pending_post' => [
            'targets' => [], 'message' => 'پست', 'photo' => null, 'parse_mode' => null,
            'no_preview' => false, 'pin' => false, 'button' => null,
        ]]]);

        $this->assertStringContainsString('cpbtnadd', $this->tap($tenant, 'cpbutton'));
        $this->tap($tenant, 'cpbtnadd');
        $this->tap($tenant, 'cpbtn:buy');
        $this->tap($tenant, 'cpbtnadd');
        $this->tap($tenant, 'cpbtnurl');
        $this->type($tenant, 'سایت');
        $this->type($tenant, 'https://example.com');
        $this->tap($tenant, 'cpbtnplace:same');

        $this->assertCount(1, BroadcastButton::rows($this->admin()->meta['pending_post']['button']));
        $this->assertCount(2, $this->draftButtons('pending_post'));

        $keyboard = BroadcastButton::keyboardRows($this->admin()->meta['pending_post']['button'], 'blbot1');
        $this->assertSame('https://t.me/blbot1?start=menu_buy', $keyboard[0][0]->url);
        $this->assertSame('https://example.com', $keyboard[0][1]->url);

        $this->tap($tenant, 'cpbtnrm:'.$this->uidAt(1, 'pending_post'));
        $this->assertCount(1, $this->draftButtons('pending_post'));
    }

    /** «🎨» — «بتونیم دکمه زیر پست رو رنگی کنیم»: each tap is the next colour, and the post wears it. */
    public function test_a_channel_post_button_can_be_coloured(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['pending_post' => [
            'targets' => [], 'message' => 'پست', 'photo' => null, 'parse_mode' => null,
            'no_preview' => false, 'pin' => false, 'button' => null,
        ]]]);
        $this->tap($tenant, 'cpbtnadd');
        $this->tap($tenant, 'cpbtn:buy');
        $uid = $this->uidAt(0, 'pending_post');

        $list = $this->tap($tenant, "cpbtnclr:{$uid}");
        $this->assertSame('primary', $this->draftButtons('pending_post')[0]['style'] ?? null);
        $palette = array_values(array_filter(array_merge(...$this->keyboardIn($list, 'editMessageText')), fn (array $b) => ($b['callback_data'] ?? '') === "cpbtnclr:{$uid}"));
        $this->assertSame('primary', $palette[0]['style'] ?? null, 'the 🎨 wears the colour it set');

        $this->tap($tenant, "cpbtnclr:{$uid}");
        $this->assertSame('success', $this->draftButtons('pending_post')[0]['style'] ?? null);
        $this->tap($tenant, "cpbtnclr:{$uid}");
        $this->assertSame('danger', $this->draftButtons('pending_post')[0]['style'] ?? null);

        $keyboard = BroadcastButton::keyboardRows($this->admin()->meta['pending_post']['button'], 'blbot1');
        $this->assertSame('danger', $keyboard[0][0]->style, 'the channel post goes out red');
        $this->assertSame('https://t.me/blbot1?start=menu_buy', $keyboard[0][0]->url);

        $this->tap($tenant, "cpbtnclr:{$uid}");
        $this->assertArrayNotHasKey('style', $this->draftButtons('pending_post')[0], 'and back to no colour');
    }

    public function test_an_unknown_colour_is_dropped_and_a_coloured_twin_is_still_a_duplicate(): void
    {
        $this->assertArrayNotHasKey('style', BroadcastButton::normalize(['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید', 'style' => 'rainbow']));
        $this->assertTrue(BroadcastButton::same(
            ['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید', 'style' => 'success'],
            ['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید'],
        ));
    }

    // ── the job ─────────────────────────────────────────────────────────

    private function queueSent(Nutgram $fake): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(200, [], json_encode([
            'ok' => true, 'result' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
        ])));
    }

    /** Run one chunk job against a fake bot and return the keyboard it sent. */
    private function deliver(Tenant $tenant, BroadcastMessageJob $job): array
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueSent($fake);

        $job->handle();

        $body = '';
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body .= $r['request']->getUri()->getPath()."\n".TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $this->keyboardIn($body, 'sendMessage');
    }

    public function test_the_job_renders_the_keyboard_row_by_row(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $keyboard = $this->deliver($tenant, new BroadcastMessageJob(
            $tenant->id, [5001], 'سلام', null, 'batch-rows',
            button: [
                ['kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید'],
                ['kind' => 'menu', 'id' => 'wallet', 'label' => '💰 کیف پول', 'same_row' => true],
                ['kind' => 'url', 'label' => '📣 کانال', 'url' => 'https://t.me/chan', 'style' => 'success'],
            ],
        ));

        $this->assertSame([['🛒 خرید', '💰 کیف پول'], ['📣 کانال']], $this->labels($keyboard));
        $this->assertSame('success', $keyboard[1][0]['style'] ?? null, 'a colour survives the queue');
        $this->assertArrayNotHasKey('style', $keyboard[0][0]);
        $this->assertSame('menu:buy', $keyboard[0][0]['callback_data']);
        $this->assertSame('https://t.me/chan', $keyboard[1][0]['url']);
    }

    /**
     * A job queued by the previous release — or a raffle announcement, or a row scheduled last week —
     * carries ONE button as that button's own array. It must still arrive with its button.
     */
    public function test_a_legacy_single_button_payload_still_delivers(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        // Round-tripped through serialize(), the way the queue stores it.
        $job = unserialize(serialize(new BroadcastMessageJob(
            $tenant->id, [5001], 'سلام', null, 'batch-legacy',
            button: ['kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید سرویس'],
        )));

        $keyboard = $this->deliver($tenant, $job);

        $this->assertSame([['🛒 خرید سرویس']], $this->labels($keyboard));
        $this->assertSame('menu:buy', $keyboard[0][0]['callback_data']);
    }

    /**
     * A row scheduled by the previous release holds ONE button as that button's own array. The cron
     * hands it to the job untouched, and the job still draws it.
     */
    public function test_a_broadcast_scheduled_before_the_list_still_goes_out_with_its_button(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        ScheduledBroadcast::create([
            'tenant_id' => $tenant->id, 'segment' => 'all', 'message' => 'قدیمی',
            'button' => ['kind' => 'url', 'label' => '📣 کانال', 'url' => 'https://t.me/chan'],
            'send_at' => now()->subMinute(), 'admin_chat_id' => self::ADMIN,
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertSuccessful();

        $pushed = null;
        Queue::assertPushed(BroadcastMessageJob::class, function (BroadcastMessageJob $job) use (&$pushed) {
            $pushed = $job;

            return true;
        });
        $this->assertSameIgnoringKeyOrder(['kind' => 'url', 'label' => '📣 کانال', 'url' => 'https://t.me/chan'], $pushed->button);

        $keyboard = $this->deliver($tenant, new BroadcastMessageJob(
            $tenant->id, [5001], $pushed->message, null, 'batch-cron', button: $pushed->button,
        ));
        $this->assertSame([['📣 کانال']], $this->labels($keyboard));
        $this->assertSame('https://t.me/chan', $keyboard[0][0]['url']);
    }

    public function test_a_legacy_channel_post_payload_still_delivers(): void
    {
        $tenant = $this->shop();
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueSent($fake);
        $this->queueSent($fake);

        (new ChannelPostJob($tenant->id, [['id' => '@c', 'title' => 'C']], 'پست', button: ['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید']))->handle();

        $body = '';
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body .= $r['request']->getUri()->getPath()."\n".TelegramRequests::raw($r['request'])."\n";
            }
        }
        $keyboard = $this->keyboardIn($body, 'sendMessage');
        $this->assertSame('https://t.me/blbot1?start=menu_buy', $keyboard[0][0]['url']);
    }
}
