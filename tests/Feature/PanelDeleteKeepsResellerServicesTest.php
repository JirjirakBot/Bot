<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Services\PanelTeardown;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Deleting a panel or a location must count the services a RESELLER sold on it.
 *
 * A reseller sub-bot sells on its parent seller's panels, but its customers' accounts carry the
 * sub-bot's tenant_id. The admin taps delete inside the parent's tenant context, where the
 * BelongsToTenant scope hides those rows — so the «does this panel still carry live services?»
 * guard saw zero, and `accounts.panel_id` being cascadeOnDelete took every one of the reseller's
 * customers' services with the panel. And the guard only held while the panel was `active`: after
 * the admin followed the bot's own advice and disabled the panel first, the delete cascaded
 * whatever was on it.
 */
class PanelDeleteKeepsResellerServicesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7301;

    private static int $updateId = 91000;

    private Tenant $parent;

    private Tenant $sub;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parent = Tenant::create([
            'slug' => 'pdel', 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TEST',
            'branding' => ['name' => 'S', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Owner']);
        $this->sub = Tenant::create([
            'slug' => 'pdelsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->parent->id, 'currency' => 'IRT', 'bot_token' => '2:SUB',
            'branding' => ['name' => 'Sub'],
        ]);
    }

    private function panel(string $status = 'active'): Panel
    {
        return Panel::create([
            'tenant_id' => $this->parent->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'https://p.test', 'username' => 'a', 'password' => 'b',
            'status' => $status, 'audience' => 'all',
        ]);
    }

    private function resellerAccount(Panel $panel, string $status = 'active', ?int $locationId = null): Account
    {
        $user = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => random_int(10000, 99999)]);
        $order = Order::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 10000, 'currency' => 'IRT',
        ]);

        return Account::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id,
            'location_id' => $locationId, 'external_id' => 'r'.$user->id, 'status' => $status,
        ]);
    }

    private function tap(string $data): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->parent);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'callback_query' => [
                'id' => (string) self::$updateId, 'chat_instance' => '1',
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ], Update::class));
    }

    private function sent(string $method): string
    {
        $text = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (str_contains((string) ($r['request']?->getUri() ?? ''), $method)) {
                $text .= (string) (TelegramRequests::decode($r['request'])['text'] ?? '')."\n";
            }
        }

        return $text;
    }

    public function test_a_reseller_customers_live_service_blocks_the_panel_delete(): void
    {
        $panel = $this->panel();
        $account = $this->resellerAccount($panel);

        $this->tap("paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id), 'the panel must survive');
        $this->assertNotNull(Account::acrossTenants()->find($account->id), 'and so must the reseller customer\'s service');
    }

    /** Disabling the panel first — the bot's own advice — must not unlock the cascade. */
    public function test_a_disabled_panel_with_live_services_is_still_refused(): void
    {
        $panel = $this->panel('disabled');
        $account = $this->resellerAccount($panel, 'limited');

        $this->tap("paneldelx:{$panel->id}:all");

        $this->assertNotNull(Panel::find($panel->id));
        $this->assertNotNull(Account::acrossTenants()->find($account->id));
        $this->assertStringContainsString('1', $this->sent('answerCallbackQuery'));
    }

    /** An admin-disabled service is still somebody's service: re-enabling it is one tap. */
    public function test_a_disabled_service_counts_as_live(): void
    {
        $panel = $this->panel('disabled');
        $this->resellerAccount($panel, 'disabled');

        $this->tap("paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id));
    }

    public function test_a_panel_with_only_expired_services_still_deletes(): void
    {
        $panel = $this->panel();
        $this->resellerAccount($panel, 'expired');

        $this->tap("paneldel:{$panel->id}");

        $this->assertNull(Panel::find($panel->id));
    }

    /** The confirmation numbers are the whole decision; they must include the reseller's customers. */
    public function test_the_confirmation_counts_include_reseller_customers(): void
    {
        $panel = $this->panel();
        $this->resellerAccount($panel);
        $this->resellerAccount($panel, 'expired');

        $preview = TenantContext::for($this->parent, fn () => PanelTeardown::preview($panel));

        $this->assertSame(2, $preview['accounts']);
        $this->assertSame(1, $preview['active']);

        $this->tap("paneldelask:{$panel->id}");
        $this->assertStringNotContainsString('paneldel:', $this->lastMarkup(), 'no delete button while a service is live');
        $this->assertStringNotContainsString('paneldelx:', $this->lastMarkup());
    }

    public function test_a_reseller_customers_live_service_blocks_the_location_delete(): void
    {
        $panel = $this->panel();
        $loc = Location::create([
            'tenant_id' => $this->parent->id, 'panel_id' => $panel->id, 'name' => 'de-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);
        $account = $this->resellerAccount($panel, 'active', $loc->id);

        $this->tap("nodedel:{$loc->id}");

        $this->assertNotNull(Location::find($loc->id), 'the location must survive');
        $this->assertSame($loc->id, Account::acrossTenants()->find($account->id)->location_id);

        $this->tap("nodedelask:{$loc->id}");
        $this->assertStringContainsString('1', $this->sent('answerCallbackQuery'));
    }

    private function lastMarkup(): string
    {
        $markup = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                $m = TelegramRequests::decode($r['request'])['reply_markup'] ?? '';
                $markup = is_string($m) ? $m : (string) json_encode($m);
            }
        }

        return $markup;
    }
}
