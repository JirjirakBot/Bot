<?php

namespace Tests\Support;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;

/**
 * A shop, one reseller sub-bot under it, a customer in that sub-bot, and the two-way plumbing to drive
 * either bot with taps and typed text — shared by the reseller-feature tests so each file asserts
 * behaviour instead of rebuilding the same world.
 */
trait ResellerBotFixture
{
    protected const OWNER = 7500;

    protected const RESELLER = 7600;

    protected const CUSTOMER = 7601;

    protected Tenant $shop;

    protected Tenant $sub;

    protected Reseller $reseller;

    protected Panel $panel;

    protected Location $node;

    protected Category $category;

    protected Plan $plan;

    protected function buildResellerWorld(int $discountPercent = 20): void
    {
        $this->shop = Tenant::create([
            'slug' => 'rfx', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RFX', 'bot_username' => 'rfxbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $person = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'rfx-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'bot_token' => '2:RFXS', 'bot_username' => 'rfxsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]], 'switches' => ['bot' => true, 'sales' => true],
        ]);
        $this->reseller = Reseller::create([
            'bot_user_id' => $person->id, 'parent_tenant_id' => $this->shop->id, 'tenant_id' => $this->sub->id,
            'tier' => 'normal', 'credit' => 1_000_000, 'status' => 'active', 'discount_percent' => $discountPercent,
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $this->panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://de.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $this->node = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $this->panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true]);
        $this->category = Category::create(['tenant_id' => $this->shop->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => 'Alpha',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->node->id => ['price_delta' => 0]]);
    }

    /** Everything the bot sent for one callback tap, decoded and concatenated. */
    protected function tap(Tenant $tenant, string $data, int $from): string
    {
        return $this->drive($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    /** Everything the bot sent for one typed message. */
    protected function say(Tenant $tenant, string $text, int $from): string
    {
        return $this->drive($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => time(), 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    /** @param array<string,mixed> $payload */
    private function drive(Tenant $tenant, array $payload): string
    {
        Cache::flush();   // the anti-flood limiter would otherwise drop later updates in one test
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
}
