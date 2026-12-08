<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\BotText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «تغییر کل متن این بخش امکان پذیر هست؟» — the question that asks for the subscription name.
 *
 * Shop-editable now (BotText `service_name_prompt`, {example} = the name as it will be built), and the
 * default keeps the wording but leaves a blank line either side of the example, on a line of its own.
 */
class ServiceNamePromptTextTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location} */
    private function world(array $texts = []): array
    {
        $n = random_int(1, 99999);
        $tenant = Tenant::create([
            'slug' => "np{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:NP{$n}", 'bot_username' => "npbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900], 'texts' => $texts],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P1', 'base_url' => "http://np{$n}.test",
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Milad']);

        return compact('tenant', 'plan', 'location');
    }

    /** The text of the message the buy tap answered with. */
    private function promptText(Tenant $tenant, Plan $plan, Location $location): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => "buypp:{$location->panel_id}:{$plan->id}",
                'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::BUYER, 'type' => 'private'],
                    'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $text = '';
        foreach ($bot->getRequestHistory() as $r) {
            $body = isset($r['request']) ? (TelegramRequests::decode($r['request']) ?: []) : [];
            if (isset($body['text'], $body['message_id'])) {
                $text = (string) $body['text'];
            }
        }

        return $text;
    }

    public function test_the_default_keeps_the_wording_with_a_blank_line_either_side_of_the_example(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world();

        $text = $this->promptText($tenant, $plan, $location);

        $this->assertStringContainsString("نام نهایی اشتراک شما این‌گونه ساخته می‌شود:\n\nali_".self::BUYER."\n\nاینطوری اشتراک‌هایتان", $text);
        $this->assertStringContainsString('یک نام کوتاه با حروف انگلیسی', $text);
    }

    public function test_a_shops_own_text_is_used_with_the_example_filled_in(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world([
            'service_name_prompt' => "اسم بفرست\n\n\n{example}\n\n\nممنون",
        ]);

        $text = $this->promptText($tenant, $plan, $location);

        $this->assertSame("اسم بفرست\n\n\nali_".self::BUYER."\n\n\nممنون", $text);
    }

    public function test_it_is_listed_among_the_editable_texts_and_has_an_english_default(): void
    {
        $this->assertArrayHasKey('service_name_prompt', BotText::BOT);
        $this->assertStringContainsString('{example}', BotText::BOT['service_name_prompt'][0]);
        $this->assertStringContainsString("\n\n{example}\n\n", BotText::BOT['service_name_prompt'][1]);
        $this->assertStringContainsString("\n\n{example}\n\n", BotText::TRANSLATIONS['en']['bot']['service_name_prompt']);
    }

    public function test_a_reseller_bot_reads_its_own_text_not_the_parents(): void
    {
        ['tenant' => $parent] = $this->world(['service_name_prompt' => 'PARENT {example}']);
        $child = Tenant::create([
            'slug' => 'np-sub'.random_int(1, 9999), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:NPS'.random_int(1, 9999), 'bot_username' => 'npsub'.random_int(1, 9999),
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub', 'texts' => ['service_name_prompt' => 'CHILD {example}']],
        ]);

        $this->assertSame('CHILD ali', BotText::get($child, 'service_name_prompt', ['example' => 'ali']));
        $this->assertSame('PARENT ali', BotText::get($parent, 'service_name_prompt', ['example' => 'ali']));
    }
}
