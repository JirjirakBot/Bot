<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «👥 مشتریان من» — a reseller finding and handling their own bot's customers, which they could not do
 * at all: the owner's «👥 کاربران» sends a reseller back to their menu.
 */
class ResellerCustomersTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 7100;

    private const RESELLER = 7200;

    private Tenant $parent;

    private Tenant $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parent = Tenant::create([
            'slug' => 'rcu-parent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RCUP', 'bot_username' => 'rcuparentbot', 'branding' => ['name' => 'P', 'admin_ids' => [self::OWNER]],
        ]);
        $owner = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'rcu-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->parent->id,
            'bot_token' => '2:RCUS', 'bot_username' => 'rcusubbot', 'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        Reseller::create([
            'bot_user_id' => $owner->id, 'parent_tenant_id' => $this->parent->id, 'tenant_id' => $this->sub->id,
            'tier' => 'normal', 'credit' => 0, 'status' => 'active',
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
    }

    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::RESELLER): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::RESELLER): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => random_int(2, 99999), 'date' => time(), 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    public function test_the_reseller_menu_leads_to_their_customers(): void
    {
        $this->assertStringContainsString('"callback_data":"rcu"', $this->tap($this->sub, 'rgrp:sales'));
    }

    public function test_a_reseller_finds_their_own_customer_and_never_the_parents(): void
    {
        $mine = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9001, 'first_name' => 'Kian', 'meta' => ['admin_note' => 'همسایه']]);
        $theirs = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => 9002, 'first_name' => 'Kian']);

        $this->tap($this->sub, 'rcufind');
        $out = $this->say($this->sub, 'Kian');

        $this->assertStringContainsString("rcuu:{$mine->id}", $out);
        $this->assertStringNotContainsString("rcuu:{$theirs->id}", $out, 'the parent shop\'s customer is not the reseller\'s');
        $this->tap($this->sub, 'rcufind');
        $this->assertStringContainsString("rcuu:{$mine->id}", $this->say($this->sub, 'همسایه'), 'by their own note too');

        $this->assertStringContainsString('این مشتری پیدا نشد', $this->tap($this->sub, "rcuu:{$theirs->id}"));
    }

    public function test_the_card_shows_services_read_only_and_refreshes(): void
    {
        $c = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9003, 'first_name' => 'Nima']);
        $order = Order::create(['tenant_id' => $this->sub->id, 'bot_user_id' => $c->id, 'type' => 'new', 'status' => 'active', 'amount' => 100_000, 'currency' => 'IRT', 'meta' => []]);
        Account::create(['tenant_id' => $this->sub->id, 'bot_user_id' => $c->id, 'order_id' => $order->id, 'external_id' => 'nima_vpn', 'status' => 'active', 'data_limit_gb' => 50, 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(10)]);

        $card = $this->tap($this->sub, "rcuu:{$c->id}");
        $this->assertStringContainsString("rcusvc:{$c->id}", $card);
        $this->assertStringContainsString("rcuref:{$c->id}", $card);
        $this->assertStringNotContainsString('auswal', $card, 'no wallet grants from a reseller bot');

        $svc = $this->tap($this->sub, "rcusvc:{$c->id}");
        $this->assertStringContainsString('nima_vpn', $svc);
        $this->assertStringContainsString('به‌روز شد', $this->tap($this->sub, "rcuref:{$c->id}"));
    }

    public function test_block_asks_first_then_blocks_and_tells_them(): void
    {
        $c = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9004, 'first_name' => 'Sam']);

        $this->tap($this->sub, "rcubanask:{$c->id}");
        $this->assertFalse((bool) $c->fresh()->is_banned, 'the question alone blocks nobody');
        $this->tap($this->sub, "rcuban:{$c->id}");
        $this->assertTrue((bool) $c->fresh()->is_banned);
        $this->tap($this->sub, "rcuban:{$c->id}");
        $this->assertFalse((bool) $c->fresh()->is_banned);
    }

    public function test_the_reseller_cannot_block_themselves(): void
    {
        $me = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::RESELLER)->first();

        $this->assertStringContainsString('مدیر ربات را نمی‌شود مسدود کرد', $this->tap($this->sub, "rcuban:{$me->id}"));
        $this->assertFalse((bool) $me->fresh()->is_banned);
    }

    public function test_a_note_is_kept_and_a_message_is_sent(): void
    {
        $c = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9005, 'first_name' => 'Ava']);

        $this->tap($this->sub, "rcunote:{$c->id}");
        $this->say($this->sub, 'مشتری قدیمی');
        $this->assertSame('مشتری قدیمی', $c->fresh()->meta['admin_note']);

        $this->tap($this->sub, "rcumsg:{$c->id}");
        $this->assertStringContainsString('9005', $this->say($this->sub, 'سلام، سرویس شما تمدید شد'));
    }

    public function test_a_customer_of_the_sub_bot_cannot_open_it(): void
    {
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9006, 'first_name' => 'X']);

        $this->assertStringNotContainsString('👥 مشتریان من', $this->tap($this->sub, 'rcu', 9006));
    }

    public function test_in_the_owners_bot_it_opens_the_owners_own_section(): void
    {
        $this->assertStringNotContainsString('👥 مشتریان من', $this->tap($this->parent, 'rcu', self::OWNER));
    }

    /** Another reseller's sub-bot, with one customer — the one nobody here may touch. */
    private function foreignCustomer(): BotUser
    {
        $other = Tenant::create([
            'slug' => 'rcu-other', 'name' => 'Other', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->parent->id,
            'bot_token' => '3:RCUO', 'bot_username' => 'rcuotherbot', 'branding' => ['name' => 'Other', 'admin_ids' => [7299]],
        ]);

        return BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 9100, 'first_name' => 'Foreign', 'meta' => ['admin_note' => 'untouched']]);
    }

    public function test_a_customer_cannot_ban_note_or_message_anybody(): void
    {
        $victim = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9010, 'first_name' => 'V', 'meta' => ['admin_note' => 'old']]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9011, 'first_name' => 'Plain']);

        $this->tap($this->sub, "rcuban:{$victim->id}", 9011);
        $this->assertFalse((bool) $victim->fresh()->is_banned);

        $this->tap($this->sub, "rcunote:{$victim->id}", 9011);
        $this->say($this->sub, 'pwned', 9011);
        $this->assertSame('old', $victim->fresh()->meta['admin_note']);

        // …and even with the step armed by hand, the TEXT handler asks the admin question itself.
        $plain = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', 9011)->first();
        $plain->update(['meta' => ['awaiting' => "rcunote:{$victim->id}"]]);
        $this->say($this->sub, 'pwned again', 9011);
        $this->assertSame('old', $victim->fresh()->meta['admin_note']);

        $plain->update(['meta' => ['awaiting' => "rcumsg:{$victim->id}"]]);
        $out = $this->say($this->sub, 'phish', 9011);
        $this->assertStringNotContainsString('9010', $out);

        $this->assertStringNotContainsString('rcusvc:', $this->tap($this->sub, "rcuu:{$victim->id}", 9011), 'no card for a customer');
    }

    public function test_another_resellers_customer_is_refused_on_every_action(): void
    {
        $foreign = $this->foreignCustomer();

        foreach (['rcuu', 'rcuref', 'rcusvc', 'rcumsg', 'rcunote', 'rcubanask', 'rcuban'] as $action) {
            $this->assertStringContainsString('این مشتری پیدا نشد', $this->tap($this->sub, "{$action}:{$foreign->id}"), $action);
        }
        $this->assertFalse((bool) $foreign->fresh()->is_banned);

        // The armed-by-hand text steps resolve the id inside THIS tenant too.
        $me = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::RESELLER)->first();
        $me->update(['meta' => ['awaiting' => "rcunote:{$foreign->id}"]]);
        $this->say($this->sub, 'x');
        $this->assertSame('untouched', $foreign->fresh()->meta['admin_note']);
        $me->fresh()->update(['meta' => ['awaiting' => "rcumsg:{$foreign->id}"]]);
        $this->assertStringNotContainsString('9100', $this->say($this->sub, 'hello'));
    }

    public function test_cancel_from_the_message_step_returns_to_the_customer_card(): void
    {
        $c = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9012, 'first_name' => 'Back']);

        $this->tap($this->sub, "rcumsg:{$c->id}");
        $out = $this->tap($this->sub, 'cancel');

        $this->assertStringContainsString("rcusvc:{$c->id}", $out, 'the card of the same customer');
        $me = BotUser::where('telegram_id', self::RESELLER)->where('tenant_id', $this->sub->id)->first();
        $this->assertArrayNotHasKey('awaiting', (array) $me->meta, 'nothing stays armed');
    }

    public function test_search_by_username_phone_and_telegram_id(): void
    {
        $c = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 5551234567, 'first_name' => 'Zed', 'username' => 'zed_user', 'phone' => '09121234567']);
        $other = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9013, 'first_name' => 'Other']);

        foreach (['@zed_user', 'zed_user', '۰۹۱۲۱۲۳۴۵۶۷', '+98 912 123 4567', '5551234567', '۵۵۵۱۲۳۴۵۶۷'] as $query) {
            $this->tap($this->sub, 'rcufind');
            $out = $this->say($this->sub, $query);
            $this->assertStringContainsString("rcuu:{$c->id}", $out, $query);
            $this->assertStringNotContainsString("rcuu:{$other->id}", $out, $query);
        }
    }

    public function test_percent_and_underscore_in_a_search_are_letters_not_wildcards(): void
    {
        $a = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9014, 'first_name' => 'Alpha', 'username' => 'plainname']);
        $b = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 9015, 'first_name' => 'Beta', 'username' => 'with_underscore']);

        $this->tap($this->sub, 'rcufind');
        $out = $this->say($this->sub, '%');
        $this->assertStringNotContainsString("rcuu:{$a->id}", $out, '«%» is not «everyone»');
        $this->assertStringNotContainsString("rcuu:{$b->id}", $out);

        $this->tap($this->sub, 'rcufind');
        $out = $this->say($this->sub, 'with_u');
        $this->assertStringContainsString("rcuu:{$b->id}", $out);

        $this->tap($this->sub, 'rcufind');
        $out = $this->say($this->sub, 'plain_ame');
        $this->assertStringNotContainsString("rcuu:{$a->id}", $out, '«_» is not «any one character»');
    }
}
