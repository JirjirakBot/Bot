<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\BulkGiftScreen;
use App\Jobs\BulkServiceGiftJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\NoticeAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** Bulk service gift (هدیه گروهی سرویس): extra volume/time for every live service, or one server's. */
class BulkServiceGiftTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'gift-'.uniqid(), 'name' => 'Gift Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'branding' => ['admin_ids' => [9001]],
        ]);
    }

    private function panel(Tenant $t, string $name = 'P1', string $status = 'active'): Panel
    {
        return Panel::create([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => $status, 'audience' => 'all',
        ]);
    }

    private function account(Tenant $t, ?Panel $panel, BotUser $user, array $attrs = []): Account
    {
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $t->id, 'bot_user_id' => $user->id, 'panel_id' => $panel?->id,
            'order_id' => $order->id, 'external_id' => 'acc-'.uniqid(), 'status' => 'active',
            'used_traffic_bytes' => 0, 'data_limit_gb' => 50, 'expires_at' => now()->addDays(10),
        ], $attrs));
    }

    private function sentTexts(): array
    {
        return array_column($this->sentMessages(), 'text');
    }

    /** @return list<array{text:string, buttons:list<string>}> */
    private function sentMessages(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $markup = $body['reply_markup'] ?? null;
            if (is_string($markup)) {
                $markup = json_decode($markup, true);
            }
            $buttons = [];
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $buttons[] = (string) ($button['callback_data'] ?? '');
                }
            }
            $out[] = ['text' => (string) ($body['text'] ?? ''), 'buttons' => $buttons];
        }

        return $out;
    }

    public function test_targets_skip_services_a_gift_cannot_or_should_not_reach(): void
    {
        $t = $this->tenant();
        $p1 = $this->panel($t, 'P1');
        $p2 = $this->panel($t, 'P2');
        $down = $this->panel($t, 'Down', 'unreachable');
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 1]);
        $banned = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 2]);
        $banned->forceFill(['is_banned' => true])->save();

        $eligible = $this->account($t, $p1, $u);
        $onP2 = $this->account($t, $p2, $u);
        $limited = $this->account($t, $p1, $u, ['status' => 'limited']);   // exactly who wants extra GB
        $this->account($t, $p1, $u, ['meta' => ['trial' => true]]);         // a freebie, stays a freebie
        $this->account($t, $p1, $u, ['meta' => ['emergency' => true]]);     // short-lived by design
        $this->account($t, null, $u);                                       // pool config: no panel to extend
        $this->account($t, $down, $u);                                      // push would fail
        $this->account($t, $p1, $banned);                                   // blocked customer
        $this->account($t, $p1, $u, ['status' => 'expired']);               // not a live service

        $all = BulkServiceGiftJob::targets($t, 'all')->pluck('accounts.id')->all();
        sort($all);
        $this->assertSame([$eligible->id, $onP2->id, $limited->id], $all);

        // Scoping to one server narrows it to that server's live services.
        $this->assertSame([$onP2->id], BulkServiceGiftJob::targets($t, (string) $p2->id)->pluck('accounts.id')->all());
    }

    public function test_gifting_volume_applies_to_every_target_and_reads_as_a_gift(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 11]);
        $a = $this->account($t, $p, $u, ['data_limit_gb' => 50]);

        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, 9001, 'batch-1'))->handle();

        $order = Order::where('meta->bulk_gift_batch', 'batch-1')->first();
        $this->assertNotNull($order);
        $this->assertSame(10, (int) $order->meta['add_gb']);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame($a->id, (int) $order->meta['account_id']);
        $this->assertSame('active', $order->fresh()->status, 'the gift rides the normal provisioning path');

        $gift = array_values(array_filter($this->sentTexts(), fn ($x) => str_contains($x, 'هدیه ویژه برای شما')));
        $this->assertCount(1, $gift);
        // Naming the service is what makes the message actionable — a customer with several
        // configs gets one of these per config and must be able to tell them apart.
        $this->assertStringContainsString($a->displayName(), $gift[0]);
        $this->assertStringContainsString('حجم هدیه: 10 گیگابایت', $gift[0]);
        $this->assertStringContainsString('حجم کل سرویس: 60 گیگ', $gift[0]);
        // ...and NOT the "you upgraded" wording, which the customer never asked for.
        $this->assertStringNotContainsString('با موفقیت افزایش یافت', $gift[0]);
    }

    public function test_a_customer_with_several_configs_can_tell_the_gifts_apart(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 41]);
        $home = $this->account($t, $p, $u, ['meta' => ['label' => 'کانفیگ خانه']]);
        $mobile = $this->account($t, $p, $u, ['meta' => ['label' => 'کانفیگ موبایل']]);

        (new BulkServiceGiftJob($t->id, 'all', 'gb', 5, 9001, 'batch-multi'))->handle();

        $gifts = array_values(array_filter($this->sentMessages(), fn ($m) => str_contains($m['text'], 'هدیه ویژه برای شما')));
        $this->assertCount(2, $gifts);
        $this->assertNotSame($gifts[0]['text'], $gifts[1]['text'], 'two identical DMs would be indistinguishable');

        // Naming the service is not enough on its own: each DM must open ITS OWN service, so the
        // customer never has to go back and pick the right config out of «سرویس‌های من».
        $byName = [];
        foreach ($gifts as $g) {
            $byName[str_contains($g['text'], 'کانفیگ خانه') ? 'home' : 'mobile'] = $g['buttons'];
        }
        // Compared on the TARGET, so the assertion is about which service each DM opens rather than
        // about the wrapper that keeps the DM itself from being consumed (see NoticeAction).
        $target = fn (array $buttons) => array_map(fn (string $d) => (string) NoticeAction::target($d), $buttons);

        $this->assertSame(["svc:{$home->id}", "svclink:{$home->id}"], $target($byName['home']));
        $this->assertSame(["svc:{$mobile->id}", "svclink:{$mobile->id}"], $target($byName['mobile']));
    }

    public function test_gifting_time_extends_the_service(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 12]);
        $a = $this->account($t, $p, $u, ['expires_at' => now()->addDays(5)]);

        (new BulkServiceGiftJob($t->id, 'all', 'days', 7, 9001, 'batch-t'))->handle();

        $this->assertTrue($a->fresh()->expires_at->greaterThan(now()->addDays(11)));

        $gift = array_values(array_filter($this->sentTexts(), fn ($x) => str_contains($x, 'هدیه ویژه برای شما')));
        $this->assertCount(1, $gift);
        $this->assertStringContainsString($a->displayName(), $gift[0]);
        $this->assertStringContainsString('زمان هدیه: 7 روز', $gift[0]);
        $this->assertStringContainsString('تاریخ انقضای جدید', $gift[0]);
    }

    public function test_admin_gets_one_summary_not_a_sale_alert_per_service(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        foreach ([21, 22, 23] as $tid) {
            $this->account($t, $p, BotUser::create(['tenant_id' => $t->id, 'telegram_id' => $tid]));
        }

        (new BulkServiceGiftJob($t->id, 'all', 'gb', 5, 9001, 'batch-s'))->handle();

        $texts = $this->sentTexts();
        $summaries = array_values(array_filter($texts, fn ($x) => str_contains($x, 'هدیه گروهی انجام شد')));
        $this->assertCount(1, $summaries);
        $this->assertStringContainsString('تعداد سرویس‌های هدیه‌گرفته: 3', $summaries[0]);
        // Three zero-amount «🛒 خرید جدید» alerts would be pure noise.
        $this->assertEmpty(array_filter($texts, fn ($x) => str_contains($x, 'خرید جدید')));
    }

    public function test_rerunning_the_same_batch_does_not_gift_twice(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 31]);
        $this->account($t, $p, $u);

        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, 9001, 'batch-dup'))->handle();
        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, 9001, 'batch-dup'))->handle();

        $this->assertSame(1, Order::where('meta->bulk_gift_batch', 'batch-dup')->count());
    }

    public function test_amount_step_rejects_out_of_range_values_and_keeps_the_wizard_open(): void
    {
        $t = $this->tenant();
        $admin = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 9001]);
        $admin->update(['meta' => ['bulkgift_wizard' => ['scope' => 'all', 'scope_label' => 'همه سرورها', 'kind' => 'gb']]]);

        $this->onScreen(BulkGiftScreen::class, 'saveAmount', $this->fakeBot, $t, $admin, '0');
        $this->assertSame('bulkgiftamount', $admin->fresh()->meta['awaiting'], 're-armed so the admin can retry');
        $this->assertArrayNotHasKey('amount', $admin->fresh()->meta['bulkgift_wizard']);

        $this->onScreen(BulkGiftScreen::class, 'saveAmount', $this->fakeBot, $t, $admin->fresh(), '5000'); // over the 1000 GB cap
        $this->assertArrayNotHasKey('amount', $admin->fresh()->meta['bulkgift_wizard']);

        $this->onScreen(BulkGiftScreen::class, 'saveAmount', $this->fakeBot, $t, $admin->fresh(), '۲۵'); // Persian digits accepted
        $this->assertSame(25, $admin->fresh()->meta['bulkgift_wizard']['amount']);
    }
}
