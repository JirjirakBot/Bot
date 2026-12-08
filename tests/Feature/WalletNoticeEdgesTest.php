<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\UserAdminScreen;
use App\Filament\Resources\Customers\Tables\CustomersTable;
use App\Jobs\SendCustomerNoticeJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\Num;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What the review of «an admin's wallet change always reaches the customer» found on the edges.
 *
 * A notice is sent AFTER the money moved, so nothing it does may make the change look failed; a
 * notice the send budget could not take now is queued, not dropped; a minus typed on a phone («−»)
 * is a minus; and the panel cannot be handed a twenty-digit amount.
 */
class WalletNoticeEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private Nutgram $sent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sent = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sent);
        TelegramSender::flushBots();
    }

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'wne'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WNE', 'bot_username' => 'wnebot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::OWNER]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function customer(Tenant $tenant, int $balance = 0, array $meta = []): BotUser
    {
        $u = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6000 + random_int(1, 9999), 'first_name' => 'C', 'meta' => $meta]);
        $u->forceFill(['wallet_balance' => $balance])->save();

        return $u->fresh();
    }

    /** @return list<array<string,mixed>> the sendMessage payloads the shop's bot made */
    private function sends(): array
    {
        $out = [];
        foreach ($this->sent->getRequestHistory() as $r) {
            if (isset($r['request']) && str_ends_with($r['request']->getUri()->getPath(), 'sendMessage')) {
                $out[] = TelegramRequests::decode($r['request']);
            }
        }

        return $out;
    }

    // ── a minus as a phone types it ─────────────────────────────────────

    public function test_a_unicode_minus_takes_money_away_instead_of_adding_it(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 100000);

        $this->tap($tenant, "auswal:{$c->id}");
        $reply = $this->type($tenant, '−20000');   // U+2212, what many keyboards insert

        $this->assertSame(80000, (int) $c->fresh()->wallet_balance);
        $this->assertStringContainsString('کسر شد', $reply, 'the direction is said back to the admin');
    }

    public function test_every_dash_a_phone_or_a_paste_produces_reads_as_minus(): void
    {
        foreach (['-5', '−5', '–5', '—5', '－5'] as $typed) {
            $this->assertTrue(Num::isNegative($typed), $typed);
        }
        $this->assertFalse(Num::isNegative('5'));
        $this->assertFalse(Num::isNegative('۵۰۰۰'));
    }

    // ── who may answer the step ─────────────────────────────────────────

    public function test_an_admin_without_the_users_scope_cannot_answer_the_wallet_step(): void
    {
        $tenant = $this->shop(['admin_ids' => [self::OWNER, 222], 'admin_scopes' => ['222' => ['tickets']]]);
        $c = $this->customer($tenant, 0);
        $helper = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 222, 'first_name' => 'H']);
        // As if the prompt had been answered after the scope was narrowed.
        $helper->update(['meta' => ['awaiting' => "userwallet:{$c->id}"]]);

        $this->type($tenant, '50000', from: 222);

        $this->assertSame(0, (int) $c->fresh()->wallet_balance);
    }

    // ── the notice itself ───────────────────────────────────────────────

    public function test_a_notice_that_fails_never_turns_a_completed_change_into_a_failure(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 0);
        $wallet = app(WalletService::class);
        $wallet->credit($c, 50000, 'adjustment', 'Admin adjustment');

        // The send budget lives in the cache; a cache that is down mid-request used to escape from
        // here as an exception after the money had moved.
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
        Exceptions::fake();

        $reason = $wallet->notifyCredit($c, 50000, UserAdminScreen::CREDIT_REASON, byAdmin: true);

        $this->assertIsString($reason, 'a reason, not an exception');
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_notice_the_send_budget_cannot_take_now_is_queued_not_dropped(): void
    {
        Queue::fake();
        config(['services.telegram.wait_budget' => 0]);
        $tenant = $this->shop();
        $c = $this->customer($tenant, 0);
        // A broadcast has spent this second and the next ones.
        $now = (int) floor(microtime(true));
        foreach (range(0, 3) as $i) {
            Cache::put("tgrate:{$tenant->id}:".($now + $i), 9999, 10);
        }

        $result = UserAdminScreen::adjustWallet($tenant, self::OWNER, $c, 50000);

        $this->assertSame(50000, (int) $c->fresh()->wallet_balance);
        $this->assertSame([], $this->sends(), 'nothing went out over the budget');
        Queue::assertPushed(SendCustomerNoticeJob::class, fn ($job) => $job->botUserId === $c->id && str_contains($job->text, '50,000'));
        $this->assertStringContainsString('در صف ارسال', $result['message']);
    }

    public function test_the_queued_notice_is_delivered_by_the_worker(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 0);

        (new SendCustomerNoticeJob($c->id, 'سلام'))->handle();

        $this->assertSame((int) $c->telegram_id, (int) ($this->sends()[0]['chat_id'] ?? 0));
    }

    public function test_never_started_is_not_reported_as_blocked(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 0);
        // Telegram's refusal as Nutgram raises it in production (the fake cannot reproduce the text).
        $refusing = \Mockery::mock(Nutgram::class);
        $refusing->shouldReceive('sendMessage')->andThrow(new TelegramException('Bad Request: chat not found', 400));
        BotFactory::fakeUsing(fn () => $refusing);
        TelegramSender::flushBots();

        $result = UserAdminScreen::adjustWallet($tenant, self::OWNER, $c, 1000);

        $this->assertStringContainsString('استارت نکرده', $result['message']);
        $this->assertStringNotContainsString('بلاک', $result['message']);
    }

    // ── the panel ───────────────────────────────────────────────────────

    public function test_the_panel_refuses_an_absurd_amount(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 0);

        CustomersTable::adjustWallet($c, CustomersTable::MAX_ADJUSTMENT + 1);

        $this->assertSame(0, (int) $c->fresh()->wallet_balance);
    }

    public function test_the_panel_audits_like_the_bot_and_tells_the_customer_with_the_same_words(): void
    {
        $tenant = $this->shop();
        $c = $this->customer($tenant, 100000);

        CustomersTable::adjustWallet($c, -30000);

        $this->assertSame(70000, (int) $c->fresh()->wallet_balance);
        $audit = AuditLog::where('action', 'wallet.adjusted')->sole();
        $this->assertSame(70000, (int) $audit->changes['balance_after']);
        $this->assertSame('panel', $audit->changes['by']);
        $this->assertStringContainsString(UserAdminScreen::DEBIT_REASON, $this->sends()[0]['text'] ?? '');
    }

        // ── harness ─────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class);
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
