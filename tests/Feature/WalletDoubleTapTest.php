<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Filament\Resources\Customers\Tables\CustomersTable;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Money that moves twice because a button was tapped twice, and wallet failures shown raw.
 *
 * A confirm button sits in a chat forever and a thumb on a slow network taps it twice. Every place
 * that moves money on a tap must treat the second tap as the same request, not a new one — and a
 * failure must reach the customer as Persian, never as the SQL or English the exception carries.
 */
class WalletDoubleTapTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '1:WDT';

    private const OWNER = 1;

    private const SENDER = 3201;

    private const RECIPIENT = 3202;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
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
        $tenant = Tenant::create([
            'slug' => 'wdt', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'wdtbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $sender = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::SENDER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::RECIPIENT, 'first_name' => 'Sara']);
        app(WalletService::class)->credit($sender, 100000, 'topup');

        return $tenant;
    }

    private function user(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::SENDER, int $messageId = 1): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => $messageId, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::SENDER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** A WalletService whose every movement fails the way a database fault does. */
    private function brokenWallet(): void
    {
        app()->instance(WalletService::class, new class extends WalletService
        {
            public function credit(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null): WalletTransaction
            {
                throw new RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout');
            }

            public function transfer(BotUser $from, BotUser $to, int $amount): void
            {
                throw new RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout');
            }
        });
    }

    // ── the ledger's own refusal ───────────────────────────────────────

    public function test_an_overdraft_is_a_dedicated_exception_with_a_persian_message(): void
    {
        $tenant = $this->shop();

        try {
            app(WalletService::class)->debit($this->user($tenant, self::RECIPIENT), 5000, 'adjustment');
            $this->fail('an overdraft must throw');
        } catch (InsufficientWalletBalanceException $e) {
            $this->assertStringContainsString('کافی نیست', $e->getMessage());
        }
    }

            // ── bot transfer ────────────────────────────────────────────────────

    private function preview(Tenant $tenant, int $amount): int
    {
        $this->tap($tenant, 'wallet:transfer');
        $this->type($tenant, (string) self::RECIPIENT);
        $this->type($tenant, (string) $amount);

        return $this->user($tenant, self::RECIPIENT)->id;
    }

    /** A partial amount leaves enough behind for the second tap to pass any balance check. */
    public function test_a_double_tapped_transfer_confirm_moves_the_money_once(): void
    {
        $tenant = $this->shop();
        $to = $this->preview($tenant, 30000);

        $this->tap($tenant, "wtok:{$to}:30000");
        $second = $this->tap($tenant, "wtok:{$to}:30000");

        $this->assertSame(70000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(30000, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
        $this->assertStringContainsString('دوباره آغاز کنید', $second);
    }

    public function test_an_older_preview_cannot_be_confirmed_once_it_was_replaced(): void
    {
        $tenant = $this->shop();
        $to = $this->preview($tenant, 90000);
        $this->type($tenant, '10000');

        $this->tap($tenant, "wtok:{$to}:90000");

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance, 'the stale 90,000 preview moved nothing');

        $this->tap($tenant, "wtok:{$to}:10000");
        $this->assertSame(90000, (int) $this->user($tenant, self::SENDER)->wallet_balance, 'the current preview still works');
    }

    public function test_a_cancelled_transfer_leaves_no_confirm_behind(): void
    {
        $tenant = $this->shop();
        $to = $this->preview($tenant, 30000);
        $this->tap($tenant, 'cancel');

        $this->tap($tenant, "wtok:{$to}:30000");

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
    }

    public function test_a_transfer_fault_is_reported_and_never_shown_raw(): void
    {
        $tenant = $this->shop();
        $to = $this->preview($tenant, 30000);
        Exceptions::fake();
        $this->brokenWallet();

        $body = $this->tap($tenant, "wtok:{$to}:30000");

        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringContainsString('انتقال انجام نشد', $body);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'SQLSTATE'));
    }

    // ── mini app transfer ───────────────────────────────────────────────

    private function initData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAwdt',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function miniTransfer(Tenant $tenant, int $amount)
    {
        return $this->post("/app/{$tenant->slug}/api/wallet", [
            'initData' => $this->initData(self::SENDER), 'op' => 'transfer',
            'to' => (string) self::RECIPIENT, 'amount' => (string) $amount,
        ], ['Accept' => 'application/json']);
    }

    public function test_a_mini_app_transfer_waits_for_the_one_already_running(): void
    {
        $tenant = $this->shop();
        $held = Cache::lock('miniapp:transfer:'.$this->user($tenant, self::SENDER)->id, 15);
        $this->assertTrue($held->get());

        $this->miniTransfer($tenant, 30000)->assertStatus(429);

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $held->release();
    }

    public function test_a_double_tapped_mini_app_transfer_moves_the_money_once(): void
    {
        $tenant = $this->shop();

        $this->miniTransfer($tenant, 30000)->assertOk();
        $this->miniTransfer($tenant, 30000)->assertStatus(429);

        $this->assertSame(70000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(30000, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
    }

    public function test_a_different_mini_app_transfer_right_after_is_still_allowed(): void
    {
        $tenant = $this->shop();

        $this->miniTransfer($tenant, 30000)->assertOk();
        $this->miniTransfer($tenant, 20000)->assertOk();

        $this->assertSame(50000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
    }

    public function test_a_mini_app_transfer_fault_is_reported_and_never_shown_raw(): void
    {
        $tenant = $this->shop();
        Exceptions::fake();
        $this->brokenWallet();

        $response = $this->miniTransfer($tenant, 30000);

        $response->assertStatus(500);
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->json('error'));
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'SQLSTATE'));
    }

    // ── admin adjustments ───────────────────────────────────────────────

    public function test_a_failed_bot_credit_is_not_blamed_on_the_balance_and_is_reported(): void
    {
        $tenant = $this->shop();
        $customer = $this->user($tenant, self::RECIPIENT);
        $this->tap($tenant, "auswal:{$customer->id}", from: self::OWNER);
        Exceptions::fake();
        $this->brokenWallet();

        $body = $this->type($tenant, '50000', from: self::OWNER);

        $this->assertStringNotContainsString('کافی نیست', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringContainsString('❌', $body);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'SQLSTATE'));
    }

    public function test_a_bot_debit_beyond_the_balance_says_the_balance_is_short(): void
    {
        $tenant = $this->shop();
        $customer = $this->user($tenant, self::RECIPIENT);
        $this->tap($tenant, "auswal:{$customer->id}", from: self::OWNER);

        $body = $this->type($tenant, '-50000', from: self::OWNER);

        $this->assertStringContainsString('کافی نیست', $body);
        $this->assertSame(0, (int) $customer->fresh()->wallet_balance);
    }

    public function test_a_failed_panel_adjustment_is_reported_and_shows_no_sql(): void
    {
        $tenant = $this->shop();
        Exceptions::fake();
        $this->brokenWallet();

        CustomersTable::adjustWallet($this->user($tenant, self::RECIPIENT), 5000);

        $shown = $this->shownNotifications();
        $this->assertStringContainsString('اصلاح موجودی انجام نشد', $shown);
        $this->assertStringNotContainsString('SQLSTATE', $shown);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'SQLSTATE'));
    }

    public function test_a_panel_debit_beyond_the_balance_says_why(): void
    {
        $tenant = $this->shop();

        CustomersTable::adjustWallet($this->user($tenant, self::RECIPIENT), -5000);

        $shown = $this->shownNotifications();
        $this->assertStringContainsString('کافی نیست', $shown);
    }

    /**
     * What the panel's notifications said, as one string. Filament ≥5.10.3 keeps them in a cache
     * «mailbox» and only the mailbox's address in the session, so reading the session finds nothing.
     */
    private function shownNotifications(): string
    {
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();

        return (string) json_encode($mailbox->pull(), JSON_UNESCAPED_UNICODE);
    }
}
