<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Staff notices reach the admins whose SECTION they are.
 *
 * Once, an admin narrowed to tickets and catalog — «مالی و پرداخت» and «آمار» off — still
 * received every bank deposit approved by SMS, every sale with its amount, and the nightly sales
 * report, because the DM fan-out never asked about scopes.
 */
class AdminNotifierScopeTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const TICKETS_ONLY = 901;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $this->fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $scopes = [self::TICKETS_ONLY => ['tickets', 'catalog', 'panels', 'marketing', 'users', 'settings']]): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'scoped'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SC', 'bot_username' => 'scopedbot',
            'branding' => array_filter([
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::TICKETS_ONLY],
                'admin_scopes' => $scopes ?: null,
            ]),
        ]);
        foreach ([self::OWNER, self::TICKETS_ONLY] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    /** @return list<int> */
    private function sentTo(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out[] = (int) (TelegramRequests::decode($r['request'])['chat_id'] ?? 0);
            }
        }
        sort($out);

        return $out;
    }

    public function test_money_and_reports_reach_only_the_admins_whose_section_they_are(): void
    {
        $tenant = $this->shop();

        $this->assertSame([self::OWNER], AdminNotifier::recipients($tenant, 'orders'));
        $this->assertSame([self::OWNER], AdminNotifier::recipients($tenant, 'sales'));
        $this->assertSame([self::OWNER], AdminNotifier::recipients($tenant, 'reports'), 'the nightly report is «آمار»');
        $this->assertSame([self::OWNER], AdminNotifier::recipients($tenant, null, 'finance'), 'a deposit notice names its section');
        $this->assertSame([self::OWNER, self::TICKETS_ONLY], AdminNotifier::recipients($tenant, 'tickets'));
        $this->assertSame([self::OWNER, self::TICKETS_ONLY], AdminNotifier::recipients($tenant, 'ops'), 'technical alarms reach everyone');
        $this->assertSame([self::OWNER, self::TICKETS_ONLY], AdminNotifier::recipients($tenant, null), 'an unscoped notice reaches everyone');
        $this->assertSame([self::OWNER], AdminNotifier::recipients($tenant, 'backups'), 'a file of every customer: full admins only');
    }

    public function test_a_deposit_notice_is_not_delivered_to_an_admin_without_finance(): void
    {
        $tenant = $this->shop();

        AdminNotifier::sendHtml($tenant, '🤖 <b>تأیید خودکار با پیامک بانک</b>', scope: 'finance');
        AdminNotifier::send($tenant, '📊 گزارش روزانه', stream: 'reports');

        $this->assertSame([self::OWNER, self::OWNER], $this->sentTo());
    }

    /** A shop that never narrowed anybody: every admin, exactly as before. */
    public function test_a_shop_without_scopes_is_unchanged(): void
    {
        $tenant = $this->shop([]);

        AdminNotifier::send($tenant, '📊 گزارش روزانه', stream: 'reports');

        $this->assertSame([self::OWNER, self::TICKETS_ONLY], $this->sentTo());
    }

    /** The section's only admin blocked the bot: the other admins are told, as all of them were before. */
    public function test_a_section_nobody_in_it_can_be_reached_falls_back_to_the_others(): void
    {
        $tenant = $this->shop();
        $handler = (new \ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        $handler->append(new Response(403, [], (string) json_encode([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ])));
        $handler->append(new Response(200, [], (string) json_encode([
            'ok' => true, 'result' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::TICKETS_ONLY, 'type' => 'private']],
        ])));

        $reached = AdminNotifier::sendHtml($tenant, '⚠️ <b>تأیید خودکار انجام نشد</b>', scope: 'finance');

        $this->assertSame(1, $reached);
        $this->assertSame([self::OWNER, self::TICKETS_ONLY], $this->sentTo(), 'the section first, then the others');
    }

    /** When nobody holds the section, everybody is told — never nobody. */
    public function test_a_section_nobody_holds_falls_back_to_every_admin(): void
    {
        $tenant = $this->shop([
            self::OWNER => ['tickets', 'catalog', 'panels', 'marketing', 'users', 'settings', 'stats'],
            self::TICKETS_ONLY => ['tickets'],
        ]);

        $this->assertSame([self::OWNER, self::TICKETS_ONLY], AdminNotifier::recipients($tenant, null, 'finance'));
    }
}
