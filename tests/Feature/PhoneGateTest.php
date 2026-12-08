<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\OnboardingGate;
use App\Support\PhoneGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📱 احراز شماره» — a phone number asked per section, and the whole-bot lock.
 */
class PhoneGateTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8801;

    private const CUSTOMER = 8802;

    private int $shops = 0;

    private function shop(array $switches = [], array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "phg{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PG{$n}", 'bot_username' => "phgbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => $switches ?: null,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    /** Run one update through the REAL global middleware (preflight), return what the bot sent. */
    private function send(Tenant $tenant, array $update, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        (new \ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $update), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], $from);
    }

    private function text(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => random_int(1, 9999), 'date' => 1000, 'text' => $text,
            'entities' => str_starts_with($text, '/') ? [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]] : [],
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]], $from);
    }

    private function contact(Tenant $tenant, string $phone = '+989121234567', int $from = self::CUSTOMER): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => random_int(1, 9999), 'date' => 1000,
            'contact' => ['phone_number' => $phone, 'first_name' => 'A', 'user_id' => $from],
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]], $from);
    }

    // ── what require_phone meant ────────────────────────────────────────

    public function test_an_old_require_phone_shop_keeps_exactly_the_sections_the_switch_covered(): void
    {
        $tenant = $this->shop(['require_phone' => true]);

        $this->assertSame(PhoneGate::LEGACY, PhoneGate::sections($tenant));
        $this->assertTrue(PhoneGate::required($tenant, 'buy'));
        $this->assertTrue(PhoneGate::required($tenant, 'trial'));
        $this->assertFalse(PhoneGate::required($tenant, 'renew'));
        $this->assertFalse(PhoneGate::required($tenant, 'topup'));
        $this->assertFalse(PhoneGate::locked($tenant));
        $this->assertStringContainsString('request_contact', $this->tap($tenant, 'menu:buy'));
    }

    public function test_a_shop_without_the_switch_asks_nothing(): void
    {
        $tenant = $this->shop();

        $this->assertSame([], PhoneGate::sections($tenant));
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'wallet:topup'));
    }

    public function test_the_master_switch_off_beats_a_saved_list(): void
    {
        $tenant = $this->shop(['require_phone' => false], [PhoneGate::KEY => ['all']]);

        $this->assertSame([], PhoneGate::sections($tenant));
        $this->assertFalse(PhoneGate::locked($tenant));
    }

    // ── per-section gating ──────────────────────────────────────────────

    public function test_the_wallet_top_up_asks_for_a_number_only_when_its_section_is_on(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['topup']]);

        foreach (['wallet:topup', 'wallet:chargecustom', 'wallet:charge:50000'] as $data) {
            $out = $this->tap($tenant, $data);
            $this->assertStringContainsString('request_contact', $out, $data);
        }
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count(), 'no top-up order was made');
        // …and the buy section is not asked.
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:buy'));
    }

    public function test_a_verified_customer_passes_every_section(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['topup', 'buy']]);
        $this->customer($tenant)->update(['phone' => '+989121234567']);

        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'wallet:topup'));
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:buy'));
    }

    public function test_the_store_and_the_service_buy_are_separate_sections(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['store']]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);
        Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'اسپاتیفای',
            'duration_days' => 0, 'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true,
            'visibility' => 'public', 'price_retail' => 50000,
        ]);
        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'store'));

        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:buy'));
        $this->assertStringContainsString('request_contact', $this->tap($tenant, 'menu:store'));
        $this->assertStringContainsString('request_contact', $this->tap($tenant, 'buyproducts'));

        // …and with only «buy» on, the shelf is open.
        $tenant->update(['branding' => array_merge($tenant->branding, [PhoneGate::KEY => ['buy']])]);
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:store'));
    }

    // ── the whole-bot lock ──────────────────────────────────────────────

    public function test_the_whole_bot_lock_answers_every_tap_and_message_with_the_request(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        foreach (['menu:main', 'menu:wallet', 'wallet:topup', 'cbtn:1'] as $data) {
            $this->assertStringContainsString('request_contact', $this->tap($tenant, $data), $data);
        }
        $this->assertStringContainsString('request_contact', $this->text($tenant, 'سلام'));
        $this->assertStringContainsString('request_contact', $this->text($tenant, '/start'));
        $this->assertNotNull($this->customer($tenant)->meta[PhoneGate::BLOCKED_META] ?? null, 'waiting is recorded');
    }

    public function test_a_stars_payment_already_made_is_not_swallowed_by_the_lock(): void
    {
        // The lock may be switched on while an invoice is open: pre_checkout passes (it is neither a
        // message nor a tap), so the successful_payment that follows must reach its handler — the
        // customer's stars are spent by then, and answering it with «share your number» loses them.
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        $out = $this->send($tenant, ['message' => [
            'message_id' => 77, 'date' => 1000,
            'successful_payment' => [
                'currency' => 'XTR', 'total_amount' => 50, 'invoice_payload' => 'unknown:0',
                'telegram_payment_charge_id' => 'tg1', 'provider_payment_charge_id' => 'pv1',
            ],
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
        ]]);

        $this->assertStringNotContainsString('request_contact', $out);
    }

    public function test_an_admin_is_never_locked_out(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:main', self::ADMIN));
        $this->assertStringNotContainsString('request_contact', $this->text($tenant, '/start', self::ADMIN));
    }

    public function test_sharing_the_number_unlocks_stamps_the_time_and_clears_the_wait(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);
        $this->tap($tenant, 'menu:main');
        $this->assertNotNull($this->customer($tenant)->meta[PhoneGate::BLOCKED_META] ?? null);

        $out = $this->contact($tenant);

        $user = $this->customer($tenant);
        $this->assertSame('+989121234567', $user->phone);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertArrayNotHasKey(PhoneGate::BLOCKED_META, $user->meta ?? []);
        $this->assertStringContainsString('شماره شما ثبت شد', $out);
        $this->assertStringNotContainsString('request_contact', $this->tap($tenant, 'menu:main'));
    }

    public function test_a_start_deep_link_is_kept_and_replayed_after_the_number(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        $out = $this->text($tenant, '/start topup');

        $this->assertStringContainsString('request_contact', $out);
        $this->assertSame('topup', $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]['start'] ?? null);
    }

    public function test_the_contact_of_somebody_else_does_not_unlock(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        $this->send($tenant, ['message' => [
            'message_id' => 5, 'date' => 1000,
            'contact' => ['phone_number' => '+989120000000', 'first_name' => 'X', 'user_id' => 999],
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
        ]]);

        $this->assertNull($this->customer($tenant)->phone);
    }

    // ── the admin page ──────────────────────────────────────────────────

    public function test_the_admin_page_lists_every_section_and_toggles_keep_the_master_in_step(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'phonegate', self::ADMIN);
        foreach (PhoneGate::SECTIONS as $key => $label) {
            $this->assertStringContainsString("phonegt:{$key}", $out);
        }
        $this->assertStringContainsString('admin:toggle:iranian_only', $out);

        $this->tap($tenant, 'phonegt:renew', self::ADMIN);
        $tenant = $tenant->fresh();
        $this->assertSame(['renew'], PhoneGate::sections($tenant));
        $this->assertTrue($tenant->switch('require_phone', false), 'any section on → master on');

        $this->tap($tenant, 'phonegt:renew', self::ADMIN);
        $tenant = $tenant->fresh();
        $this->assertSame([], PhoneGate::sections($tenant));
        $this->assertFalse($tenant->switch('require_phone', true), 'none → master off');
    }

    public function test_toggling_from_a_legacy_shop_starts_from_what_it_had(): void
    {
        $tenant = $this->shop(['require_phone' => true]);

        $this->tap($tenant, 'phonegt:topup', self::ADMIN);

        $this->assertEqualsCanonicalizing([...PhoneGate::LEGACY, 'topup'], PhoneGate::sections($tenant->fresh()));
    }

    public function test_a_customer_cannot_open_the_admin_page(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'phonegt:all');

        $this->assertSame([], PhoneGate::sections($tenant->fresh()));
    }

    public function test_the_stats_count_verified_recent_and_waiting_customers(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);
        $a = $this->customer($tenant);
        PhoneGate::record($a, '+989121111111');
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001, 'first_name' => 'old', 'phone' => '+989122222222'])
            ->forceFill(['phone_verified_at' => now()->subDays(20)])->save();
        $waiting = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9002, 'first_name' => 'w']);
        PhoneGate::markBlockedUser($waiting);
        // another shop's numbers never count
        $other = $this->shop();
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 9003, 'first_name' => 'z', 'phone' => '+98912']);

        $stats = PhoneGate::stats($tenant);

        $this->assertSame(4, $stats['total']);
        $this->assertSame(2, $stats['verified']);
        $this->assertSame(1, $stats['week']);
        $this->assertSame(2, $stats['month']);
        $this->assertSame(1, $stats['blocked']);
    }

    public function test_the_feature_board_row_for_the_master_switch_still_exists(): void
    {
        $ids = [];
        foreach (FeatureSwitchboard::entries() as $e) {
            $ids[] = $e['id'] ?? null;
        }
        $this->assertContains('require_phone', $ids);
    }

    // ── the mini app ────────────────────────────────────────────────────

    private function initData(Tenant $tenant, int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', (string) $tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function app(Tenant $tenant, string $path, int $from = self::CUSTOMER)
    {
        return $this->postJson("/app/{$tenant->slug}/api/{$path}", ['initData' => $this->initData($tenant, $from)]);
    }

    public function test_the_mini_app_is_locked_with_a_pointer_to_the_bot(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);

        foreach (['me', 'catalog', 'services', 'transactions', 'tickets', 'wallet'] as $path) {
            $this->app($tenant, $path)->assertStatus(403)->assertJson(['code' => 'phone'])
                ->assertJsonPath('phone.url', 'https://t.me/'.$tenant->bot_username.'?start=phone');
        }
        $this->assertNotNull($this->customer($tenant)->meta[PhoneGate::BLOCKED_META] ?? null);
    }

    public function test_the_mini_app_opens_for_a_verified_customer_and_for_an_admin(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['all']]);
        $this->customer($tenant)->update(['phone' => '+989121234567']);

        $this->app($tenant, 'me')->assertOk();
        $this->app($tenant, 'me', self::ADMIN)->assertOk();
    }

    public function test_a_section_refuses_the_mini_app_action_only_for_that_section(): void
    {
        $tenant = $this->shop(['require_phone' => true], [PhoneGate::KEY => ['topup']]);

        $this->app($tenant, 'me')->assertOk();
        $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($tenant, self::CUSTOMER), 'amount' => 50000])
            ->assertStatus(403)->assertJson(['code' => 'phone']);
    }
}
