<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\ReplyMenu;
use App\Support\ResellerApplications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «درخواست نمایندگی» — the one customer-facing button that used to have no switch anywhere.
 *
 * It was appended to the main menu after the layout was drawn, so it was in neither of the two
 * systems that make a button switchable: not in MainMenuLayout::BUTTONS, which the «چیدمان منوی
 * کاربر» screen renders its 🟢/🔴 toggles from, and not in Switches. A shop that did not want to take
 * applications had no way to stop asking for them.
 *
 * Since the menu redesign the offer is inside «👤 حساب کاربری», with its own «پذیرش درخواست»
 * switch on the application settings. What the switch must NOT do is take an approved reseller's own
 * panel away with it.
 */
class ResellerRequestButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_offer_lives_in_the_account_screen_not_the_main_menu(): void
    {
        $tenant = $this->tenant('pro');
        $this->customer($tenant);

        $this->assertStringNotContainsString('درخواست نمایندگی', $this->tap($tenant, 'menu:main'));

        $account = $this->tap($tenant, 'menu:account');
        $this->assertStringContainsString('🤝 درخواست نمایندگی', $account);
        $this->assertStringContainsString('reseller:menu', $account);

        ResellerApplications::setClosed($tenant, true);

        $closed = $this->tap($tenant->fresh(), 'menu:account');
        $this->assertStringNotContainsString('🤝 درخواست نمایندگی', $closed);
        $this->assertStringContainsString('🧾 سوابق خرید', $closed, 'the rest of the screen is untouched');
    }

    public function test_an_old_button_cannot_file_an_application_after_the_offer_is_switched_off(): void
    {
        // The button outlives the switch: it sits in a message from last week, and scrolling up to it
        // must not create a pending row the shop has no intention of answering.
        $tenant = $this->tenant('pro');
        $customer = $this->customer($tenant);
        ResellerApplications::setClosed($tenant, true);

        $intro = $this->tap($tenant->fresh(), 'reseller:menu');
        $this->assertStringContainsString('این بخش در حال حاضر غیرفعال است', $intro);
        $this->assertStringNotContainsString('reseller:request', $intro);

        $filed = $this->tap($tenant->fresh(), 'reseller:request');
        $this->assertStringContainsString('این بخش در حال حاضر غیرفعال است', $filed);
        $this->assertNull($customer->fresh()->reseller, 'no application was created');
    }

    public function test_the_admin_can_open_and_close_applications_from_the_reseller_settings(): void
    {
        $tenant = $this->tenant('pro');

        $this->assertStringContainsString('🟢 پذیرش درخواست نمایندگی', $this->tap($tenant, 'rshub', from: 999));
        $this->assertStringContainsString('🔴 پذیرش درخواست نمایندگی', $this->tap($tenant->fresh(), 'rshapps', from: 999));
        $this->assertTrue(ResellerApplications::closed($tenant->fresh()));
        $this->assertStringContainsString('🟢 پذیرش درخواست نمایندگی', $this->tap($tenant->fresh(), 'rshapps', from: 999));
        $this->assertFalse(ResellerApplications::closed($tenant->fresh()));
    }

    /** A shop that had hidden the old «🤝 درخواست نمایندگی» menu button keeps applications closed. */
    public function test_a_shop_that_hid_the_old_menu_button_stays_closed(): void
    {
        $tenant = $this->tenant('pro');
        $tenant->update(['branding' => ['admin_ids' => [999], 'main_menu_layout' => ['rows' => [['buy'], ['reseller']], 'styles' => [], 'hidden' => ['reseller']]]]);

        $this->assertTrue(ResellerApplications::closed($tenant->fresh()));
    }

    public function test_closing_applications_leaves_an_approved_reseller_their_own_way_in(): void
    {
        $tenant = $this->tenant('pro');
        $customer = $this->customer($tenant);
        Reseller::create([
            'bot_user_id' => $customer->id,
            'parent_tenant_id' => $tenant->id,
            'tier' => 'normal',
            'status' => 'active',
            'credit' => 0,
            'discount_percent' => 15,
        ]);
        ResellerApplications::setClosed($tenant, true);

        $body = $this->tap($tenant->fresh(), 'menu:main');

        $this->assertStringContainsString('🤝 مدیریت نمایندگی', $body, 'an approved reseller keeps the way into their panel');
        $this->assertStringNotContainsString('درخواست نمایندگی', $body);
    }

    public function test_an_approved_reseller_is_not_offered_the_application_in_their_account(): void
    {
        $tenant = $this->tenant('pro');
        $customer = $this->customer($tenant);
        Reseller::create([
            'bot_user_id' => $customer->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'normal',
            'status' => 'active', 'credit' => 0, 'discount_percent' => 15,
        ]);

        $this->assertStringNotContainsString('درخواست نمایندگی', $this->tap($tenant->fresh(), 'menu:account'));
    }

    public function test_the_owner_is_not_offered_a_reseller_programme_of_their_own_shop(): void
    {
        $tenant = $this->tenant('pro');

        $this->assertStringNotContainsString('درخواست نمایندگی', $this->tap($tenant, 'menu:account', from: 999));
    }

    public function test_a_resellers_own_sub_bot_never_offers_the_programme(): void
    {
        $tenant = $this->tenant('pro');
        $tenant->update(['type' => 'reseller']);
        $this->customer($tenant);

        $this->assertStringNotContainsString('درخواست نمایندگی', $this->tap($tenant->fresh(), 'menu:account'));
    }

    public function test_the_bottom_keyboard_no_longer_carries_the_offer_but_an_old_keyboard_still_routes(): void
    {
        $tenant = $this->tenant('pro');
        ReplyMenu::setEnabled($tenant, true);

        $labels = [];
        foreach (ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: false)->keyboard as $row) {
            foreach ($row as $button) {
                $labels[] = $button->text;
            }
        }

        $this->assertNotContains('🤝 درخواست نمایندگی', $labels);
        $this->assertNotContains('🧾 سوابق خرید', $labels);
        // A phone still showing the pre-redesign keyboard keeps working until it is replaced.
        $this->assertSame('reseller:menu', ReplyMenu::actionFor($tenant->fresh(), '🤝 درخواست نمایندگی'));
        $this->assertSame('menu:orders', ReplyMenu::actionFor($tenant->fresh(), '🧾 سوابق خرید'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function tenant(string $plan): Tenant
    {
        return Tenant::create([
            'type' => 'seller',
            'name' => 'Shop',
            'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token',
            'status' => 'active',
            'currency' => 'IRT',
            'branding' => ['admin_ids' => [999]],
        ]);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'C']);
    }

    private function tap(Tenant $tenant, string $data, int $from = 4242): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
