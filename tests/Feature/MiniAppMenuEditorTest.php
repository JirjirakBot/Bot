<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The mini-app's menu editor — the API half.
 *
 * The dragging is the client's business; what is worth pinning here is who may touch it and what
 * happens to a payload the client got wrong. The mini-app authenticates with a signed initData
 * rather than a session, so there is no guard to hang a policy off: the endpoints themselves are
 * the boundary, and `isAdmin` in the bootstrap payload is only a hint for drawing the tab.
 */
class MiniAppMenuEditorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private string $token = '111111:AAaaBBbbCCccDDddEEeeFFffGGgg';

    /** @return array{0:Tenant,1:BotUser,2:BotUser} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $this->token, 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);

        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return [$tenant, $admin, $customer];
    }

    /** A validly-signed initData for one telegram id, exactly as Telegram would send it. */
    private function initData(int $telegramId): string
    {
        $fields = [
            'auth_date' => (string) time(),
            'query_id' => 'AAA',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'X'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($fields);

        $check = [];
        foreach ($fields as $k => $v) {
            $check[] = "{$k}={$v}";
        }

        $secret = hash_hmac('sha256', $this->token, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($fields);
    }

    /** One mini-app API call, signed as a given telegram id. */
    private function apiCall(string $path, int $as, array $body = [])
    {
        return $this->postJson("/app/shop/api/{$path}", array_merge(
            ['initData' => $this->initData($as)],
            $body,
        ));
    }

    public function test_the_bootstrap_says_who_may_edit_the_menu(): void
    {
        $this->world();

        $this->apiCall('me', self::ADMIN)->assertOk()->assertJson(['isAdmin' => true]);
        $this->apiCall('me', self::CUSTOMER)->assertOk()->assertJson(['isAdmin' => false]);
    }

    public function test_a_customer_cannot_read_or_write_the_menu(): void
    {
        // The flag in `me` is a hint for the UI; a client that ignores it must still be refused.
        $this->world();

        $this->apiCall('menu', self::CUSTOMER)->assertForbidden();
        $this->apiCall('menuSave', self::CUSTOMER, ['rows' => [['buy']]])->assertForbidden();
    }

    public function test_the_editor_is_given_the_layout_with_its_labels(): void
    {
        [$tenant] = $this->world();

        $body = $this->apiCall('menu', self::ADMIN)->assertOk()->json();

        $this->assertSame(MainMenuLayout::forTenant($tenant)['rows'], $body['rows']);
        $this->assertSame(MainMenuLayout::BUTTONS, $body['labels']);
        $this->assertArrayHasKey('styleLabels', $body);
    }

    public function test_a_reordered_layout_is_stored_and_answered_with_what_was_stored(): void
    {
        [$tenant] = $this->world();

        $body = $this->apiCall('menuSave', self::ADMIN, [
            'rows' => [['wallet', 'buy'], ['services']],
            'styles' => ['buy' => 'success'],
            'hidden' => ['lottery'],
        ])->assertOk()->json();

        // The first row is what the admin dragged; everything they did not mention is appended by
        // normalize() rather than lost.
        $this->assertSame(['wallet', 'buy'], $body['rows'][0]);
        $this->assertSame('success', $body['styles']['buy']);
        $this->assertContains('lottery', $body['hidden']);

        $stored = MainMenuLayout::forTenant($tenant->fresh());
        $this->assertSame(['wallet', 'buy'], $stored['rows'][0]);
        foreach (array_keys(MainMenuLayout::BUTTONS) as $id) {
            $this->assertTrue(
                collect($stored['rows'])->flatten()->contains($id),
                "{$id} disappeared from the layout",
            );
        }
    }

    /**
     * A row holds one button or a pair (the owner's rule, 2026-11-19). A wider row is refused rather
     * than trimmed: a silently dropped button would vanish from the shop's menu.
     */
    public function test_a_row_wider_than_two_buttons_is_refused_and_nothing_is_saved(): void
    {
        [$tenant] = $this->world();
        $before = MainMenuLayout::forTenant($tenant->fresh());

        $this->apiCall('menuSave', self::ADMIN, [
            'rows' => [['buy', 'wallet', 'services']],
        ])->assertStatus(422)->assertJson(['code' => 'row_too_long']);

        $this->assertSame($before, MainMenuLayout::forTenant($tenant->fresh()));

        $this->apiCall('menuSave', self::ADMIN, ['rows' => [['buy', 'wallet']]])->assertOk();
        $this->assertSame(['buy', 'wallet'], MainMenuLayout::forTenant($tenant->fresh())['rows'][0]);
    }

    public function test_a_layout_saved_with_three_to_a_row_is_split_into_pairs_in_order(): void
    {
        $layout = MainMenuLayout::normalize(['rows' => [['buy', 'wallet', 'services'], ['trial']]]);

        $this->assertSame([['buy', 'wallet'], ['services'], ['trial']], array_slice($layout['rows'], 0, 3));
        foreach ($layout['rows'] as $row) {
            $this->assertLessThanOrEqual(MainMenuLayout::PER_ROW, count($row));
        }
    }

    public function test_invented_buttons_and_duplicates_are_discarded(): void
    {
        // The payload is a client-supplied nesting of ids; nothing downstream may trust it.
        [$tenant] = $this->world();

        $this->apiCall('menuSave', self::ADMIN, [
            'rows' => [['buy', 'buy'], ['admin_panel'], ['wallet']],
            'styles' => ['buy' => 'rainbow', 'nope' => 'primary'],
            'hidden' => ['not_a_button'],
        ])->assertOk();

        $stored = MainMenuLayout::forTenant($tenant->fresh());
        $flat = collect($stored['rows'])->flatten();

        $this->assertSame(1, $flat->filter(fn ($id) => $id === 'buy')->count(), 'a duplicate must not survive');
        $this->assertFalse($flat->contains('admin_panel'));
        $this->assertSame([], $stored['styles'], 'an unknown style is not a style');
        // Nothing invented survives; only the default-off buttons the payload's rows did not hold.
        $this->assertSame(MainMenuLayout::DEFAULT_HIDDEN, $stored['hidden']);
    }

    public function test_an_empty_layout_is_refused_rather_than_reset(): void
    {
        // normalize() would rebuild the whole default layout from an empty payload, which is a reset
        // the admin did not ask for — and the shape a broken client sends.
        [$tenant] = $this->world();
        MainMenuLayout::save($tenant, ['rows' => [['wallet'], ['buy']], 'styles' => [], 'hidden' => []]);

        $this->apiCall('menuSave', self::ADMIN, ['rows' => []])->assertStatus(422);

        $this->assertSame(['wallet'], MainMenuLayout::forTenant($tenant->fresh())['rows'][0]);
    }

    public function test_hiding_a_button_takes_it_off_the_customers_menu(): void
    {
        // The point of the whole screen: what is saved here is what a customer is drawn.
        [$tenant] = $this->world();

        $this->apiCall('menuSave', self::ADMIN, [
            'rows' => [['buy'], ['wallet']],
            'hidden' => ['wallet'],
        ])->assertOk();

        $rows = MainMenuLayout::visibleRows(
            MainMenuLayout::forTenant($tenant->fresh()),
            array_keys(MainMenuLayout::BUTTONS),
        );

        $this->assertNotContains('wallet', collect($rows)->flatten()->all());
        $this->assertContains('buy', collect($rows)->flatten()->all());
    }

    // ── reachable even when the shop has no customer web app ─────────────

    /**
     * The hole this closes: the editor used to be gated on `MiniApp::offered()`.
     *
     * A seller who switches «🚀 مینی‌اپ» off for customers is exactly the seller most likely to be
     * rearranging the customer menu — and for them the page 404'd and every API call was refused. The
     * feature existed and was unreachable, with nothing on screen to explain why.
     */
    public function test_the_editor_opens_for_an_admin_when_the_mini_app_is_off_for_customers(): void
    {
        [$tenant] = $this->world();
        $this->hideMiniAppButton($tenant);

        $this->assertFalse(MiniApp::offered($tenant->fresh()), 'the shop has opted its customers out');

        // The customer-facing page stays closed; the editor's own entrance opens.
        $this->get('/app/shop')->assertNotFound();
        $this->get('/app/shop?tab=menu')->assertOk();

        $this->apiCall('menu', self::ADMIN)->assertOk();
        $this->apiCall('menuSave', self::ADMIN, ['rows' => [['wallet'], ['buy']]])->assertOk();
    }

    public function test_a_customer_endpoint_stays_closed_for_a_shop_that_opted_out(): void
    {
        // Ungating the ADMIN path must not ungate the customer one — that switch is how a seller opts
        // out, and it still has to mean something.
        [$tenant] = $this->world();
        $this->hideMiniAppButton($tenant);

        $this->apiCall('me', self::ADMIN)->assertNotFound();
        $this->apiCall('me', self::CUSTOMER)->assertNotFound();
    }

    public function test_a_customer_still_cannot_use_the_editor_entrance(): void
    {
        // The `?tab=menu` flag decides whether an inert shell is rendered. It is not authorisation.
        [$tenant] = $this->world();
        $this->hideMiniAppButton($tenant);

        $this->apiCall('menu', self::CUSTOMER)->assertForbidden();
        $this->apiCall('menuSave', self::CUSTOMER, ['rows' => [['buy']]])->assertForbidden();
    }

    public function test_the_editor_payload_says_whether_customers_have_the_app(): void
    {
        // The client runs the editor on its own when this is false — there are no customer tabs to
        // switch to, and `me` would answer 404.
        [$tenant] = $this->world();

        $this->assertTrue($this->apiCall('menu', self::ADMIN)->json('offered'));

        $this->hideMiniAppButton($tenant);
        $this->assertFalse($this->apiCall('menu', self::ADMIN)->json('offered'));
    }

    /** The admin editor URL ignores the customer switch; the customer URL does not. */
    public function test_only_the_admin_url_survives_the_customer_switch(): void
    {
        [$tenant] = $this->world();
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);

        $this->assertSame('https://shop.example.com/app/shop', MiniApp::url($tenant->fresh()));

        $this->hideMiniAppButton($tenant);

        $this->assertNull(MiniApp::url($tenant->fresh()), 'customers opted out');
        $this->assertSame('https://shop.example.com/app/shop?tab=menu', MiniApp::adminUrl($tenant->fresh()));
    }

    public function test_without_a_public_https_address_there_is_no_editor_link_to_give(): void
    {
        // Telegram refuses to load a Web App over http, and a link it cannot load is worse than none.
        [$tenant] = $this->world();
        config(['services.telegram.webhook_base_url' => 'http://localhost:8091']);

        $this->assertNull(MiniApp::adminUrl($tenant->fresh()));
    }

    /** «مینی‌اپ برای مشتری‌ها» off is how a shop opts its customers out (the menu button is a separate, default-off shortcut). */
    private function hideMiniAppButton(Tenant $tenant): void
    {
        MiniApp::setClosed($tenant, true);
    }

    /**
     * «🛍 سرویس‌های آماده» ships off. The editor is told so, a save that switches it on keeps it on —
     * through the next save of the same page too — and one that switches it off again is obeyed.
     */
    public function test_the_store_shortcut_ships_off_and_the_sellers_choice_survives_saves(): void
    {
        [$tenant] = $this->world();

        $body = $this->apiCall('menu', self::ADMIN)->assertOk()->json();
        $this->assertContains('store', $body['hidden']);
        $this->assertContains('store', collect($body['rows'])->flatten()->all());

        $on = array_values(array_diff($body['hidden'], ['store']));
        $saved = $this->apiCall('menuSave', self::ADMIN, ['rows' => $body['rows'], 'styles' => [], 'hidden' => $on])->assertOk()->json();
        $this->assertNotContains('store', $saved['hidden']);
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'));

        // The next save from the same editor, the shortcut moved to the top.
        $rows = array_merge([['store']], array_values(array_filter(array_map(
            fn (array $row) => array_values(array_diff($row, ['store'])),
            $saved['rows'],
        ))));
        $this->apiCall('menuSave', self::ADMIN, ['rows' => $rows, 'styles' => [], 'hidden' => $saved['hidden']])->assertOk();
        $stored = MainMenuLayout::forTenant($tenant->fresh());
        $this->assertSame(['store'], $stored['rows'][0]);
        $this->assertTrue(MainMenuLayout::isVisible($stored, 'store'));

        $this->apiCall('menuSave', self::ADMIN, ['rows' => $rows, 'styles' => [], 'hidden' => ['store']])->assertOk();
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'));
    }

    public function test_an_admin_without_the_settings_scope_cannot_edit_the_menu(): void
    {
        [$tenant] = $this->world();
        $tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'admin_scopes' => [(string) self::ADMIN => ['tickets']]]]);
        $before = MainMenuLayout::forTenant($tenant->fresh());

        $this->apiCall('menu', self::ADMIN)->assertForbidden();
        $this->apiCall('menuSave', self::ADMIN, ['rows' => [['buy']]])->assertForbidden();

        $this->assertSame($before, MainMenuLayout::forTenant($tenant->fresh()));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'menu.layout_saved']);

        // …and the app is told, so it draws no editor entry for this helper.
        $this->assertFalse($this->apiCall('me', self::ADMIN)->assertOk()->json('canEditMenu'));
    }

    public function test_a_saved_menu_is_audited_with_the_admin_who_saved_it(): void
    {
        $this->world();

        $this->apiCall('menuSave', self::ADMIN, ['rows' => [['buy', 'wallet']]])->assertOk();

        $log = AuditLog::where('action', 'menu.layout_saved')->firstOrFail();
        $this->assertSame(self::ADMIN, (int) $log->actor_id);
    }
}
