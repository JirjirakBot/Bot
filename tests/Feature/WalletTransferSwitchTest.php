<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\ReplyNav;
use App\Exceptions\WalletException;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\TransferLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔄 انتقال موجودی بین کاربران» — the owner's on/off switch for wallet-to-wallet transfers (12-19).
 *
 * Asked for after a second lottery ring pooled its wheel wins into one wallet by transfer. A daily cap
 * of 0 means «no cap», so until now there was no way to close transfers at all. Off must mean off at
 * every door: the bot button, the reply keyboard, the mini app and the service underneath them, so a
 * stale button or a direct API call cannot move money either.
 *
 * The switch starts OFF for every shop, existing ones included: the owner turns transfers on where they
 * are wanted, rather than finding out from the next ring that they were open.
 */
class WalletTransferSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 1;

    private const SENDER = 3201;

    private const RECIPIENT = 3202;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'xs', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:XS', 'bot_username' => 'xsbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        $sender = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::SENDER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::RECIPIENT, 'first_name' => 'Sara']);
        app(WalletService::class)->credit($sender, 100000, 'topup');

        return $tenant;
    }

    private function on(Tenant $tenant): Tenant
    {
        TransferLimits::save($tenant, ['enabled' => true]);

        return $tenant->fresh();
    }

    private function say(Tenant $tenant, string $text, int $from = self::SENDER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function user(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::SENDER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function initData(BotUser $user): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAcr',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'C'], JSON_UNESCAPED_UNICODE)];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', '1:XS', 'WebAppData', true));

        return http_build_query($params);
    }

    // ── the setting itself ──────────────────────────────────────────────

    public function test_transfers_are_off_by_default_and_the_other_settings_survive_a_toggle(): void
    {
        $tenant = $this->shop();
        $this->assertFalse(TransferLimits::enabled($tenant));
        $this->assertFalse(TransferLimits::forTenant($tenant)['enabled']);

        TransferLimits::save($tenant, ['pool_senders' => 2]);
        TransferLimits::save($tenant->fresh(), ['enabled' => true]);

        $this->assertSame(['enabled' => true, 'daily_cap' => 2_000_000, 'pool_senders' => 2], TransferLimits::forTenant($tenant->fresh()));
    }

    public function test_the_service_refuses_every_transfer_while_off(): void
    {
        $tenant = $this->shop();

        try {
            app(WalletService::class)->transfer($this->user($tenant, self::SENDER), $this->user($tenant, self::RECIPIENT), 10000);
            $this->fail('a transfer went through with the switch off');
        } catch (WalletException $e) {
            $this->assertSame(TransferLimits::OFF_TEXT, $e->getMessage());
        }

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
    }

    public function test_turning_it_on_lets_transfers_through_and_off_again_stops_them(): void
    {
        $tenant = $this->on($this->shop());

        app(WalletService::class)->transfer($this->user($tenant, self::SENDER), $this->user($tenant, self::RECIPIENT), 10000);
        $this->assertSame(10000, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);

        TransferLimits::save($tenant, ['enabled' => false]);
        $this->expectException(WalletException::class);
        app(WalletService::class)->transfer($this->user($tenant->fresh(), self::SENDER), $this->user($tenant, self::RECIPIENT), 10000);
    }

    public function test_a_resellers_shop_follows_its_sellers_switch_not_its_own(): void
    {
        $tenant = $this->shop();
        $sub = Tenant::create([
            'slug' => 'xssub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $tenant->id, 'bot_token' => '1:XSSUB', 'bot_username' => 'xssubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [9], 'transfer_limits' => ['enabled' => true]],
        ]);
        $this->assertFalse(TransferLimits::enabled($sub->fresh()));

        $this->on($tenant);
        TransferLimits::save($sub->fresh(), ['enabled' => false]);

        $this->assertTrue(TransferLimits::enabled($sub->fresh()));
    }

    /** The sub-bot's admin is not the seller: the switch tap lands on the reseller menu and changes nothing. */
    public function test_a_resellers_admin_cannot_flip_it_from_the_sub_bot(): void
    {
        $tenant = $this->shop();
        $sub = Tenant::create([
            'slug' => 'xssub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $tenant->id, 'bot_token' => '1:XSSUB', 'bot_username' => 'xssubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [9]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 9, 'first_name' => 'R']);

        $this->tap($sub, 'xferlimtog', from: 9);

        $this->assertFalse(TransferLimits::enabled($sub->fresh()));
        $this->assertFalse(TransferLimits::forTenant($sub->fresh())['enabled']);
        $this->assertFalse(TransferLimits::enabled($tenant->fresh()));
    }

    // ── the customer's doors ───────────────────────────────────────────

    public function test_the_wallet_screen_shows_the_transfer_button_only_while_on(): void
    {
        $tenant = $this->shop();
        $this->assertStringNotContainsString('wallet:transfer', $this->tap($tenant, 'menu:wallet'));

        $this->assertStringContainsString('wallet:transfer', $this->tap($this->on($tenant), 'menu:wallet'));
    }

    public function test_the_bottom_keyboard_offers_the_transfer_only_while_on(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['reply_menu' => ['enabled' => true]])]);

        $this->say($tenant->fresh(), '👛 کیف پول');
        $callbacks = ReplyNav::installedCallbacks($this->user($tenant, self::SENDER));
        $this->assertContains('wallet:topup', $callbacks);
        $this->assertNotContains('wallet:transfer', $callbacks);

        $this->say($this->on($tenant->fresh()), '👛 کیف پول');
        $this->assertContains('wallet:transfer', ReplyNav::installedCallbacks($this->user($tenant, self::SENDER)));
    }

    /** An old message still carries the button: tapping it explains and arms nothing. */
    public function test_a_stale_transfer_button_says_it_is_off_and_arms_no_step(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'wallet:transfer');

        $this->assertStringContainsString('خاموش است', $body);
        $this->assertNull($this->user($tenant, self::SENDER)->meta['awaiting'] ?? null);
    }

    /**
     * The customer was mid-wizard when the owner switched transfers off. The next typed recipient or
     * amount is answered with the reason and the step is dropped, not walked on to a doomed confirm.
     */
    public function test_a_step_armed_before_the_switch_went_off_is_dropped_with_the_reason(): void
    {
        $tenant = $this->on($this->shop());
        $recipient = $this->user($tenant, self::RECIPIENT);

        $this->tap($tenant, 'wallet:transfer');
        $this->assertSame('transferto', $this->user($tenant, self::SENDER)->meta['awaiting'] ?? null);
        TransferLimits::save($tenant, ['enabled' => false]);

        $body = $this->say($tenant->fresh(), (string) self::RECIPIENT);
        $this->assertStringContainsString('خاموش است', $body);
        $this->assertNull($this->user($tenant, self::SENDER)->meta['awaiting'] ?? null);

        // …and the amount step the same way.
        $sender = $this->user($tenant, self::SENDER);
        $sender->update(['meta' => array_merge($sender->meta ?? [], ['awaiting' => "transferamt:{$recipient->id}"])]);
        $body = $this->say($tenant->fresh(), '10000');
        $this->assertStringContainsString('خاموش است', $body);
        $this->assertStringNotContainsString('wtok:', $body);
        $this->assertNull($this->user($tenant, self::SENDER)->meta['awaiting'] ?? null);
        $this->assertNull($this->user($tenant, self::SENDER)->meta['pending_transfer'] ?? null);
    }

    /** A confirm previewed while on and tapped after the switch went off moves nothing. */
    public function test_a_confirm_tapped_after_the_switch_went_off_moves_nothing(): void
    {
        $tenant = $this->on($this->shop());
        $recipient = $this->user($tenant, self::RECIPIENT);
        $sender = $this->user($tenant, self::SENDER);
        $sender->update(['meta' => array_merge($sender->meta ?? [], ['awaiting' => "transferamt:{$recipient->id}"])]);
        $this->assertStringContainsString("wtok:{$recipient->id}:10000", $this->say($tenant, '10000'));

        TransferLimits::save($tenant, ['enabled' => false]);
        $body = $this->tap($tenant->fresh(), "wtok:{$recipient->id}:10000");

        $this->assertStringContainsString('خاموش است', $body);
        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
    }

    public function test_the_mini_app_is_told_and_its_transfer_call_is_refused(): void
    {
        $tenant = $this->shop();
        $sender = $this->user($tenant, self::SENDER);
        $this->postJson("/app/{$tenant->slug}/api/me", ['initData' => $this->initData($sender)])
            ->assertOk()->assertJsonPath('features.transfer', false);
        $this->postJson("/app/{$tenant->slug}/api/wallet", [
            'initData' => $this->initData($sender), 'op' => 'transfer', 'to' => (string) self::RECIPIENT, 'amount' => '10000',
        ])->assertStatus(422)->assertJsonPath('error', TransferLimits::OFF_TEXT);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);

        $this->on($tenant);

        $this->postJson("/app/{$tenant->slug}/api/me", ['initData' => $this->initData($sender)])
            ->assertOk()->assertJsonPath('features.transfer', true);
    }

    // ── the owner's doors ──────────────────────────────────────────────

    public function test_the_owner_flips_it_from_the_transfer_settings_screen_with_an_audit_row(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'xferlimtog', from: self::OWNER);

        $this->assertTrue(TransferLimits::enabled($tenant->fresh()));
        $this->assertStringContainsString('روشن', $body);
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'wallet.transfer_limits')->exists());

        $this->tap($tenant->fresh(), 'xferlimtog', from: self::OWNER);
        $this->assertFalse(TransferLimits::enabled($tenant->fresh()));
    }

    public function test_a_customer_cannot_flip_it(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'xferlimtog', from: self::SENDER);

        $this->assertFalse(TransferLimits::enabled($tenant->fresh()));
    }
}
