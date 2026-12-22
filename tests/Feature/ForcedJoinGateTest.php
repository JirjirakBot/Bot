<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\RequiredChannels;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramAnswers;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Forced channel join: public and private chats, asked at /start or at a purchase, and ONE gate screen
 * with the rules when both are owed.
 */
class ForcedJoinGateTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private const PRIVATE_ID = -1001234567890;

    private string $token = '111111:AAaaBBbbCCccDDddEEeeFFffGGgg';

    private function shop(array $branding = [], string $slug = 'shop'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $slug === 'shop' ? $this->token : '2:T'.$slug, 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function ok(mixed $result): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => $result]));
    }

    private function member(string $status, int $id = self::CUSTOMER): Response
    {
        return $this->ok(['status' => $status, 'user' => ['id' => $id, 'is_bot' => false, 'first_name' => 'C']]);
    }

    /** getChatMember answering «the bot is an administrator here», with every field Telegram sends. */
    private function botAdmin(): Response
    {
        return $this->ok([
            'status' => 'administrator',
            'user' => ['id' => 777, 'is_bot' => true, 'first_name' => 'Bot'],
            'can_be_edited' => false, 'is_anonymous' => false, 'can_manage_chat' => true,
            'can_delete_messages' => true, 'can_manage_video_chats' => true,
            'can_restrict_members' => true, 'can_promote_members' => false,
            'can_change_info' => true, 'can_invite_users' => true,
            'can_send_welcome_messages' => false,
            'can_post_messages' => true,
        ]);
    }

    private function refused(): Response
    {
        return new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: member list is inaccessible']));
    }

    private function pipeline(Tenant $tenant, array $payload, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999)] + $payload));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, array $responses = [], int $from = self::CUSTOMER): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]], $responses);
    }

    private function say(Tenant $tenant, string $text, array $responses = [], int $from = self::CUSTOMER, array $extra = []): string
    {
        $message = [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
        ] + $extra;
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]];
        }

        return $this->pipeline($tenant, ['message' => $message], $responses);
    }

    private function privateChannel(): array
    {
        return [RequiredChannels::PRIVATE_KEY => [['id' => self::PRIVATE_ID, 'title' => 'VIP', 'invite' => 'https://t.me/+SECRET']]];
    }

    // ── where it is asked ───────────────────────────────────────────────

    public function test_by_default_the_menu_is_open_and_the_purchase_asks(): void
    {
        $tenant = $this->shop(['channels' => ['@shopnews']]);

        $start = $this->say($tenant, '/start');
        $this->assertStringNotContainsString('getChatMember', $start, 'membership is not asked at /start in buy mode');
        $this->assertStringContainsString('menu:buy', $start);

        $buy = $this->tap($tenant, 'menu:buy', [$this->member('left')]);
        $this->assertStringContainsString('https://t.me/shopnews', $buy);
        $this->assertStringContainsString('gateok:0', $buy);
        $this->assertStringContainsString('بررسی و ادامه', $buy);
    }

    public function test_in_start_mode_the_menu_waits_for_membership(): void
    {
        $tenant = $this->shop(['channels' => ['@shopnews'], RequiredChannels::MODE_KEY => RequiredChannels::MODE_START]);

        $out = $this->say($tenant, '/start', [$this->member('left')]);

        $this->assertStringContainsString('https://t.me/shopnews', $out);
        $this->assertStringNotContainsString('menu:buy', $out);
    }

    public function test_a_private_channel_is_checked_by_id_and_joined_through_its_invite(): void
    {
        $tenant = $this->shop($this->privateChannel());

        $out = $this->tap($tenant, 'menu:buy', [$this->member('left')]);

        $this->assertStringContainsString('"chat_id":'.self::PRIVATE_ID, $out, 'getChatMember by numeric id');
        $this->assertStringContainsString('SECRET', $out, 'the invite link is the join button');
        $this->assertStringContainsString('VIP', $out);
    }

    public function test_the_free_trial_respects_the_gate(): void
    {
        $tenant = $this->shop(['channels' => ['@shopnews']]);

        $out = $this->tap($tenant, 'menu:trial', [$this->member('left')]);

        $this->assertStringContainsString('gateok:0', $out);
        $this->assertSameIgnoringKeyOrder(['stage' => 'buy', 'tap' => 'menu:trial'], BotUser::where('telegram_id', self::CUSTOMER)->first()->meta[OnboardingGate::RESUME_KEY]);
    }

    public function test_an_unverifiable_channel_does_not_block(): void
    {
        $tenant = $this->shop(['channels' => ['@shopnews'], RequiredChannels::MODE_KEY => RequiredChannels::MODE_START]);

        $out = $this->say($tenant, '/start', [$this->refused()]);

        $this->assertStringContainsString('menu:buy', $out, 'fails open');
    }

    public function test_admins_skip_the_join(): void
    {
        $tenant = $this->shop(['channels' => ['@shopnews'], RequiredChannels::MODE_KEY => RequiredChannels::MODE_START]);

        $out = $this->say($tenant, '/start', [], self::ADMIN);

        $this->assertStringNotContainsString('getChatMember', $out);
        $this->assertStringContainsString('admin:menu', $out);
    }

    // ── one gate for rules and channels ─────────────────────────────────

    public function test_rules_and_channels_share_one_screen_and_one_button(): void
    {
        $tenant = $this->shop([
            'channels' => ['@shopnews'],
            RequiredChannels::MODE_KEY => RequiredChannels::MODE_START,
            'rules' => ['enabled' => true, 'text' => 'بند یک', 'version' => 2, 'reaccept' => true],
        ]);

        $out = $this->say($tenant, '/start', [$this->member('left')]);

        $this->assertSame(1, substr_count($out, 'gateok:'), 'one button');
        $this->assertStringContainsString('gateok:2', $out);
        $this->assertStringContainsString('بند یک', $out);
        $this->assertStringContainsString('https://t.me/shopnews', $out);
        $this->assertStringContainsString('بررسی و ادامه', $out);
    }

    public function test_continue_refuses_until_joined_then_accepts_the_rules_and_resumes(): void
    {
        $tenant = $this->shop([
            'channels' => ['@shopnews'],
            RequiredChannels::MODE_KEY => RequiredChannels::MODE_START,
            'rules' => ['enabled' => true, 'text' => 'بند یک', 'version' => 1, 'reaccept' => true],
        ]);
        $this->say($tenant, '/start menu_wallet', [$this->member('left')]);

        $still = $this->tap($tenant, 'gateok:1', [$this->member('left')]);
        $this->assertStringContainsString('هنوز همهٔ شرایط', $still);
        $this->assertArrayHasKey(OnboardingGate::RESUME_KEY, BotUser::where('telegram_id', self::CUSTOMER)->first()->meta);

        $through = $this->tap($tenant, 'gateok:1', [$this->member('member'), $this->member('member')]);
        $this->assertSame(1, BotUser::where('telegram_id', self::CUSTOMER)->first()->rules_accepted_version);
        $this->assertStringContainsString('wallet:topup', $through, 'the deep link it was stopped on');
    }

    // ── the admin's side ────────────────────────────────────────────────

    public function test_the_admin_adds_a_private_channel_by_id_then_its_invite_link(): void
    {
        $tenant = $this->shop();
        $other = $this->shop([], 'other');

        $this->assertStringContainsString('chaddpriv', $this->tap($tenant, 'admin:channels', [], self::ADMIN));
        $this->tap($tenant, 'chaddpriv', [], self::ADMIN);
        $step2 = $this->say($tenant, '-1001234567890', [
            $this->ok(TelegramAnswers::getMe(['id' => 777, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'shopbot'])),
            $this->botAdmin(),
            $this->ok(TelegramAnswers::getChat(['id' => self::PRIVATE_ID, 'type' => 'channel', 'title' => 'کانال VIP'])),
        ], self::ADMIN);
        $this->assertStringContainsString('chprivauto', $step2);

        $this->say($tenant, 'https://t.me/+AbCdEf', [], self::ADMIN);

        $this->assertSame(
            [['id' => self::PRIVATE_ID, 'title' => 'کانال VIP', 'invite' => 'https://t.me/+AbCdEf']],
            RequiredChannels::privates($tenant->fresh()),
        );
        $this->assertSame([], RequiredChannels::privates($other->fresh()), 'another shop is untouched');
    }

    public function test_a_chat_the_bot_is_not_admin_of_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'chaddpriv', [], self::ADMIN);
        $out = $this->say($tenant, '-1001234567890', [
            $this->ok(TelegramAnswers::getMe(['id' => 777, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'shopbot'])),
            $this->member('member', 777),
        ], self::ADMIN);

        $this->assertStringContainsString('ادمین نیست', $out);
        $this->assertSame([], RequiredChannels::privates($tenant->fresh()));
        $this->assertSame('addprivch', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'still armed');
    }

    public function test_a_forwarded_channel_post_names_the_chat(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'chaddpriv', [], self::ADMIN);
        $out = $this->say($tenant, 'a post', [
            $this->ok(TelegramAnswers::getMe(['id' => 777, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'shopbot'])),
            $this->botAdmin(),
        ], self::ADMIN, ['forward_origin' => [
            'type' => 'channel', 'date' => 1000, 'message_id' => 5,
            'chat' => ['id' => self::PRIVATE_ID, 'type' => 'channel', 'title' => 'کانال فورواردی'],
        ]]);

        $this->assertStringContainsString('کانال فورواردی', $out);
        $this->assertSame(self::PRIVATE_ID, BotUser::where('telegram_id', self::ADMIN)->first()->meta['chpriv_wizard']['id'] ?? null);
    }

    public function test_the_mode_toggles_and_a_private_channel_is_deleted_with_confirmation(): void
    {
        $tenant = $this->shop($this->privateChannel());

        $this->tap($tenant, 'chgate', [], self::ADMIN);
        $this->assertSame(RequiredChannels::MODE_START, RequiredChannels::mode($tenant->fresh()));

        $this->assertStringContainsString('chpdel:'.self::PRIVATE_ID, $this->tap($tenant, 'chpdelask:0', [], self::ADMIN));
        $this->tap($tenant, 'chpdel:'.self::PRIVATE_ID, [], self::CUSTOMER);
        $this->assertCount(1, RequiredChannels::privates($tenant->fresh()), 'a customer cannot delete it');
        $this->tap($tenant, 'chpdel:'.self::PRIVATE_ID, [], self::ADMIN);
        $this->assertSame([], RequiredChannels::privates($tenant->fresh()));
    }

    // ── the mini app ────────────────────────────────────────────────────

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

    public function test_the_mini_app_purchase_respects_the_channels(): void
    {
        $tenant = $this->shop($this->privateChannel());
        // The mini app asks Telegram through the shop's cached bot; hand it one that answers «left».
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => Nutgram::fake(responses: [$this->member('left')]));

        try {
            $this->postJson('/app/shop/api/buy', ['initData' => $this->initData(self::CUSTOMER), 'plan' => 1])
                ->assertStatus(403)
                ->assertJsonPath('code', 'gate')
                ->assertJsonPath('gate.channels.0.url', 'https://t.me/+SECRET')
                ->assertJsonPath('gate.rules', null);
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }

    public function test_a_mini_app_renewal_asks_the_rules_but_never_the_channels(): void
    {
        $tenant = $this->shop($this->privateChannel());
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => Nutgram::fake(responses: [$this->member('left'), $this->member('left')]));

        try {
            // Left the channel, no rules: the renewal goes on to its own checks (here: no such service).
            $this->postJson('/app/shop/api/renew', ['initData' => $this->initData(self::CUSTOMER), 'id' => 999])
                ->assertStatus(404);

            // Rules owed: refused with a gate that holds the rules alone.
            $tenant->update(['branding' => array_merge($tenant->branding, ['rules' => ['enabled' => true, 'text' => 'قانون', 'version' => 1, 'reaccept' => true]])]);
            $this->postJson('/app/shop/api/renew', ['initData' => $this->initData(self::CUSTOMER), 'id' => 999])
                ->assertStatus(403)
                ->assertJsonPath('code', 'gate')
                ->assertJsonPath('gate.rules.version', 1)
                ->assertJsonPath('gate.channels', []);
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }

    public function test_an_unverifiable_channel_is_not_asked_or_reported_on_every_main_menu(): void
    {
        Exceptions::fake();
        $tenant = $this->shop($this->privateChannel() + [RequiredChannels::MODE_KEY => RequiredChannels::MODE_START]);

        $first = $this->tap($tenant, 'menu:main', [$this->refused()]);
        // Nothing queued: were getChatMember asked, it would get the fake's default reply and show up.
        $second = $this->tap($tenant, 'menu:main');
        $third = $this->say($tenant, '/start', from: 5552);

        $this->assertStringContainsString('getChatMember', $first);
        $this->assertStringContainsString('menu:buy', $first, 'still fails open');
        $this->assertStringNotContainsString('getChatMember', $second, 'not asked again inside the window');
        $this->assertStringNotContainsString('getChatMember', $third, 'nor for the next customer');
        $this->assertStringContainsString('menu:buy', $third);
        Exceptions::assertReportedCount(1);
    }

    public function test_the_purchase_still_asks_an_unverifiable_channel_live_but_reports_once(): void
    {
        Exceptions::fake();
        $tenant = $this->shop($this->privateChannel());

        $this->tap($tenant, 'menu:buy', [$this->refused()]);
        $again = $this->tap($tenant, 'menu:buy', [$this->refused()]);

        $this->assertStringContainsString('getChatMember', $again, 'a sale gets the real answer');
        Exceptions::assertReportedCount(1);
    }

    // ── a gate longer than one message ──────────────────────────────────

    /** @return list<array{method: string, body: array}> every request in a pipeline() transcript */
    private function requests(string $out): array
    {
        $lines = explode("\n", trim($out));
        $calls = [];
        for ($i = 0; $i + 1 < count($lines); $i += 2) {
            $calls[] = ['method' => basename($lines[$i]), 'body' => (array) json_decode($lines[$i + 1], true)];
        }

        return $calls;
    }

    private static function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    public function test_rules_and_many_channels_too_long_for_one_message_go_as_two(): void
    {
        $rules = str_repeat('بند قانون ', 350);   // 3500 characters, ShopRules::MAX_LENGTH
        $privates = [];
        foreach (range(1, 40) as $n) {
            $privates[] = ['id' => -100200 - $n, 'title' => 'کانال خصوصی شمارهٔ '.$n.' فروشگاه', 'invite' => 'https://t.me/+c'.$n];
        }
        $tenant = $this->shop([
            'rules' => ['enabled' => true, 'text' => $rules, 'version' => 1, 'reaccept' => true],
            RequiredChannels::PRIVATE_KEY => $privates,
            RequiredChannels::MODE_KEY => RequiredChannels::MODE_START,
        ]);

        $out = $this->say($tenant, '/start', array_fill(0, 40, $this->member('left')));

        $sends = array_values(array_filter($this->requests($out), fn (array $c): bool => $c['method'] === 'sendMessage'));
        $this->assertCount(2, $sends, 'the rules, then the gate');
        foreach ($sends as $send) {
            $this->assertLessThanOrEqual(4096, self::units((string) $send['body']['text']));
        }
        $this->assertStringContainsString(trim($rules), $sends[0]['body']['text'], 'every word of the rules is still read');
        $this->assertStringContainsString('gateok:1', json_encode($sends[1]['body']['reply_markup']));
        $this->assertStringContainsString('پیام بالا', $sends[1]['body']['text']);
        $this->assertStringContainsString('کانال خصوصی شمارهٔ 40', $sends[1]['body']['text']);
    }

    public function test_a_gate_that_fits_is_still_one_message(): void
    {
        $tenant = $this->shop(['rules' => ['enabled' => true, 'text' => 'قانون کوتاه', 'version' => 1, 'reaccept' => true]]);

        $sends = array_values(array_filter($this->requests($this->say($tenant, '/start')), fn (array $c): bool => $c['method'] === 'sendMessage'));

        $this->assertCount(1, $sends);
        $this->assertStringContainsString('قانون کوتاه', $sends[0]['body']['text']);
    }

    public function test_an_edit_telegram_refuses_is_reported_and_the_gate_is_sent_instead(): void
    {
        Exceptions::fake();
        $tenant = $this->shop(['rules' => ['enabled' => true, 'text' => 'قانون', 'version' => 1, 'reaccept' => true]]);
        $refused = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities"]));

        $calls = $this->requests($this->tap($tenant, 'menu:buy', [$refused]));

        $methods = array_column($calls, 'method');
        $this->assertSame('editMessageText', $methods[0]);
        $send = collect($calls)->firstWhere('method', 'sendMessage');
        $this->assertNotNull($send, 'the gate still reaches the customer');
        $this->assertStringContainsString('gateok:1', json_encode($send['body']['reply_markup']));
        $this->assertContains('answerCallbackQuery', $methods);
        Exceptions::assertReported(fn (TelegramException $e) => str_contains($e->getMessage(), "can't parse entities"));
    }

    // ── private channels ────────────────────────────────────────────────

    public function test_an_invite_link_typed_for_one_private_channel_never_lands_on_another(): void
    {
        $tenant = $this->shop([RequiredChannels::PRIVATE_KEY => [
            ['id' => -1001, 'title' => 'A', 'invite' => 'https://t.me/+aaaa'],
            ['id' => -1002, 'title' => 'B', 'invite' => 'https://t.me/+bbbb'],
            ['id' => -1003, 'title' => 'C', 'invite' => 'https://t.me/+cccc'],
        ]]);

        $this->tap($tenant, 'chpinv:1', from: self::ADMIN);          // editing B's link
        $this->tap($tenant, 'chpdelask:0', from: self::ADMIN);
        $this->tap($tenant, 'chpdel:-1001', from: self::ADMIN);      // meanwhile A is removed: C is now #1
        $this->say($tenant, 'https://t.me/+newlink', from: self::ADMIN);

        $rows = collect(RequiredChannels::privates($tenant->fresh()))->keyBy('id');
        $this->assertSame('https://t.me/+cccc', $rows[-1003]['invite'], 'C keeps its own link');
        $this->assertSame('https://t.me/+bbbb', $rows[-1002]['invite']);
    }

    public function test_an_invite_link_edit_still_saves_when_nothing_moved(): void
    {
        $tenant = $this->shop([RequiredChannels::PRIVATE_KEY => [
            ['id' => -1001, 'title' => 'A', 'invite' => 'https://t.me/+aaaa'],
        ]]);

        $this->tap($tenant, 'chpinv:0', from: self::ADMIN);
        $out = $this->say($tenant, 'https://t.me/+fresh', from: self::ADMIN);

        $this->assertStringContainsString('لینک دعوت ذخیره شد', $out);
        $this->assertSame('https://t.me/+fresh', RequiredChannels::privates($tenant->fresh())[0]['invite']);
        $this->assertArrayNotHasKey('chpinv_wizard', BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }
}
