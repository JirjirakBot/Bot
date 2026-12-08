<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Jobs\BulkServiceGiftJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎊 افزایش گروهی حجم و زمان» — the owner's way to add gigabytes AND days to many services at once.
 *
 * BulkServiceGiftTest pins the job. This one walks the wizard through the real handlers the way the
 * owner does — from the growth hub, by all panels or by one, volume or time, each step cancelable —
 * and pins that the button says what it does.
 */
class BulkGiftFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9001;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'bgf', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:BGF', 'bot_username' => 'bgfbot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function feed(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $update, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= urldecode(TelegramRequests::raw($call['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->feed($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->feed($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    public function test_the_button_says_it_raises_volume_and_time_and_is_on_the_growth_hub(): void
    {
        $row = collect(AdminMap::ITEMS['admin:growth'])->firstWhere('cb', 'admin:bulkgift');

        $this->assertNotNull($row, 'reachable from the redesigned admin menu');
        $this->assertStringContainsString('حجم', $row['label']);
        $this->assertStringContainsString('زمان', $row['label']);
        $this->assertStringContainsString('افزایش', $row['label']);
        $this->assertStringContainsString('admin:bulkgift', $this->tap($this->shop(), 'admin:growth'));
    }

    public function test_the_old_names_still_find_it_in_the_search(): void
    {
        foreach (['هدیه گروهی', 'افزایش حجم', 'افزایش زمان', 'گیگ اضافه', 'جبران'] as $word) {
            $found = AdminMap::search($word, fn () => true);
            $this->assertContains('admin:bulkgift', array_column($found, 'cb'), "«{$word}» finds it");
        }
    }

    public function test_the_first_screen_explains_both_and_offers_all_panels_and_each_panel(): void
    {
        $shop = $this->shop();
        $panel = Panel::create(['tenant_id' => $shop->id, 'type' => '3x-ui', 'name' => 'Alpha', 'base_url' => 'http://a.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);

        $body = $this->tap($shop, 'admin:bulkgift');

        $this->assertStringContainsString('حجم', $body);
        $this->assertStringContainsString('زمان', $body);
        $this->assertStringContainsString('bgscope:all', $body);
        $this->assertStringContainsString("bgscope:{$panel->id}", $body);
    }

    public function test_adding_days_to_every_service_runs_end_to_end(): void
    {
        Queue::fake();
        $shop = $this->shop();

        $this->tap($shop, 'bgscope:all');
        $kinds = $this->tap($shop, 'bgkind:days');
        $this->assertStringContainsString('چند روز', $kinds);
        $confirm = $this->type($shop, '7');
        $this->assertStringContainsString('bgrun', $confirm);
        $this->assertStringContainsString('7 روز', $confirm);
        $this->tap($shop, 'bgrun');

        Queue::assertPushed(BulkServiceGiftJob::class, fn (BulkServiceGiftJob $j) => $j->scope === 'all' && $j->kind === 'days' && $j->amount === 7);
        $this->assertSame(1, AuditLog::where('action', 'service.bulk_gift')->count());
    }

    public function test_adding_gigabytes_to_one_panels_services_runs_end_to_end(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $panel = Panel::create(['tenant_id' => $shop->id, 'type' => '3x-ui', 'name' => 'Alpha', 'base_url' => 'http://a.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);

        $this->tap($shop, "bgscope:{$panel->id}");
        $this->assertStringContainsString('چند گیگ', $this->tap($shop, 'bgkind:gb'));
        $this->type($shop, '5');
        $this->tap($shop, 'bgrun');

        Queue::assertPushed(BulkServiceGiftJob::class, fn (BulkServiceGiftJob $j) => $j->scope === (string) $panel->id && $j->kind === 'gb' && $j->amount === 5);
    }

    public function test_every_step_can_be_cancelled_and_a_second_tap_on_run_queues_nothing(): void
    {
        Queue::fake();
        $shop = $this->shop();

        $this->tap($shop, 'bgscope:all');
        $this->assertStringContainsString('"callback_data":"cancel"', $this->tap($shop, 'bgkind:gb'), 'the amount prompt has its cancel');
        $this->type($shop, '5');
        $this->tap($shop, 'bgrun');
        $this->tap($shop, 'bgrun');   // a double tap

        Queue::assertPushed(BulkServiceGiftJob::class, 1);
    }
}
