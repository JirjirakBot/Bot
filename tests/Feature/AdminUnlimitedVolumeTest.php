<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «حجم نمیشه تغییر داد ولی زمانش میشه» — a seller, about an unlimited service.
 *
 * Both screens looked the same and only one worked. «📅 تغییر زمان» starts from a real date, so a
 * delta against it always means something; «📊 تغییر حجم» is a delta too, and a delta against
 * «نامحدود» is not a number — so it refused the service outright with «نامحدود است یا پنلی پشتش
 * نیست», a sentence that names two causes and leaves the operator to guess which.
 *
 * What they wanted was not to move a ceiling but to GIVE one: put a cap on a service that was sold
 * without one. That operation did not exist in either direction — a capped service could not be
 * opened up either.
 */
class AdminUnlimitedVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 3300;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{0:Tenant,1:Account} */
    private function world(?float $capGb): array
    {
        $tenant = Tenant::create([
            'slug' => 'uv'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:UV', 'bot_username' => 'uvbot',
            'branding' => ['name' => 'S', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 3301, 'first_name' => 'Ali']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'svc-1', 'status' => 'active',
            'data_limit_gb' => $capGb, 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(20),
        ]);

        return [$tenant, $account];
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::OWNER, 'type' => 'private'],
                'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::OWNER, 'type' => 'private'],
            'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $h) {
            $req = $h['request'] ?? null;
            if (! $req) {
                continue;
            }
            $out .= TelegramRequests::raw($req)."\n";
        }

        return $out;
    }

    // ── the report ──────────────────────────────────────────────────────

    /** The screen used to refuse outright; it now offers the one operation that makes sense. */
    public function test_the_volume_screen_opens_on_an_unlimited_service(): void
    {
        [$tenant, $account] = $this->world(null);

        $body = $this->tap($tenant, "asvcvol:{$account->id}");

        $this->assertStringContainsString('تعیین حجم دقیق', $body);
        $this->assertStringNotContainsString('سقفی برای کم و زیاد کردن ندارد', $body);
        // A delta against «unlimited» is still not a number, so the ± rows stay away.
        $this->assertStringNotContainsString("asvcvolset:{$account->id}:add", $body);
    }

    public function test_an_unlimited_service_can_be_given_a_cap(): void
    {
        [$tenant, $account] = $this->world(null);

        $this->tap($tenant, "asvcvolask:{$account->id}:set");
        $this->type($tenant, '150');

        $this->assertSame(150.0, (float) $account->fresh()->data_limit_gb);
    }

    /** …and the same sentence in the other direction, which was also impossible. */
    public function test_a_capped_service_can_be_made_unlimited(): void
    {
        [$tenant, $account] = $this->world(100);

        $body = $this->tap($tenant, "asvcvolset:{$account->id}:set:0");

        $this->assertNull($account->fresh()->data_limit_gb);
        $this->assertStringNotContainsString('مقدار نامعتبر', $body);
    }

    /** On «تعیین حجم» a zero is an ANSWER, not a typo — and only there. */
    public function test_zero_is_an_answer_when_setting_and_a_typo_when_adding(): void
    {
        [$tenant, $account] = $this->world(100);

        $this->tap($tenant, "asvcvolask:{$account->id}:set");
        $this->type($tenant, '0');
        $this->assertNull($account->fresh()->data_limit_gb, 'zero means unlimited here');

        [$tenant2, $account2] = $this->world(100);
        $this->tap($tenant2, "asvcvolask:{$account2->id}:add");
        $body = $this->type($tenant2, '0');
        $this->assertStringContainsString('عدد معتبر نیست', $body);
        $this->assertSame(100.0, (float) $account2->fresh()->data_limit_gb);
    }

    /** The ± path still works, and still refuses an unlimited service — with a reason that helps. */
    public function test_adding_volume_to_a_capped_service_is_unchanged(): void
    {
        [$tenant, $account] = $this->world(100);

        $this->tap($tenant, "asvcvolset:{$account->id}:add:50");

        $this->assertSame(150.0, (float) $account->fresh()->data_limit_gb);
    }

    /**
     * The typed path used to report nothing at all: applyVolume answered a callback query that a
     * text message does not have, and the caller printed a sentence naming two possible causes.
     */
    public function test_a_refusal_on_the_typed_path_names_the_way_forward(): void
    {
        [$tenant, $account] = $this->world(null);
        // Armed on «add» against an unlimited service — reachable from an older keyboard.
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first()
            ->update(['meta' => ['awaiting' => "asvcvol:add:{$account->id}"]]);

        $body = $this->type($tenant, '50');

        $this->assertStringContainsString('تعیین حجم دقیق', $body, 'the operator is pointed at the operation that works');
        $this->assertStringNotContainsString('پنلی پشتش نیست', $body, 'that is a different problem');
    }
}
