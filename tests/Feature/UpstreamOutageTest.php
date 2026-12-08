<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SendUpstreamOutageNoticeJob;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\TelegramSender;
use App\Support\UpstreamOutage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A bot that is up under a shop that is down (a reseller bot under a stopped parent shop): its webhook answers 200,
 * whoever writes is told — the customer «unavailable for now», the owner why — and the owners are told
 * by the hourly sweep whether or not they write. Nothing is processed until the parent is back.
 */
class UpstreamOutageTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 501;

    private const CUSTOMER = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(string $slug, string $status = 'active', ?Tenant $parent = null, array $owners = [9]): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Shop '.$slug, 'type' => $parent ? 'reseller' : 'seller', 'status' => $status,
            'parent_tenant_id' => $parent?->id, 'currency' => 'IRT', 'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot',
            'webhook_secret' => $slug.'-secret', 'branding' => ['name' => $slug, 'admin_ids' => $owners],
        ]);
    }

    private function deliver(Tenant $tenant, int $from, string $chatType = 'private', ?string $secret = null)
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret ?? $tenant->webhook_secret])
            ->postJson("/bot/webhook/{$tenant->webhook_secret}", ['update_id' => random_int(1, 1_000_000), 'message' => [
                'message_id' => 1, 'date' => time(), 'text' => '/start',
                'chat' => ['id' => $chatType === 'private' ? $from : -100123, 'type' => $chatType],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ]]);
    }

    public function test_a_customer_of_a_bot_under_a_suspended_shop_is_told_once_in_a_while(): void
    {
        Queue::fake();
        $parent = $this->shop('par', 'suspended');
        $child = $this->shop('kid', parent: $parent, owners: [self::OWNER]);

        $this->deliver($child, self::CUSTOMER)->assertNoContent();
        $this->deliver($child, self::CUSTOMER)->assertNoContent();

        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, 1);
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => $j->chatId === self::CUSTOMER && $j->text === UpstreamOutage::CUSTOMER_TEXT);
        $this->assertSame(0, BotUser::acrossTenants()->where('tenant_id', $child->id)->count(), 'nothing processed');

        $this->travel(UpstreamOutage::CUSTOMER_EVERY_HOURS + 1)->hours();
        $this->deliver($child, self::CUSTOMER)->assertNoContent();
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, 2);
    }

    public function test_the_owner_writing_to_their_own_bot_is_told_why_and_by_whom(): void
    {
        Queue::fake();
        $parent = $this->shop('par', 'suspended');
        $child = $this->shop('kid', parent: $parent, owners: [self::OWNER]);

        $this->deliver($child, self::OWNER)->assertNoContent();

        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => $j->chatId === self::OWNER
            && str_contains($j->text, '@parbot') && str_contains($j->text, 'تمدید'));
    }

    public function test_only_a_private_chat_with_the_right_secret_is_answered_and_a_bot_down_on_its_own_still_refuses(): void
    {
        Queue::fake();
        $parent = $this->shop('par', 'suspended');
        $child = $this->shop('kid', parent: $parent);

        $this->deliver($child, self::CUSTOMER, secret: 'wrong')->assertForbidden();
        $this->deliver($child, self::CUSTOMER, chatType: 'supergroup')->assertNoContent();
        Queue::assertNothingPushed();

        // Suspended itself: the owner heard from billing; the webhook refuses as before.
        $this->deliver($parent, self::CUSTOMER)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_two_levels_down_the_notice_names_the_shop_that_lapsed(): void
    {
        $shop = $this->shop('top', 'suspended');
        $seat = $this->shop('seat', parent: $shop);
        $reseller = $this->shop('res', parent: $seat);

        $this->assertSame($shop->id, UpstreamOutage::downAncestor($reseller)?->id);
        $this->assertStringContainsString('@topbot', UpstreamOutage::ownerText($reseller, UpstreamOutage::downAncestor($reseller)));
        $this->assertNull(UpstreamOutage::downAncestor($shop), 'down on its own account: not this case');
        $shop->update(['status' => 'active']);
        $this->assertNull(UpstreamOutage::downAncestor($reseller->fresh()), 'back up');
    }

    public function test_the_sweep_tells_every_affected_bots_owners_once_a_week(): void
    {
        Queue::fake();
        $parent = $this->shop('par', 'suspended');
        $a = $this->shop('ka', parent: $parent, owners: [self::OWNER, 502]);
        $b = $this->shop('kb', parent: $parent, owners: []);
        $fine = $this->shop('kf', parent: $this->shop('ok'));

        $this->assertSame(1, UpstreamOutage::notifyOwners(), 'a bot with no owners on file has nobody to tell');
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, 2);
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => $j->tenantId === $a->id && $j->chatId === 502);
        Queue::assertNotPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => in_array($j->tenantId, [$b->id, $fine->id], true));

        $this->assertSame(0, UpstreamOutage::notifyOwners(), 'not again the same hour');
        $this->travel(UpstreamOutage::OWNER_EVERY_DAYS * 24 * 60 + 1)->minutes();
        $this->assertSame(1, UpstreamOutage::notifyOwners(), 'a weekly reminder while it lasts');

        $this->artisan('bot:upstream-outage')->assertSuccessful();
    }

    public function test_a_resellers_bot_tells_the_reseller_even_off_its_admin_list(): void
    {
        Queue::fake();
        $parent = $this->shop('par', 'suspended');
        $person = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8800, 'first_name' => 'R']);
        $reseller = Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $person->id, 'status' => 'active']);
        $bot = $this->shop('rb', parent: $parent, owners: []);
        $bot->forceFill(['reseller_id' => $reseller->id])->save();

        $this->assertSame(1, UpstreamOutage::notifyOwners());
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => $j->tenantId === $bot->id && $j->chatId === 8800);
    }

    public function test_the_notice_goes_through_the_bot_itself_and_not_after_the_parent_renewed(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $parent = $this->shop('par', 'suspended');
        $child = $this->shop('kid', parent: $parent);

        (new SendUpstreamOutageNoticeJob($child->id, self::CUSTOMER, UpstreamOutage::CUSTOMER_TEXT))->handle();
        $sent = array_values(array_filter($fake->getRequestHistory(), fn ($e) => str_ends_with($e['request']->getUri()->getPath(), 'sendMessage')));
        $this->assertCount(1, $sent);
        $this->assertSame(self::CUSTOMER, (int) TelegramRequests::decode($sent[0]['request'])['chat_id']);

        $parent->update(['status' => 'active']);
        (new SendUpstreamOutageNoticeJob($child->id, self::CUSTOMER, UpstreamOutage::CUSTOMER_TEXT))->handle();
        $this->assertCount(1, array_filter($fake->getRequestHistory(), fn ($e) => str_ends_with($e['request']->getUri()->getPath(), 'sendMessage')), 'renewed: the bot speaks for itself again');
    }
}
