<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Panels\PanelAdapterFactory;
use App\Support\SupportContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/**
 * What a customer of a reseller's own bot meets: the reseller's support id, never the main shop's, and
 * the discount-code button on their invoices for as long as the main shop leaves codes open there.
 */
class ResellerBotSupportContactTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->buildResellerWorld();
        $this->shop->update(['branding' => ['support' => '@main_shop_support'] + $this->shop->branding]);
        $this->sub->update(['payment_config' => ['card' => ['number' => '6037991111111111', 'holder' => 'x']]]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @param array<string,bool> $switches */
    private function subWith(?string $support, array $switches): void
    {
        $this->sub->update([
            'branding' => array_filter(['support' => $support]) + $this->sub->branding,
            'switches' => $switches + $this->sub->switches,
        ]);
        $this->sub->refresh();
    }

    public function test_a_customer_sees_the_resellers_id_and_not_the_main_shops(): void
    {
        $this->subWith('@reseller_help', ['support_direct' => true, 'support_tickets' => false]);

        $out = $this->tap($this->sub, 'menu:support', self::CUSTOMER);

        $this->assertStringContainsString('@reseller_help', $out);
        $this->assertStringContainsString('t.me/reseller_help', str_replace('\\/', '/', $out));
        $this->assertStringNotContainsString('main_shop_support', $out);
    }

    public function test_a_reseller_without_an_id_never_exposes_the_main_shops(): void
    {
        $this->subWith(null, ['support_direct' => true]);

        $this->assertStringNotContainsString('main_shop_support', $this->tap($this->sub, 'menu:support', self::CUSTOMER));
        $this->assertFalse(SupportContact::offered($this->sub));
        $settings = $this->tap($this->sub, 'admin:supportcfg', self::RESELLER);
        $this->assertStringContainsString('آیدی ثبت نشده', $settings);
        $this->assertStringNotContainsString('main_shop_support', $settings);
    }

    public function test_the_id_the_reseller_types_is_the_one_shown_once_direct_support_is_on(): void
    {
        $this->tap($this->sub, 'setval:support', self::RESELLER);
        $this->say($this->sub->fresh(), '@typed_by_reseller', self::RESELLER);
        $this->sub->refresh();

        // Saved with the switch still off: the settings say the customer does not see it yet.
        $this->assertSame('@typed_by_reseller', SupportContact::label($this->sub));
        $this->assertStringContainsString('تا روشنش نکنید مشتری آیدی را نمی‌بیند', $this->tap($this->sub, 'admin:supportcfg', self::RESELLER));

        $this->subWith('@typed_by_reseller', ['support_direct' => true]);
        $this->assertStringNotContainsString('تا روشنش نکنید', $this->tap($this->sub, 'admin:supportcfg', self::RESELLER));
        $this->assertStringContainsString('@typed_by_reseller', $this->tap($this->sub, 'menu:support', self::CUSTOMER));
    }

    public function test_the_main_shop_keeps_its_own_id(): void
    {
        $this->subWith('@reseller_help', ['support_direct' => true]);

        $this->assertSame('@main_shop_support', SupportContact::label($this->shop->fresh()));
    }
}
