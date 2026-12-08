<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Support\ResellerProgram;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🗑 حذف نماینده» — «تو بخش نمایندگی اگه دکمه حذف نماینده اضافه بشه میتونه کارآمد باشه».
 *
 * The semantics, each asserted below:
 *  • the reseller row is SOFT-deleted — gone from every list and lookup, its ledger kept;
 *  • their bots are suspended, not deleted — customers and services stay exactly where they were;
 *  • the person is an ordinary customer again, and the same person can be made a reseller again;
 *  • remaining credit moves to their wallet; a DEBT blocks the plain delete and is only ever written
 *    off by a separate, explicit tap that carries the exact figure;
 *  • owner-only, this shop's resellers only, audited, and a second tap on a stale button is harmless.
 */
class ResellerRemovalTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const PERSON = 7771;

    private int $shops = 0;

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser,bots:list<Tenant>} */
    private function world(int $credit = 100000, int $bots = 2): array
    {
        $n = ++$this->shops;
        $parent = Tenant::create([
            'slug' => "rrm{$n}", 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => "1:RRM{$n}", 'bot_username' => "rrm_bot{$n}",
            'branding' => ['name' => 'Acme', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::PERSON, 'first_name' => 'Soheyl']);
        $user->forceFill(['role' => 'reseller'])->save();
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id, 'status' => 'active',
            'tier' => 'advanced', 'credit_ceiling' => 1000000, 'credit' => $credit, 'discount_percent' => 15,
            'max_bots' => 3, 'email' => "soheyl{$n}@example.test", 'password' => 'secret-pass',
            'panel_token' => "tok{$n}".str_repeat('x', 30), 'api_enabled' => true,
        ]);

        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => "http://p{$n}.test",
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $made = [];
        for ($i = 1; $i <= $bots; $i++) {
            $bot = Tenant::create([
                'slug' => "rrm{$n}sub{$i}", 'name' => "Sub{$i}", 'type' => 'reseller', 'currency' => 'IRT',
                'status' => 'active', 'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id,
                'bot_token' => "2:SUB{$n}{$i}", 'bot_username' => "rrm_sub{$n}{$i}", 'branding' => ['name' => "Sub{$i}"],
            ]);
            // Each bot: two customers, one of them with a live service and one with an expired one.
            foreach ([1, 2] as $c) {
                $customer = BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => 50000 + $n * 100 + $i * 10 + $c, 'first_name' => 'C']);
                $order = Order::create([
                    'tenant_id' => $bot->id, 'bot_user_id' => $customer->id, 'type' => 'new',
                    'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
                ]);
                Account::create([
                    'tenant_id' => $bot->id, 'bot_user_id' => $customer->id, 'panel_id' => $panel->id,
                    'order_id' => $order->id, 'external_id' => "u{$n}{$i}{$c}", 'configs' => [],
                    'data_limit_gb' => 10, 'expires_at' => now()->addDays($c === 1 ? 10 : -1),
                    'status' => $c === 1 ? 'active' : 'expired',
                ]);
            }
            $made[] = $bot;
        }

        return ['parent' => $parent, 'reseller' => $reseller, 'user' => $user, 'bots' => $made];
    }

    // ── the button and the confirmation ────────────────────────────────

    public function test_the_detail_card_offers_delete_and_the_confirmation_states_the_consequences(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();

        $this->assertStringContainsString("aresdelask:{$r->id}", $this->tap($parent, "adminres:{$r->id}"));

        $confirm = $this->tap($parent, "aresdelask:{$r->id}");
        $this->assertStringContainsString('100,000 تومان', $confirm);
        $this->assertStringContainsString('کیف پول', $confirm, 'says where the credit goes');
        $this->assertStringContainsString('۲ ربات فعال', $confirm);
        $this->assertStringContainsString('مشتریان ربات‌هایش: ۴', $confirm);
        $this->assertStringContainsString('سرویس‌ها: ۴ (۲ فعال)', $confirm);
        $this->assertStringContainsString('معلق می‌شوند، حذف نمی‌شوند', $confirm);
        $this->assertStringContainsString("aresdelok:{$r->id}", $confirm);
        $this->assertStringContainsString("adminres:{$r->id}", $confirm, 'a way out');
        $this->assertNotNull(Reseller::find($r->id), 'the first tap only asks');
    }

    public function test_cancelling_the_confirmation_changes_nothing(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();

        $this->tap($parent, "aresdelask:{$r->id}");
        $detail = $this->tap($parent, "adminres:{$r->id}");

        $this->assertStringContainsString('🤝 نماینده', $detail);
        $this->assertNotNull(Reseller::find($r->id));
        $this->assertSame(100000, (int) $r->fresh()->credit);
    }

    // ── what the removal does ──────────────────────────────────────────

    public function test_removing_a_reseller_hides_the_row_and_keeps_everyone_elses_data(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user, 'bots' => $bots] = $this->world();

        $list = $this->tap($parent, "aresdelok:{$r->id}");

        // The row: hidden, not destroyed.
        $this->assertNull(Reseller::find($r->id));
        $trashed = Reseller::withTrashed()->find($r->id);
        $this->assertNotNull($trashed);
        $this->assertTrue($trashed->trashed());
        $this->assertNull($trashed->email);
        $this->assertNull($trashed->panel_token);
        $this->assertFalse((bool) $trashed->api_enabled);

        // The bots: suspended, with their customers and services intact.
        foreach ($bots as $bot) {
            $this->assertSame('suspended', $bot->fresh()->status);
            $this->assertNull($bot->fresh()->removed_at, 'a bot is switched off, never deleted');
        }
        $botIds = array_map(fn (Tenant $b) => $b->id, $bots);
        $this->assertSame(4, BotUser::acrossTenants()->whereIn('tenant_id', $botIds)->count());
        $this->assertSame(4, Account::acrossTenants()->whereIn('tenant_id', $botIds)->count());
        $this->assertSame(2, Account::acrossTenants()->whereIn('tenant_id', $botIds)->where('status', 'active')->count());

        // The person: an ordinary customer, with their prepaid credit in their wallet.
        $this->assertSame('customer', $user->fresh()->role);
        $this->assertNull($user->fresh()->reseller);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, (int) $trashed->credit);
        $this->assertSame(-100000, (int) ResellerTransaction::where('reseller_id', $r->id)->latest('id')->value('amount'));

        // The record.
        $audit = AuditLog::where('tenant_id', $parent->id)->where('action', 'reseller.deleted')->firstOrFail();
        $this->assertSame(100000, $audit->changes['credit_moved_to_wallet']);
        $this->assertSame($botIds, $audit->changes['bots_suspended']);

        // The list no longer shows them.
        $this->assertStringNotContainsString("adminres:{$r->id}", $list);
        $this->assertStringNotContainsString("adminres:{$r->id}", $this->tap($parent, 'admin:resellers'));
    }

    public function test_the_removed_resellers_bots_do_not_come_back_on_a_status_resync(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'bots' => $bots] = $this->world();
        $this->tap($parent, "aresdelok:{$r->id}");

        foreach ($bots as $bot) {
            $bot->fresh()->syncResellerBotStatus();
            $this->assertSame('suspended', $bot->fresh()->status, 'no owner left means no running bot');
        }
        $this->assertStringContainsString('پیدا نشد', $this->tap($parent, "aresreac:{$r->id}"), 'nothing can reactivate a removed row');
    }

    // ── debt ────────────────────────────────────────────────────────────

    public function test_a_debt_blocks_the_plain_delete_and_is_only_written_off_by_its_exact_figure(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world(credit: -50000);

        $confirm = $this->tap($parent, "aresdelask:{$r->id}");
        $this->assertStringContainsString('بدهی: 50,000 تومان', $confirm);
        $this->assertStringContainsString("aresdelwo:{$r->id}:50000", $confirm);
        $this->assertStringNotContainsString("aresdelok:{$r->id}", $confirm, 'no plain delete while in debt');

        // The plain button from an older screen (drawn before the debt), and a stale write-off figure.
        $this->tap($parent, "aresdelok:{$r->id}");
        $this->assertNotNull(Reseller::find($r->id), 'a debt is never dropped silently');
        $refused = $this->tap($parent, "aresdelwo:{$r->id}:30000");
        $this->assertNotNull(Reseller::find($r->id), 'not written off at a figure the owner did not see');
        $this->assertStringContainsString("aresdelwo:{$r->id}:50000", $refused, 'the screen is redrawn with the real figure');

        $this->tap($parent, "aresdelwo:{$r->id}:50000");

        $this->assertNull(Reseller::find($r->id));
        $row = ResellerTransaction::where('reseller_id', $r->id)->latest('id')->firstOrFail();
        $this->assertSame(50000, (int) $row->amount);
        $this->assertSame('adjustment', $row->type);
        $this->assertStringContainsString('بخشودگی بدهی', (string) $row->description);
        $this->assertSame(0, (int) Reseller::withTrashed()->find($r->id)->credit);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'a debt is not turned into wallet money');
        $this->assertSame(50000, AuditLog::where('action', 'reseller.deleted')->firstOrFail()->changes['debt_written_off']);
    }

    // ── guards ──────────────────────────────────────────────────────────

    public function test_a_second_tap_on_a_stale_button_does_nothing_twice(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world();

        $this->tap($parent, "aresdelok:{$r->id}");
        $second = $this->tap($parent, "aresdelok:{$r->id}");
        $this->tap($parent, "aresdelask:{$r->id}");

        $this->assertStringContainsString('پیدا نشد', $second);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance, 'the credit moved once');
        $this->assertSame(1, AuditLog::where('action', 'reseller.deleted')->count());
    }

    public function test_another_shop_cannot_remove_this_shops_reseller(): void
    {
        ['reseller' => $r] = $this->world();
        ['parent' => $other] = $this->world();

        $this->tap($other, "aresdelask:{$r->id}");
        $this->tap($other, "aresdelok:{$r->id}");

        $this->assertNotNull(Reseller::find($r->id));
    }

    public function test_only_the_owner_can_remove_a_reseller(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'bots' => $bots] = $this->world();

        // A customer of the shop…
        $this->tap($parent, "aresdelok:{$r->id}", self::PERSON);
        // …and the reseller themselves, from their own bot.
        $this->tap($bots[0], "aresdelok:{$r->id}", self::PERSON);
        // …and a scoped admin without the people section.
        $parent->update(['branding' => array_merge($parent->branding, [
            'admin_ids' => [self::OWNER, 901], 'admin_scopes' => ['901' => ['support']],
        ])]);
        $this->tap($parent->fresh(), "aresdelok:{$r->id}", 901);

        $this->assertNotNull(Reseller::find($r->id));
    }

    public function test_writing_off_a_debt_also_needs_the_finance_section(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world(credit: -20000);
        $parent->update(['branding' => array_merge($parent->branding, [
            'admin_ids' => [self::OWNER, 902], 'admin_scopes' => ['902' => ['users']],
        ])]);

        $this->tap($parent->fresh(), "aresdelwo:{$r->id}:20000", 902);
        $this->assertNotNull(Reseller::find($r->id), 'a people-only admin cannot forgive money');

        $this->tap($parent->fresh(), "aresdelwo:{$r->id}:20000");
        $this->assertNull(Reseller::find($r->id));
    }

    // ── afterwards ──────────────────────────────────────────────────────

    public function test_the_same_person_can_be_made_a_reseller_again(): void
    {
        ['parent' => $parent, 'reseller' => $r, 'user' => $user] = $this->world(credit: 0);
        $this->tap($parent, "aresdelok:{$r->id}");

        [$again, $activated] = ResellerProgram::enroll($user->fresh(), $parent->fresh());

        $this->assertTrue($activated);
        $this->assertNotSame($r->id, $again->id, 'a fresh reseller, not the removed one revived');
        $this->assertSame('active', $again->status);
        $this->assertSame(0, (int) $again->credit);
        $this->assertSame('reseller', $user->fresh()->role);
        $this->assertSame($again->id, $user->fresh()->reseller?->id);
        $this->assertStringContainsString("adminres:{$again->id}", $this->tap($parent, 'admin:resellers'));
    }

    public function test_the_list_explains_its_markers(): void
    {
        ['parent' => $parent, 'reseller' => $r] = $this->world();
        $suspendedUser = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8811, 'first_name' => 'Moshak']);
        Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $suspendedUser->id, 'status' => 'suspended']);

        $list = $this->tap($parent, 'admin:resellers');

        // A refused application is no longer on this list (its row is soft-deleted), so 🔴 means one thing.
        $this->assertStringContainsString('· 🔴 تعلیق‌شده\n', $list, 'a legend line');
        $this->assertStringContainsString('🔴 Moshak · تعلیق', $list, 'the word on the button itself');
        $this->assertStringContainsString('🟢 Soheyl · فعال', $list);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class);
        // As the webhook runs it: every query scoped to the bot the update arrived on.
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
