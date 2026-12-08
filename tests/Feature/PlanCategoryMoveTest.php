<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «📂 تغییر دسته» — moving an existing VPN plan to another category from its card. */
class PlanCategoryMoveTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8181;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'pcm'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PCM', 'bot_username' => 'pcmbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function category(Tenant $tenant, string $name, string $kind = 'vpn'): Category
    {
        return Category::create(['tenant_id' => $tenant->id, 'name' => $name, 'is_visible' => true, 'kind' => $kind]);
    }

    private function plan(Tenant $tenant, Category $category, string $name, int $sort, array $attrs = []): Plan
    {
        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => $sort,
        ], $attrs));
    }

        public function test_moving_puts_the_plan_at_the_end_of_its_new_category(): void
    {
        $tenant = $this->shop();
        $a = $this->category($tenant, 'A');
        $b = $this->category($tenant, 'B');
        $plan = $this->plan($tenant, $a, 'moving', 1);
        $this->plan($tenant, $a, 'stays', 2);
        $this->plan($tenant, $b, 'b1', 1);
        $this->plan($tenant, $b, 'b2', 5);

        $this->tap($tenant, "plancatmvset:{$plan->id}:{$b->id}");

        $plan->refresh();
        $this->assertSame($b->id, (int) $plan->category_id);
        $this->assertSame(6, (int) $plan->sort_order, 'after everything already in B');
        $this->assertSame([3, 3], PlanOrder::position($plan));
    }

        public function test_a_deleted_category_or_another_shops_is_refused(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $a = $this->category($tenant, 'A');
        $foreignCat = $this->category($other, 'X');
        $plan = $this->plan($tenant, $a, 'p', 1);
        $gone = $this->category($tenant, 'gone');
        $goneId = $gone->id;
        $gone->delete();

        $this->tap($tenant, "plancatmvset:{$plan->id}:{$foreignCat->id}");
        $body = $this->tap($tenant, "plancatmvset:{$plan->id}:{$goneId}");

        $this->assertSame($a->id, (int) $plan->fresh()->category_id);
        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_another_shops_plan_cannot_be_moved(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $mine = $this->category($tenant, 'mine');
        $theirs = $this->category($other, 'theirs');
        $foreign = $this->plan($other, $theirs, 'f', 1);

        $this->tap($tenant, "plancatmvset:{$foreign->id}:{$mine->id}");

        $this->assertSame($theirs->id, (int) $foreign->fresh()->category_id);
    }

    public function test_a_ready_product_is_not_moved_through_the_plan_screen(): void
    {
        $tenant = $this->shop();
        $a = $this->category($tenant, 'A');
        $b = $this->category($tenant, 'B');
        $product = $this->plan($tenant, $a, 'manual', 1, ['is_manual' => true]);

        $this->tap($tenant, "plancatmvset:{$product->id}:{$b->id}");

        $this->assertSame($a->id, (int) $product->fresh()->category_id);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
