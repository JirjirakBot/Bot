<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A reseller's own admin home — the second Stage 2 screen, and the one the rest depend on.
 *
 * Also the second domain in a row that turned out to have NO coverage. Nothing in the suite mentioned
 * this menu, despite it being the entire administrative surface a reseller sees and the thing the
 * `owner` guard draws whenever one reaches for a section that is not theirs.
 *
 * The property worth guarding hardest is what the menu does NOT show. A reseller is an admin of their
 * own bot, so nothing stops the buttons being wrong — and a link to the owner's catalog or panels here
 * would hand one reseller edit rights over the seller's products and every other reseller's supply.
 */
class ResellerMenuScreenTest extends TestCase
{
    use RefreshDatabase;

    private const RESELLER = 900;

    private int $worlds = 0;

    /** @return array{0:Tenant,1:Tenant,2:Reseller} owner, sub-bot, reseller record */
    private function world(array $resellerAttrs = []): array
    {
        $n = ++$this->worlds;
        $owner = Tenant::create([
            'slug' => "owner{$n}", 'name' => 'Owner', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "ownerbot{$n}",
            'branding' => ['name' => 'Owner', 'admin_ids' => [self::RESELLER]],
        ]);
        $sub = Tenant::create([
            'slug' => "sub{$n}", 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "2:T{$n}", 'bot_username' => "subbot{$n}",
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        $person = BotUser::create(['tenant_id' => $owner->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);

        $reseller = Reseller::create(array_merge([
            'parent_tenant_id' => $owner->id, 'tenant_id' => $sub->id, 'bot_user_id' => $person->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 250000, 'discount_percent' => 20,
        ], $resellerAttrs));

        return [$owner, $sub, $reseller];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::RESELLER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_menu_leads_with_the_credit_they_can_spend(): void
    {
        [, $sub] = $this->world();

        $body = $this->tap($sub, 'admin:menu');

        $this->assertStringContainsString('250,000', $body, 'credit is the number the whole screen is about');
        $this->assertStringContainsString('rgrp:sales', $body, 'and buying from it is one tap away, under «فروش»');
        $this->assertStringContainsString('rbuy', $this->tap($sub, 'rgrp:sales'), 'buying from it is the primary action');
    }

    public function test_the_debt_ceiling_is_shown_only_to_an_advanced_reseller_who_has_one(): void
    {
        [, $normal] = $this->world();
        $this->assertStringNotContainsString('سقف بدهی', $this->tap($normal, 'admin:menu'));

        [, $sub, $reseller] = $this->world(['tier' => 'advanced', 'credit_ceiling' => 100000]);
        $this->assertStringContainsString('سقف بدهی', $this->tap($sub, 'admin:menu'));
        $this->assertStringContainsString('100,000', $this->tap($sub, 'admin:menu'));

        // Advanced but with no ceiling set → nothing to state.
        $reseller->update(['credit_ceiling' => 0]);
        $this->assertStringNotContainsString('سقف بدهی', $this->tap($sub->fresh(), 'admin:menu'));
    }

    public function test_waiting_receipts_are_counted_on_the_button(): void
    {
        // An unreviewed card payment is a customer who has paid and is waiting, so the count belongs
        // where the reseller cannot miss it.
        [, $sub] = $this->world();
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Payment::create([
            'tenant_id' => $sub->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT', 'receipt_path' => 'r.jpg',
        ]);

        $this->assertStringContainsString('(1)', $this->tap($sub, 'admin:menu'));
    }

    public function test_the_menu_never_offers_the_owners_catalog_panels_or_pricing(): void
    {
        // The property that matters most. A reseller is an admin of their own bot, so only this menu's
        // contents stop them editing the seller's products — and one reseller changing a shared panel
        // would affect every other reseller's supply.
        [, $sub] = $this->world();

        $body = $this->tap($sub, 'admin:menu');

        foreach (['admin:panels', 'admin:plans', 'admin:cats', 'admin:tiers', 'admin:admins'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "a reseller must not reach {$forbidden}");
        }
    }

    /**
     * Discount codes ARE theirs, and this is the line between the two.
     *
     * `admin:discounts` used to be on the forbidden list above, with the owner's pricing. It is not
     * the owner's pricing: a code created here belongs to the sub-tenant, is only found by checkouts
     * in this bot, and comes out of the reseller's own margin — the reseller discounts their retail
     * price, not the cost the owner charges them. What still has to hold is the scope.
     */
    public function test_a_reseller_manages_their_own_discount_codes_and_only_their_own(): void
    {
        [$owner, $sub] = $this->world();

        $this->assertStringContainsString('admin:discounts', $this->tap($sub, 'rgrp:promo'));

        // The owner's code exists and must not be listed, let alone editable, in the reseller's bot.
        DiscountCode::create([
            'tenant_id' => $owner->id, 'code' => 'OWNERONLY', 'type' => 'percent',
            'value' => 50, 'is_active' => true,
        ]);
        DiscountCode::create([
            'tenant_id' => $sub->id, 'code' => 'MYOWN', 'type' => 'percent',
            'value' => 10, 'is_active' => true,
        ]);

        $list = $this->tap($sub, 'admin:discounts');

        $this->assertStringContainsString('MYOWN', $list);
        $this->assertStringNotContainsString('OWNERONLY', $list, "a reseller must not see the owner's codes");
    }

    public function test_a_reseller_reaching_an_owner_only_section_is_redirected_here_not_refused(): void
    {
        // This is the behaviour that forced this screen to migrate before the ~30 owner-guarded
        // domains: the owner guard answers a reseller by DRAWING this menu.
        [, $sub] = $this->world();

        // admin:texts is owner-guarded ('settings'); admin:panels is only admin-guarded, so a
        // reseller reaches their OWN (empty) panel list there rather than being redirected.
        $body = $this->tap($sub, 'admin:texts');

        $this->assertStringContainsString('مدیریت نمایندگی', $body, 'redirected to their own menu');
        $this->assertStringNotContainsString('دسترسی ندارید', $body, 'not told off');
    }

    public function test_a_stranger_gets_nothing(): void
    {
        [, $sub] = $this->world();

        $body = $this->tap($sub, 'admin:menu', from: 4242);

        $this->assertStringNotContainsString('مدیریت نمایندگی', $body);
    }

    public function test_a_sub_bot_with_no_reseller_record_still_renders(): void
    {
        // Defensive: a half-provisioned sub-tenant must show a usable screen rather than crash, so the
        // owner can see something is wrong.
        $owner = Tenant::create([
            'slug' => 'o2', 'name' => 'O', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '3:T', 'bot_username' => 'o2bot',
            'branding' => ['admin_ids' => [self::RESELLER]],
        ]);
        $orphan = Tenant::create([
            'slug' => 'orphan', 'name' => 'Orphan', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '4:T', 'bot_username' => 'orphanbot',
            'parent_tenant_id' => $owner->id, 'branding' => ['admin_ids' => [self::RESELLER]],
        ]);
        BotUser::create(['tenant_id' => $orphan->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);

        $body = $this->tap($orphan, 'admin:menu');

        $this->assertStringContainsString('مدیریت نمایندگی', $body);
        $this->assertStringContainsString('0 تومان', $body);
    }

    public function test_the_top_up_hint_is_only_written_when_the_button_exists(): void
    {
        [$owner, $sub] = $this->world();
        $with = urldecode($this->tap($sub, 'admin:menu'));
        $this->assertStringContainsString('💳 شارژ اعتبار', $with, 'the button');
        $this->assertStringContainsString('برای شارژ اعتبار', $with, 'and the hint that points at it');

        // No bot to link to: no button, so no sentence telling them to tap it.
        $owner->update(['bot_username' => '']);
        $without = urldecode($this->tap($sub->fresh(), 'admin:menu'));
        $this->assertStringNotContainsString('💳 شارژ اعتبار', $without);
        $this->assertStringNotContainsString('برای شارژ اعتبار', $without);
    }

    public function test_the_root_is_four_groups_and_each_group_holds_its_rows(): void
    {
        [, $sub] = $this->world();

        $root = $this->tap($sub, 'admin:menu');
        foreach (['rgrp:sales', 'rgrp:pay', 'rgrp:promo', 'rgrp:settings', 'admin:requests'] as $cb) {
            $this->assertStringContainsString($cb, $root);
        }
        $this->assertStringNotContainsString('rcu', $root, 'the rows moved into their groups');

        $expect = [
            'sales' => ['rbuy', 'rcu', 'rcat', 'rprice', 'admin:stats', 'reseller:limits'],
            'pay' => ['admin:paycard', 'admin:gateway', 'admin:requests'],
            'promo' => ['admin:discounts', 'admin:referral', 'admin:broadcast'],
            'settings' => ['admin:settings', 'admin:channels', 'admin:rules', 'admin:notifychannels', 'reseller:brand', 'setval:support', 'admin:dataexport'],
        ];
        foreach ($expect as $group => $callbacks) {
            // Each group opened from the root, as the reseller does: from a group the next one is
            // not a button, and its «🔙» would rightly lead to the group before (see BackTrail).
            $this->tap($sub, 'admin:menu');
            $screen = $this->tap($sub, "rgrp:{$group}");
            foreach ($callbacks as $cb) {
                $this->assertStringContainsString($cb, $screen, "{$group} -> {$cb}");
            }
            $this->assertStringContainsString('"callback_data":"admin:menu"', $screen, 'a way back');
        }
        $this->assertStringContainsString('پلن‌ها و ترتیب', $this->tap($sub, 'rgrp:sales'));
        $this->assertStringNotContainsString('محصولات و ترتیب', $this->tap($sub, 'rgrp:sales'));
    }

    public function test_an_unknown_group_or_the_owners_bot_is_refused(): void
    {
        [$owner, $sub] = $this->world();

        $this->assertStringContainsString('پیدا نشد', $this->tap($sub, 'rgrp:nope'));
        $this->assertStringNotContainsString('rbuy', $this->tap($owner, 'rgrp:sales'));
    }
}
