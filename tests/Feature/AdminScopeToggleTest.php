<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔑 دسترسی‌های ادمین» with real Telegram ids.
 *
 * A ten-digit id is a numeric string, which PHP stores as an integer key — and array_merge renumbers
 * integer keys. The toggle wrote the scopes under `0`, the admin read back as unrestricted, and the
 * screen said «خاموش شد» on every tap while every row stayed 🟢.
 */
class AdminScopeToggleTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 7292317827;

    private const AGENT = 6901355590;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'scopetoggle', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SCOPE', 'bot_username' => 'scopebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::AGENT]],
        ]);
        foreach ([self::OWNER, self::AGENT] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::OWNER, 'type' => 'private'],
                'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    public function test_turning_a_section_off_for_a_real_telegram_id_sticks_and_shows(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'admscope:'.self::AGENT.':tickets');

        $held = app(Guards::class)->scopesFor($tenant->fresh(), self::AGENT);
        $this->assertNotContains('tickets', $held, 'the scope was stored under the admin, not under 0');
        $this->assertCount(count(Guards::SCOPES) - 1, $held);
        $this->assertArrayHasKey((string) self::AGENT, $tenant->fresh()->branding['admin_scopes']);
        $this->assertStringContainsString('🔴 '.Guards::SCOPES['tickets'], $out, 'the redrawn screen shows it off');

        // A second section on the same admin keeps the first one off.
        $this->tap($tenant->fresh(), 'admscope:'.self::AGENT.':catalog');
        $held = app(Guards::class)->scopesFor($tenant->fresh(), self::AGENT);
        $this->assertNotContains('tickets', $held);
        $this->assertNotContains('catalog', $held);

        // …and switching it back on works too.
        $this->tap($tenant->fresh(), 'admscope:'.self::AGENT.':tickets');
        $this->assertContains('tickets', app(Guards::class)->scopesFor($tenant->fresh(), self::AGENT));
    }

    public function test_two_admins_keep_their_own_scopes(): void
    {
        $tenant = $this->shop();
        $branding = $tenant->branding;
        $branding['admin_ids'][] = 5550001112;
        $tenant->update(['branding' => $branding]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5550001112, 'first_name' => 'B']);

        $this->tap($tenant->fresh(), 'admscope:'.self::AGENT.':tickets');
        $this->tap($tenant->fresh(), 'admscope:5550001112:finance');

        $guards = app(Guards::class);
        $this->assertNotContains('tickets', $guards->scopesFor($tenant->fresh(), self::AGENT));
        $this->assertContains('finance', $guards->scopesFor($tenant->fresh(), self::AGENT), 'the second admin\'s change did not overwrite the first');
        $this->assertNotContains('finance', $guards->scopesFor($tenant->fresh(), 5550001112));
    }
}
