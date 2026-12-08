<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\InfoBlock;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Deleting catalogue entries that still have something hanging off them.
 */
class CatalogueDeleteEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,location:Location,plan:Plan,category:Category} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'del', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DEL', 'bot_username' => 'delbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return compact('tenant', 'panel', 'location', 'plan', 'category');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /**
     * «حذف + بازگشت وجه» promises — in its own docblock and to the test beside it — that the plan is
     * deleted LAST so a run where a refund failed can be repeated. It deleted the plan anyway, and
     * `orders.plan_id` is nullOnDelete: the unpaid buyer's order lost its plan, so the repeat that
     * the ⚠️ line tells the operator to do found nothing to refund, ever.
     */
    public function test_a_refund_that_fails_keeps_the_plan_so_the_run_can_be_repeated(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world();
        $buyers = [];
        foreach ([7001, 7002] as $i => $tid) {
            $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $tid, 'first_name' => 'B']);
            $buyers[] = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
                'type' => 'new', 'status' => 'paid', 'amount' => 50000, 'currency' => 'IRT',
                'tracking_number' => 'TRK-'.$i, 'meta' => [],
            ]);
        }
        $failing = $buyers[1];
        $this->app->instance(RefundService::class, new class($failing->id) extends RefundService
        {
            public function __construct(private int $failId) {}

            public function refund(Order $order, bool $deleteService, ?int $actorTelegramId = null, ?int $amount = null, ?RefundRequest $request = null): ?array
            {
                if ($order->id === $this->failId) {
                    throw new RuntimeException('gateway down');
                }

                return parent::refund($order, $deleteService, $actorTelegramId, $amount, $request);
            }
        });

        $this->tap($tenant, "plandelrefund:{$plan->id}");

        $this->assertSame('refunded', $buyers[0]->fresh()->status, 'the first buyer was paid');
        $this->assertNotNull(Plan::find($plan->id), 'the plan survives a failed refund');
        $this->assertSame($plan->id, (int) $failing->fresh()->plan_id, 'and the unpaid order still points at it');

        // The repeat, once the fault is gone, finishes the job and only then deletes the plan.
        $this->app->forgetInstance(RefundService::class);
        $this->tap($tenant, "plandelrefund:{$plan->id}");

        $this->assertSame('refunded', $failing->fresh()->status);
        $this->assertNull(Plan::find($plan->id));
    }

    /**
     * Deleting a category deletes its plans — through the database's cascade, which fires no model
     * events. So none of what Plan's `deleting` hook does for a single delete happened: a discount
     * code fenced to one of those plans stayed «🟢 فعال», a product's UNSOLD stock stayed behind with
     * its plan_id nulled (credentials nobody can sell or see), and nothing wrote down that the
     * products were deleted at all.
     */
    public function test_deleting_a_category_retires_what_its_plans_leave_behind(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'category' => $category] = $this->world();
        $plan->update(['is_manual' => true]);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'unsold-secret']);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'ONLYTHIS', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'plan_id' => $plan->id,
        ]);

        $this->tap($tenant, "catdel:{$category->id}");

        $this->assertNull(Category::find($category->id));
        $this->assertNull(Plan::find($plan->id));
        $this->assertSame(0, ManualConfig::where('config', 'unsold-secret')->count(), 'the unsold stock went with its product');
        $this->assertFalse((bool) $code->fresh()->is_active, 'the code fenced to it was switched off');
        $this->assertTrue(AuditLog::where('action', 'plan.deleted')->where('actor_id', self::ADMIN)->exists());
    }

    /**
     * «📋 کپی این دسته» copied every plan column and left the info blocks behind — the plan's and the
     * category's own. The single-plan copy was fixed for exactly this («the FAQ the seller wrote for it
     * silently did not» come across); the category copy, which copies the same plans, was not.
     */
    public function test_copying_a_category_carries_its_info_blocks_and_its_plans(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'category' => $category] = $this->world();
        InfoBlock::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'type' => 'faq', 'title' => 'سؤال پلن', 'body' => 'جواب', 'sort_order' => 1]);
        InfoBlock::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'type' => 'tip', 'title' => 'نکتهٔ دسته', 'body' => 'متن', 'sort_order' => 1]);

        $this->tap($tenant, "catclone:{$category->id}");

        $copy = Category::where('id', '!=', $category->id)->firstOrFail();
        $planCopy = Plan::where('category_id', $copy->id)->firstOrFail();
        $this->assertSame(['نکتهٔ دسته'], $copy->infoBlocks()->pluck('title')->all());
        $this->assertSame(['سؤال پلن'], $planCopy->infoBlocks()->pluck('title')->all());
        // The originals are untouched.
        $this->assertSame(1, $category->infoBlocks()->count());
        $this->assertSame(1, $plan->infoBlocks()->count());
    }

        }
