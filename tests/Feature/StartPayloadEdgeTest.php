<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\ReferralGift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * `/start` where it is not a person opening the bot: in a group, and with payloads nobody built.
 */
class StartPayloadEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const REFERRER = 7101;

    private const NEWCOMER = 7250;

    private const GROUP = -100555;

    private function shop(array $branding = [], array $switches = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TSTART', 'bot_username' => 'shopbot', 'switches' => $switches,
            'branding' => array_merge([
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                ReferralGift::MODE_KEY => ReferralGift::SIGNUP_CREDIT,
                ReferralGift::LEGACY_AMOUNT_KEY => 10000,
            ], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'R']);

        return $tenant;
    }

    /** @return list<array<string, mixed>> every request the bot made, decoded */
    private function send(Tenant $tenant, string $text, int $from, ?int $chat = null, string $type = 'private'): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $chat ?? $from, 'type' => $type] + ($type === 'private' ? [] : ['title' => 'Shop group']),
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]],
        ]], Update::class));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = ['method' => basename($r['request']->getUri()->getPath())] + (TelegramRequests::decode($r['request']) ?: []);
            }
        }

        return $out;
    }

    /**
     * A `/start` typed in a group is somebody talking to the room, not opening the shop.
     *
     * Telegram delivers `/start@shopbot` (and a bare `/start` when this bot spoke last) from any group
     * the bot sits in — the shop's own discussion group, a required-join group. The route answered it
     * as a private `/start`: the full main menu posted into the group, the shop's bottom keyboard
     * installed under EVERY member's message box (a reply keyboard in a group is everybody's), that
     * install remembered against the one member so their real private `/start` never got it, and
     * `/start@shopbot <id>` attributing them as somebody's referral — welcome credit included.
     */
    public function test_a_start_in_a_group_is_not_answered_and_attributes_nobody(): void
    {
        $tenant = $this->shop();

        foreach (['/start', '/start@shopbot', '/start@shopbot '.self::REFERRER, '/start '.self::REFERRER] as $text) {
            $sent = $this->send($tenant, $text, self::NEWCOMER, self::GROUP, 'supergroup');

            $this->assertSame([], $this->public($sent), "«{$text}» in a group posts nothing the room can read");
            // `/start@shopbot` reaches the route only when the bot knows its own name, which the
            // fake does not; the bare command is the one this can watch being answered.
            if (! str_contains($text, '@')) {
                $this->assertWhisperedTo(self::NEWCOMER, $sent, $text);
            }
        }

        $newcomer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::NEWCOMER)->first();
        $this->assertNull($newcomer?->referrer_id, 'no referral attributed from a group');
        $this->assertSame(0, (int) ($newcomer?->wallet_balance ?? 0), 'and no welcome gift paid for it');

        // …and the same person's real `/start` in private still works, payload and all.
        $this->send($tenant, '/start '.self::REFERRER, self::NEWCOMER);
        $newcomer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::NEWCOMER)->firstOrFail();
        $this->assertSame(BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::REFERRER)->value('id'), (int) $newcomer->referrer_id);
        $this->assertSame(10000, (int) $newcomer->wallet_balance);
    }

    /** «/admin» in the shop's group drew the whole admin panel for every member to read. */
    public function test_admin_in_a_group_posts_nothing_and_still_works_in_private(): void
    {
        $tenant = $this->shop();

        foreach (['/admin', '/admin@shopbot'] as $text) {
            $sent = $this->send($tenant, $text, self::ADMIN, self::GROUP, 'supergroup');
            $this->assertSame([], $this->public($sent), "«{$text}» posts nothing the group can read");
            if (! str_contains($text, '@')) {
                $this->assertWhisperedTo(self::ADMIN, $sent, $text);
            }
        }

        // A non-admin gets the very same sentence: «/admin» is not a way to learn who runs the shop.
        $stranger = $this->send($tenant, '/admin', self::NEWCOMER, self::GROUP, 'supergroup');
        $this->assertWhisperedTo(self::NEWCOMER, $stranger, '/admin');
        $this->assertSame($this->texts($this->send($tenant, '/admin', self::ADMIN, self::GROUP, 'supergroup')), $this->texts($stranger));

        $private = $this->send($tenant, '/admin', self::ADMIN);
        $this->assertNotEmpty(array_filter($private, fn (array $r) => in_array($r['method'], ['sendMessage', 'editMessageText'], true)), 'the admin still gets the panel in private');
    }

    /** @return list<array<string,mixed>> what went into the group for everyone to read */
    private function public(array $sent): array
    {
        return array_values(array_filter($sent, fn (array $r) => (int) ($r['chat_id'] ?? self::GROUP) === self::GROUP
            && empty($r['ephemeral_message_parameters'])));
    }

    /** One message in the group, seen by `$who` alone, pointing to the private chat. */
    private function assertWhisperedTo(int $who, array $sent, string $text): void
    {
        $whispers = array_values(array_filter($sent, fn (array $r) => ($r['method'] ?? '') === 'sendMessage'
            && (int) ($r['chat_id'] ?? 0) === self::GROUP && ! empty($r['ephemeral_message_parameters'])));

        $this->assertCount(1, $whispers, "«{$text}» answers its sender, and only them");
        $this->assertSame($who, (int) $whispers[0]['ephemeral_message_parameters']['receiver_user_id']);
        $this->assertStringContainsString('t.me/shopbot', json_encode($whispers[0]['reply_markup'], JSON_UNESCAPED_SLASHES));
        $this->assertStringNotContainsString('start=', json_encode($whispers[0]['reply_markup'], JSON_UNESCAPED_SLASHES), 'no payload rides into the link');
    }

    /** @return list<string> */
    private function texts(array $sent): array
    {
        return array_map(fn (array $r) => (string) ($r['text'] ?? ''), $sent);
    }

    /**
     * The invite-only door stands in front of the main menu itself, not only in front of `/start`.
     *
     * `/start` turned a stranger away — unless the payload was their OWN Telegram id, which answered
     * «you cannot use your own link» and then drew the full menu, or a gift link with a dead code,
     * which drew it too. And any «🔙 منوی اصلی» left in a message from before the shop closed its door
     * opened it as well. The menu is where every other door is one tap away.
     */
    public function test_an_invite_only_shop_never_draws_its_menu_for_a_stranger(): void
    {
        $tenant = $this->shop(switches: ['invite_only' => true]);
        $menu = fn (array $sent): bool => str_contains(json_encode($sent, JSON_UNESCAPED_UNICODE), 'menu:buy');

        foreach (['/start', '/start '.self::NEWCOMER, '/start giftsvc_NOPE'] as $text) {
            $sent = $this->send($tenant, $text, self::NEWCOMER);
            $this->assertFalse($menu($sent), "«{$text}» does not open the shop to a stranger");
            $this->assertStringContainsString('لینک دعوت', json_encode($sent, JSON_UNESCAPED_UNICODE), "«{$text}» shows the closed door");
        }

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'menu:main',
            'from' => ['id' => self::NEWCOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 9, 'date' => 1000, 'text' => 'old', 'chat' => ['id' => self::NEWCOMER, 'type' => 'private']],
        ]], Update::class));
        $tapped = json_encode(array_map(fn ($r) => TelegramRequests::decode($r['request'] ?? null), $bot->getRequestHistory()), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('menu:buy', $tapped, 'nor does an old «🔙 منوی اصلی»');

        // Somebody who came in on a link is through.
        $this->assertTrue($menu($this->send($tenant, '/start '.self::REFERRER, self::NEWCOMER)));
    }
}
