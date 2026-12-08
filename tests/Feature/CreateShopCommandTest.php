<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Tenant;
use App\Services\Provisioning\ShopBootstrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * One install = one shop. `bot:create-shop` makes THE shop on first install and refuses a second root
 * shop; reseller sub-bots (child tenants) are not root shops and are made by the reseller flow.
 */
class CreateShopCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        $fake = Nutgram::fake();
        $fake->willReceivePartial(['id' => 7, 'is_bot' => true, 'username' => 'first_shop_bot']);
        BotFactory::fakeUsing(fn () => $fake);
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_the_first_install_creates_the_one_shop_with_its_admin_and_connects_the_bot(): void
    {
        $this->artisan('bot:create-shop', ['--name' => 'Aria Shop', '--admin' => '555111', '--token' => self::TOKEN])
            ->assertSuccessful();

        $shop = Tenant::root();
        $this->assertNotNull($shop);
        $this->assertSame('seller', $shop->type);
        $this->assertNull($shop->parent_tenant_id);
        $this->assertSame('Aria Shop', $shop->name);
        $this->assertSame('active', $shop->status);
        $this->assertSame([555111], $shop->branding['admin_ids']);
        $this->assertSame(self::TOKEN, $shop->bot_token);
        $this->assertSame(40, strlen((string) $shop->webhook_secret));
        $this->assertSame('first_shop_bot', $shop->bot_username, 'the webhook arming read the username off Telegram');
    }

    public function test_a_second_root_shop_is_refused_with_what_to_do_instead(): void
    {
        $this->artisan('bot:create-shop', ['--name' => 'Aria Shop', '--admin' => '555111', '--token' => self::TOKEN])->assertSuccessful();

        $this->artisan('bot:create-shop', ['--name' => 'Another', '--admin' => '555111', '--token' => '999999:'.str_repeat('b', 30)])
            ->expectsOutputToContain('already has its shop')
            ->assertFailed();

        $this->assertSame(1, Tenant::whereNull('parent_tenant_id')->count());
    }

    public function test_the_service_refuses_a_second_root_even_when_the_first_has_reseller_bots(): void
    {
        $shop = app(ShopBootstrap::class)->create(['name' => 'One', 'bot_token' => self::TOKEN, 'admin_ids' => [1]]);
        Tenant::forceCreate(['type' => 'reseller', 'parent_tenant_id' => $shop->id, 'slug' => 'sara', 'name' => 'Sara', 'status' => 'active']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one shop');  // and says to use «تنظیمات فروشگاه» instead

        app(ShopBootstrap::class)->create(['name' => 'Two', 'bot_token' => '999999:'.str_repeat('b', 30), 'admin_ids' => [2]]);
    }

    public function test_a_bad_token_or_admin_id_creates_nothing(): void
    {
        $this->artisan('bot:create-shop', ['--name' => 'X', '--admin' => '@someone', '--token' => self::TOKEN])->assertFailed();
        $this->artisan('bot:create-shop', ['--name' => 'X', '--admin' => '555111', '--token' => 'not-a-token'])->assertFailed();

        $this->assertSame(0, Tenant::count());
    }
}
