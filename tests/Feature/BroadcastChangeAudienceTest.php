<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\CustomerSegment;
use App\Models\Order;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «👥 تغییر گیرندگان» — re-addressing a broadcast that is already written.
 *
 * Asked for by a seller who looked at «✅ ارسال به ۴۴۴۲ نفر», wanted a different group, and could only
 * cancel and write the message — its buttons, its link-preview choice — again from scratch. The
 * audience is one field of the draft, so changing it must change nothing else, and the send that
 * follows must go to the new group alone.
 *
 * The fixture: an admin (also a user of the shop, so in «all»), a customer with a live service and
 * one without. «all» = 3, «active» = 1, «noactive» = 2 — different enough that a count which was not
 * recomputed shows.
 */
class BroadcastChangeAudienceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const LIVE = 5001;

    private const IDLE = 5002;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->tenant = Tenant::create([
            'slug' => 'reaud', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'reaudbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $live = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::LIVE, 'first_name' => 'Live']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $live->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $live->id, 'order_id' => $order->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::IDLE, 'first_name' => 'Idle']);
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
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

    /** @return array<string, mixed>|null */
    private function draft(): ?array
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail()->meta['pending_broadcast'] ?? null;
    }

    /** A broadcast to everyone, with a menu button under it and link previews switched off. */
    private function composeForEveryone(): string
    {
        $this->tap('bcseg:all');
        $this->type('سلام به همه');
        $this->tap('bcbtn:buy');

        return $this->tap('bclinkpreview');
    }

    public function test_the_confirm_panel_offers_to_change_the_recipients(): void
    {
        $this->tap('bcseg:all');
        $panel = $this->type('سلام');

        $this->assertStringContainsString('تغییر گیرندگان', $panel);
        $this->assertStringContainsString('"bcaud"', $panel);
    }

    public function test_the_picker_reuses_the_audience_buttons_and_ticks_the_current_one(): void
    {
        $this->composeForEveryone();

        $picker = $this->tap('bcaud');

        foreach (['bcaudseg:all', 'bcaudseg:active', 'bcaudseg:noactive', 'bcaudseg:expired', 'aud:bcaud', 'bcaudback'] as $callback) {
            $this->assertStringContainsString($callback, $picker);
        }
        $this->assertStringContainsString('✔️ 📢 همه کاربران', $picker);
        $this->assertStringNotContainsString('"bcseg:', $picker, 'answers go to the draft, not to a fresh compose');
    }

    public function test_changing_the_audience_keeps_the_draft_and_recounts(): void
    {
        $this->assertStringContainsString('ارسال به 3 نفر', $this->composeForEveryone());
        $before = $this->draft();

        $panel = $this->tap('bcaudseg:active');

        $after = $this->draft();
        $this->assertSame('active', $after['seg']);
        $this->assertSame(1, $after['count']);
        $this->assertStringContainsString('ارسال به 1 نفر', $panel, 'the send button quotes the new audience');
        $this->assertStringNotContainsString('ارسال به 3 نفر', $panel);
        foreach (['message', 'photo', 'no_preview', 'parse_mode', 'button'] as $field) {
            $this->assertSame($before[$field] ?? null, $after[$field] ?? null, "{$field} survives the change");
        }
        $this->assertTrue($after['no_preview']);
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'nothing is armed');
    }

    public function test_the_send_after_a_change_goes_only_to_the_new_audience(): void
    {
        $this->composeForEveryone();
        $this->tap('bcaudseg:active');

        $this->tap('bcsendpin');

        Queue::assertPushed(BroadcastMessageJob::class, 1);
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'active'
            && $job->message === 'سلام به همه'
            && $job->pin === true
            && $job->noPreview === true
            && ($job->button[0]['id'] ?? null) === 'buy');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'broadcast.sent']);
    }

    public function test_cancelling_the_picker_returns_to_the_confirm_panel_with_the_old_audience(): void
    {
        $this->composeForEveryone();
        $before = $this->draft();

        $this->tap('bcaud');
        $panel = $this->tap('bcaudback');

        $this->assertSame($before, $this->draft(), 'the draft is untouched, not discarded');
        $this->assertStringContainsString('ارسال به 3 نفر', $panel);
        $this->assertStringContainsString('"bcsend"', $panel);

        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'all');
    }

    public function test_a_precise_audience_is_handed_back_to_the_draft_and_cancelable_at_every_depth(): void
    {
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'ویژه', 'discount_percent' => 10]);
        BotUser::where('telegram_id', self::IDLE)->update(['group_id' => $group->id]);
        $this->composeForEveryone();

        // ❌ لغو is on the kinds menu and on a kind's rows, not only at the top of the picker.
        $this->assertStringContainsString('bcaudback', $this->tap('aud:bcaud'));
        $this->assertStringContainsString('bcaudback', $this->tap('audk:bcaud:group'));
        $this->tap('bcaudback');
        $this->assertSame('all', $this->draft()['seg']);

        $panel = $this->tap("audp:bcaud:group:{$group->id}");

        $this->assertSame("group:{$group->id}", $this->draft()['seg']);
        $this->assertSame('سلام به همه', $this->draft()['message']);
        $this->assertStringContainsString('ارسال به 1 نفر', $panel);
        $this->assertStringNotContainsString('را ارسال کنید', $panel, 'it must not restart the compose step');
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);

        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === "group:{$group->id}");
    }

    public function test_a_saved_audience_can_re_address_the_draft_and_is_sent_to_exactly_that_audience(): void
    {
        $saved = CustomerSegment::create(['tenant_id' => $this->tenant->id, 'name' => 'بدون خرید', 'rules' => [
            'match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]],
        ]]);
        $this->composeForEveryone();

        $this->assertStringContainsString("audp:bcaud:aud:{$saved->id}", $this->tap('audk:bcaud:aud'));
        $panel = $this->tap("audp:bcaud:aud:{$saved->id}");

        $this->assertSame("aud:{$saved->id}", $this->draft()['seg']);
        $this->assertStringContainsString('بدون خرید', $panel, 'the audience is named on the confirm panel');

        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === "aud:{$saved->id}");
    }

    public function test_an_archived_saved_audience_is_not_offered_and_cannot_be_picked(): void
    {
        $saved = CustomerSegment::create(['tenant_id' => $this->tenant->id, 'name' => 'قدیمی', 'status' => CustomerSegment::ARCHIVED, 'rules' => [
            'match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]],
        ]]);
        $this->composeForEveryone();

        $this->assertStringNotContainsString("audp:bcaud:aud:{$saved->id}", $this->tap('audk:bcaud:aud'));
        $this->tap("audp:bcaud:aud:{$saved->id}");
        $this->tap("bcaudseg:aud:{$saved->id}");
        $this->assertSame('all', $this->draft()['seg']);
    }

    public function test_the_audience_list_and_a_schedule_follow_the_new_audience(): void
    {
        $this->composeForEveryone();
        $this->tap('bcaudseg:noactive');

        $who = $this->tap('bcwho:0');
        $this->assertStringContainsString((string) self::IDLE, $who);
        $this->assertStringNotContainsString((string) self::LIVE, $who);

        $this->tap('bcschedgo:6');

        $scheduled = ScheduledBroadcast::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->assertSame('noactive', $scheduled->segment);
        $this->assertSame('buy', $scheduled->button[0]['id']);
        $this->assertTrue((bool) $scheduled->no_preview);
    }

    public function test_an_unknown_audience_is_refused_and_the_draft_kept(): void
    {
        $this->composeForEveryone();

        $out = $this->tap('bcaudseg:bogus');

        $this->assertStringContainsString('معتبر نیست', $out);
        $this->assertSame('all', $this->draft()['seg']);
    }

    /** A tap on the picker after the message went out must neither resend it nor bring it back. */
    public function test_a_stale_tap_after_sending_cannot_revive_or_resend_the_draft(): void
    {
        $this->composeForEveryone();
        $this->tap('bcaud');
        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, 1);

        foreach (['bcaudseg:active', 'bcaud', 'bcaudback', 'audp:bcaud:group:1'] as $stale) {
            $this->tap($stale);
        }
        $out = $this->tap('bcaudseg:active');

        $this->assertStringContainsString('پیامی برای ارسال نیست', $out);
        $this->assertNull($this->draft(), 'the sent draft is not resurrected');
        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, 1);
    }

    public function test_only_an_admin_can_re_address_a_draft(): void
    {
        $this->composeForEveryone();

        // A stranger, and a customer of the shop, tapping every new callback.
        foreach ([4242, self::LIVE] as $from) {
            foreach (['bcaud', 'bcaudseg:active', 'bcaudback', 'aud:bcaud'] as $data) {
                $out = $this->tap($data, $from);
                $this->assertStringNotContainsString('bcaudseg:', $out, "«{$data}» showed the picker to {$from}");
            }
        }
        $this->assertSame('all', $this->draft()['seg']);

        // An admin removed from the shop while their draft was still open loses the lever with it.
        $this->tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [1]]]);
        $this->tap('bcaudseg:active');
        $this->assertSame('all', $this->draft()['seg']);
    }

    // ── audiences that must not be accepted ─────────────────────────────

    /**
     * «⏳ منقضی‌شده» in a shop where nobody has expired yet: refused like an empty row pick is, and
     * the draft keeps the audience it had — not «✅ ارسال به 0 نفر».
     */
    public function test_an_empty_fixed_audience_is_refused_and_the_draft_keeps_its_audience(): void
    {
        $this->composeForEveryone();
        $before = $this->draft();

        $out = $this->tap('bcaudseg:expired');

        $this->assertStringContainsString('کسی نیست', $out);
        $this->assertStringNotContainsString('ارسال به 0 نفر', $out);
        $this->assertSame($before, $this->draft());

        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'all');
    }

    /**
     * A row id belongs to ONE shop. Forged straight into `bcaudseg:` (which skips AudienceScreen's
     * own tenant check) it addresses nobody here, and through the picker it is refused outright —
     * neither re-addresses the draft.
     */
    public function test_another_shops_group_cannot_be_named_as_the_new_audience(): void
    {
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'otherbot',
            'branding' => ['name' => 'Other', 'admin_ids' => [1]],
        ]);
        $theirs = UserGroup::create(['tenant_id' => $other->id, 'name' => 'VIP', 'discount_percent' => 5]);
        $this->composeForEveryone();

        $this->tap("bcaudseg:group:{$theirs->id}");
        $this->assertSame('all', $this->draft()['seg']);

        $out = $this->tap("audp:bcaud:group:{$theirs->id}");
        $this->assertStringContainsString('پیدا نشد', $out);
        $this->assertSame('all', $this->draft()['seg']);
        $this->assertSame(3, $this->draft()['count']);
    }

    /** A reseller's own bot has no resellers to address: not offered, and refused if forged. */
    public function test_a_sub_bot_is_not_offered_and_cannot_pick_the_reseller_audience(): void
    {
        $this->tenant->update(['type' => 'reseller']);
        $this->composeForEveryone();

        $this->assertStringNotContainsString('bcaudseg:reseller', $this->tap('bcaud'));

        $out = $this->tap('bcaudseg:reseller');
        $this->assertStringContainsString('معتبر نیست', $out);
        $this->assertSame('all', $this->draft()['seg']);
    }

    /** An admin without «بازاریابی» never reaches the lever, even holding a draft from before. */
    public function test_an_admin_without_the_marketing_scope_cannot_re_address_the_draft(): void
    {
        $this->composeForEveryone();
        $this->tenant->update(['branding' => [
            'name' => 'Shop', 'admin_ids' => [self::ADMIN], 'admin_scopes' => [(string) self::ADMIN => ['finance']],
        ]]);

        foreach (['bcaud', 'bcaudseg:active', 'aud:bcaud', 'audk:bcaud:group'] as $data) {
            $this->assertStringNotContainsString('bcaudseg:', $this->tap($data), "«{$data}» drew the picker");
        }
        $this->assertSame('all', $this->draft()['seg']);
    }

    // ── what the change must leave alone ────────────────────────────────

    /** A photo draft stays a photo draft, and «🧪 آزمایشی» after the change previews the same message. */
    public function test_a_photo_draft_keeps_its_photo_and_the_test_send_follows_the_new_audience(): void
    {
        $admin = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $admin->update(['meta' => ['pending_broadcast' => [
            'seg' => 'all', 'message' => 'کپشن', 'photo' => 'PHOTO_FILE_ID', 'no_preview' => false, 'parse_mode' => null, 'button' => null,
        ]]]);

        $this->tap('bcaudseg:noactive');
        $this->assertSame('PHOTO_FILE_ID', $this->draft()['photo']);
        $this->assertSame('noactive', $this->draft()['seg']);

        $test = $this->tap('bctest');
        $this->assertStringContainsString('sendPhoto', $test);
        $this->assertStringContainsString('PHOTO_FILE_ID', $test);
        $this->assertStringContainsString('ارسال به 2 نفر', $test);

        $this->tap('bcsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'noactive'
            && $job->photo === 'PHOTO_FILE_ID' && $job->message === 'کپشن');
    }

    /** The mass-forward draft has no «تغییر گیرندگان», and the new callbacks never touch it. */
    public function test_the_forward_flow_is_untouched(): void
    {
        $admin = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $forward = ['seg' => 'all', 'chat_id' => self::ADMIN, 'message_id' => 77, 'count' => 3];
        $admin->update(['meta' => ['pending_forward' => $forward]]);

        $panel = $this->tap('fwdtest');
        $this->assertStringNotContainsString('bcaud', $panel);

        foreach (['bcaud', 'bcaudseg:active', 'bcaudback'] as $data) {
            $this->assertStringContainsString('پیامی برای ارسال نیست', $this->tap($data));
        }
        $this->assertSame('all', $admin->fresh()->meta['pending_forward']['seg']);
        $this->assertNull($this->draft());

        $this->tap('fwdsend');
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'all');
    }

    /** Every callback this feature draws fits Telegram's 64-byte limit, ids included. */
    public function test_every_new_callback_fits_telegrams_limit(): void
    {
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'ویژه', 'discount_percent' => 10]);
        BotUser::where('telegram_id', self::IDLE)->update(['group_id' => $group->id]);
        $this->composeForEveryone();

        foreach (['bcaud', 'aud:bcaud', 'audk:bcaud:group', 'audk:bcaud:panel', 'audk:bcaud:plan', 'audk:bcaud:aud'] as $data) {
            preg_match_all('/"callback_data":"((?:[^"\\\\]|\\\\.)*)"/', $this->tap($data), $m);
            $this->assertNotEmpty($m[1], "«{$data}» drew no buttons");
            foreach ($m[1] as $callback) {
                $this->assertLessThanOrEqual(64, strlen(json_decode('"'.$callback.'"')), "«{$callback}» is over 64 bytes");
            }
        }
    }
}
