<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\ResellerSelfScreen;
use App\Filament\Resources\Plans\Schemas\PlanForm;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * v1.28 → v1.29: what the upgrade itself does to data already on a server.
 */
class DeployUpgradeSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const RESELLER = 777;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── migrations against legacy rows ─────────────────────────────────────

    // ── Filament plan forms over plans the bot wrote ───────────────────────

    /**
     * The bot stores volumes to a thousandth (0.125 GB). A browser refuses to submit a number input
     * whose value is off its step, so a coarser step made every later edit of such a plan — its
     * price, its name — impossible to save from the panel.
     */
    public function test_both_plan_forms_accept_the_volumes_the_bot_stores(): void
    {
        foreach ([PlanForm::class, \App\Filament\Store\Resources\Plans\Schemas\PlanForm::class] as $form) {
            $field = $this->findField($form::configure(\Filament\Schemas\Schema::make())->getComponents(withHidden: true), 'data_limit_gb');
            $this->assertNotNull($field, $form);

            // `numeric()` sets «any»; a numeric step chained after it would replace that.
            $step = $field->getStep();
            if ($step !== 'any') {
                $this->assertGreaterThan(0, (float) $step, $form);
                $this->assertEqualsWithDelta(0.0, fmod(round(0.125 / (float) $step, 6), 1.0), 1e-9, "{$form}: 0.125 GB must sit on the step");
            }
            $this->assertTrue($field->isNumeric(), $form);
        }
    }

    private function findField(array $components, string $name): ?TextInput
    {
        foreach ($components as $c) {
            if ($c instanceof TextInput && $c->getName() === $name) {
                return $c;
            }
            if (method_exists($c, 'getDefaultChildComponents')) {
                $found = $this->findField($c->getDefaultChildComponents(), $name);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser} */
    private function world(): array
    {
        $parent = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'locale' => 'fa',
            'bot_token' => 'parent-token', 'bot_username' => 'acme_bot', 'status' => 'active',
            'webhook_secret' => 'parent-secret', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara', 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 100000, 'max_bots' => 3,
        ]);

        return compact('parent', 'reseller', 'user');
    }

    private function addBot(Tenant $parent, BotUser $user, string $token, string $username): Tenant
    {
        $bot = Nutgram::fake();
        $bot->willReceive(['id' => crc32($username), 'is_bot' => true, 'first_name' => 'Child', 'username' => $username]);
        BotFactory::fakeUsing(fn () => $bot);
        try {
            $this->onScreen(ResellerSelfScreen::class, 'saveNewBot', $bot, $parent, $user->fresh(), $token);
        } finally {
            BotFactory::fakeUsing(null);
        }

        return Tenant::where('bot_username', $username)->orderByDesc('id')->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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
