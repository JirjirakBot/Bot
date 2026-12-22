<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\ResellerSelfScreen;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramAnswers;
use Tests\TestCase;

/**
 * A reseller's own white-label bot: creating one, and — the part that used to lose data —
 * SWAPPING its token later via «🤖 تغییر ربات اختصاصی».
 */
class ResellerOwnBotTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser} */
    private function world(): array
    {
        $parent = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'locale' => 'fa', 'bot_token' => 'parent-token', 'status' => 'active',
        ]);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 777, 'first_name' => 'Sara']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 15,
        ]);

        return compact('parent', 'reseller', 'user');
    }

    /** Drive saveResellerToken() with a fake child bot whose getMe() is canned. */
    private function submitToken(Tenant $parent, BotUser $user, string $token, string $username): Nutgram
    {
        $bot = Nutgram::fake();
        // getMe(), then setWebhook + setMyCommands, then the confirmation sendMessage.
        $bot->willReceive(TelegramAnswers::getMe(['id' => 1, 'is_bot' => true, 'first_name' => 'Child', 'username' => $username]));
        BotFactory::fakeUsing(fn () => $bot);

        try {
            $this->onScreen(ResellerSelfScreen::class, 'saveToken', $bot, $parent, $user->fresh(), $token);
        } finally {
            BotFactory::fakeUsing(null);
        }

        return $bot;
    }

    /**
     * A reseller must not be able to take over the shop's own bot by pasting its token: the webhook
     * would move to the reseller's tenant. The username check misses it while the shop row has no
     * username yet (webhook never armed), so the token is compared too.
     */
    public function test_a_reseller_cannot_attach_the_shops_own_bot_even_before_its_username_is_known(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $this->assertNull($parent->bot_username);

        $this->submitToken($parent, $user, 'parent-token', 'acme_bot');

        $this->assertNull($reseller->fresh()->ownTenant, 'no sub-bot was made out of the shop\'s own bot');
        $this->assertSame(0, Tenant::where('type', 'reseller')->count());
        $this->assertSame('parent-token', $parent->fresh()->bot_token);
    }

    public function test_a_reseller_cannot_attach_a_bot_whose_username_is_the_shops(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $parent->update(['bot_username' => 'acme_bot']);

        $this->submitToken($parent, $user, 'some-other-token', 'acme_bot');

        $this->assertNull($reseller->fresh()->ownTenant);
    }

    public function test_first_token_submission_creates_the_sub_tenant_with_defaults(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();

        $this->submitToken($parent, $user, 'child-token-1', 'sara_shop_bot');

        $sub = $reseller->fresh()->ownTenant;
        $this->assertNotNull($sub);
        $this->assertSame('reseller', $sub->type);
        $this->assertSame($parent->id, (int) $sub->parent_tenant_id);
        $this->assertSame('child-token-1', $sub->bot_token);
        $this->assertSame('sara_shop_bot', $sub->bot_username);
        $this->assertSame([777], $sub->branding['admin_ids']);
        $this->assertTrue((bool) $sub->switches['sales']);
        $this->assertNotEmpty($sub->webhook_secret);
    }

    /**
     * Regression: swapping the bot token re-seeded name/branding/switches from scratch, so a
     * reseller who moved to a new bot lost their brand name, admin ids, notification channels,
     * FAQs, menu layout and every toggle they had turned off.
     */
    public function test_swapping_the_bot_token_keeps_the_shops_configuration(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $this->submitToken($parent, $user, 'child-token-1', 'sara_shop_bot');

        // The reseller then configures their shop.
        $sub = $reseller->fresh()->ownTenant;
        $secret = $sub->webhook_secret;
        $slug = $sub->slug;
        $sub->update([
            'name' => 'Nova VPN',
            'branding' => array_merge($sub->branding ?? [], [
                'name' => 'Nova VPN',
                'faqs' => [['q' => 'چطور وصل شوم؟', 'a' => 'اپ را نصب کنید']],
                'notify_channels' => ['orders' => ['chat_id' => -100123, 'title' => 'Orders', 'thread_id' => null, 'staff_review' => false]],
            ]),
            'switches' => ['bot' => true, 'sales' => true, 'trial' => false],
        ]);

        // Now they swap in a different bot.
        $this->submitToken($parent, $user->fresh(), 'child-token-2', 'nova_vpn_bot');

        $sub = $reseller->fresh()->ownTenant;
        $this->assertSame('child-token-2', $sub->bot_token, 'the new token is live');
        $this->assertSame('nova_vpn_bot', $sub->bot_username);

        $this->assertSame('Nova VPN', $sub->name, 'shop name survives the swap');
        $this->assertSame('Nova VPN', $sub->branding['name']);
        $this->assertSame([777], $sub->branding['admin_ids'], 'admins survive');
        $this->assertCount(1, $sub->branding['faqs'], 'FAQs survive');
        $this->assertSame(-100123, (int) $sub->branding['notify_channels']['orders']['chat_id'], 'notify channels survive');
        $this->assertFalse((bool) $sub->switches['trial'], 'a toggle the reseller turned off stays off');

        // Identity that customers' links depend on must not churn either.
        $this->assertSame($secret, $sub->webhook_secret, 'webhook secret is stable');
        $this->assertSame($slug, $sub->slug, 'mini-app slug is stable');
        $this->assertSame(1, Tenant::where('type', 'reseller')->count(), 'no duplicate sub-tenant');
    }
}
