<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «✉️ پیام مستقیم به کاربر» — messaging somebody whose id you already have.
 *
 * «بخش پشتیبانی یه گزینه فعال کن بتونم آیدی هم بزنم مستقیم پیام بده.» Reaching a customer used to
 * mean finding them first — users, search, type, pick from the results, send, type — and an operator
 * answering a complaint already has the id in front of them, pasted out of the chat they are reading.
 *
 * Two steps, and the second is the one that already existed: this resolves the person and then arms
 * `ausmsg:{id}`, so delivery and its audit entry are the user screen's, unchanged. The tests below are
 * therefore mostly about the FIRST step — what an id that does not resolve does, which is where a
 * «message a customer» flow can do real harm by guessing.
 */
class DirectMessageByIdTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9001;

    private int $n = 0;

    /** @return array{0:Tenant,1:BotUser} */
    private function shop(): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "dm{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:DM{$i}", 'bot_username' => "dmbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 555000 + $i,
            'first_name' => 'Ali', 'username' => "ali{$i}",
        ]);

        return [$tenant, $customer];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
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

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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

    private function admin(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── the way in ──────────────────────────────────────────────────────────────────────────

    /** The support desk is where the seller asked for it, and it must be there with no open tickets. */
    public function test_the_support_desk_offers_it_even_with_no_open_tickets(): void
    {
        [$tenant] = $this->shop();

        $body = $this->tap($tenant, 'admin:tickets');

        $this->assertStringContainsString('تیکت بازی وجود ندارد', $body);
        $this->assertStringContainsString('audm:tickets', $body,
            'a shop with no open ticket is exactly the one whose operator messages people directly');
    }

    public function test_the_support_desk_offers_it_alongside_open_tickets(): void
    {
        [$tenant, $customer] = $this->shop();
        Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'subject' => 'help',
            'status' => 'open', 'last_message_at' => now(),
        ]);

        $this->assertStringContainsString('audm:tickets', $this->tap($tenant, 'admin:tickets'));
    }

    public function test_the_user_list_offers_it_too(): void
    {
        [$tenant] = $this->shop();

        $this->assertStringContainsString('audm:users', $this->tap($tenant, 'admin:users'));
    }

    // ── step one: resolving the id ──────────────────────────────────────────────────────────

    public function test_a_numeric_id_resolves_and_asks_for_the_message(): void
    {
        [$tenant, $customer] = $this->shop();

        $this->tap($tenant, 'audm:tickets');
        $body = $this->type($tenant, (string) $customer->telegram_id);

        $this->assertStringContainsString('متن پیام را بفرستید', $body);
        $this->assertStringContainsString((string) $customer->telegram_id, $body);
        // Step two is the existing «send a message» step, armed on the resolved user.
        $this->assertSame("ausmsg:{$customer->id}", $this->admin($tenant)->fresh()->meta['awaiting'] ?? null);
    }

    public function test_a_username_resolves_with_or_without_the_at_sign(): void
    {
        [$tenant, $customer] = $this->shop();

        foreach ([$customer->username, '@'.$customer->username, '  @'.mb_strtoupper($customer->username).' '] as $typed) {
            $this->tap($tenant, 'audm:users');
            $this->type($tenant, $typed);

            $this->assertSame("ausmsg:{$customer->id}", $this->admin($tenant)->fresh()->meta['awaiting'] ?? null,
                "«{$typed}» should have resolved to the customer");
        }
    }

    /**
     * An unknown id asks again instead of guessing.
     *
     * This flow ends in a message to a real person, so «did you mean» is the wrong shape: the operator
     * has typed one specific id and a near-miss would write to the wrong customer.
     */
    public function test_an_unknown_id_re_asks_and_arms_nothing(): void
    {
        [$tenant] = $this->shop();

        $this->tap($tenant, 'audm:tickets');
        $body = $this->type($tenant, '404404404');

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame('dmwho:tickets', $this->admin($tenant)->fresh()->meta['awaiting'] ?? null,
            'the step stays armed so the operator can correct the id');
    }

    public function test_a_customer_of_another_shop_is_not_reachable(): void
    {
        [$mine] = $this->shop();
        [, $stranger] = $this->shop();

        $this->tap($mine, 'audm:users');
        $body = $this->type($mine, (string) $stranger->telegram_id);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame('dmwho:users', $this->admin($mine)->fresh()->meta['awaiting'] ?? null);
    }

    public function test_an_ambiguous_username_asks_for_the_numeric_id_instead_of_picking(): void
    {
        [$tenant, $customer] = $this->shop();
        // A stale row from a rename: two customers of this shop carrying one username.
        BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 777777,
            'first_name' => 'Other', 'username' => $customer->username,
        ]);

        $this->tap($tenant, 'audm:users');
        $body = $this->type($tenant, '@'.$customer->username);

        $this->assertStringContainsString('چند کاربر', $body);
        $this->assertStringContainsString('آیدی عددی', $body);
        $this->assertSame('dmwho:users', $this->admin($tenant)->fresh()->meta['awaiting'] ?? null);
    }

    // ── step two, and who may do any of it ──────────────────────────────────────────────────

    public function test_the_message_is_delivered_to_the_customer_and_audited(): void
    {
        [$tenant, $customer] = $this->shop();

        $this->tap($tenant, 'audm:tickets');
        $this->type($tenant, (string) $customer->telegram_id);
        $body = $this->type($tenant, 'سلام، مشکل شما بررسی شد.');

        $this->assertStringContainsString((string) $customer->telegram_id, $body, 'sent to the customer');
        $this->assertStringContainsString('مشکل شما بررسی شد', $body);
        $this->assertNotNull(
            AuditLog::where('tenant_id', $tenant->id)->where('action', 'user.message_sent')->first(),
            'messaging a customer on somebody\'s say-so has to leave a record',
        );
    }

    public function test_a_stranger_cannot_open_it(): void
    {
        [$tenant, $customer] = $this->shop();

        $this->tap($tenant, 'audm:tickets', from: 4242);
        // Nothing armed for them, so their next message is not read as an id.
        $this->assertNull(
            BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 4242)->first()?->meta['awaiting'] ?? null,
        );

        $body = $this->type($tenant, (string) $customer->telegram_id, from: 4242);
        $this->assertStringNotContainsString('متن پیام را بفرستید', $body);
    }

    /** Cancelling returns to wherever it was opened from, which is why the payload carries it. */
    public function test_cancel_returns_to_the_section_it_was_opened_from(): void
    {
        $router = app(CancelRouter::class);

        $this->assertSame('admin:tickets', $router->destination('dmwho:tickets', isAdmin: true));
        $this->assertSame('admin:users', $router->destination('dmwho:users', isAdmin: true));
    }
}
