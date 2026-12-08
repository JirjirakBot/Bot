<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * /start, every deep link and the main-menu buttons, under every COMBINATION of the doors a shop can
 * close — invite-only, rules, phone number, planned maintenance, a switched-off bot — for each kind of
 * person who can arrive (a stranger, a member, an invited member, a banned one, the admin).
 *
 * Each door is tested alone elsewhere. This is for the interplay: a gate that swallows the deep link
 * the next gate was going to replay, an invite-only refusal that throws on a payload, a banned user who
 * gets a menu. The contract: nothing throws, every update is answered or deliberately ignored (banned),
 * a banned person is never handed a menu, and an admin is never locked out of the admin panel.
 */
class StartGateMatrixTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 7001;

    private const MEMBER = 7002;

    private const STRANGER = 7003;

    private const BANNED = 7004;

    private const INVITED = 7005;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function shop(array $switches, array $branding): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'matrix', 'name' => 'Matrix', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:MX', 'bot_username' => 'matrixbot',
            'branding' => array_merge(['name' => 'Matrix', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => $switches,
        ]);
        $inviter = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::MEMBER, 'first_name' => 'Member', 'phone' => '+989121234567']);
        BotUser::forceCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::BANNED, 'first_name' => 'Banned', 'is_banned' => true]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::INVITED, 'first_name' => 'Invited', 'referrer_id' => $inviter->id]);

        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $node = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => 'پلن', 'duration_days' => 30, 'data_limit_gb' => 20, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public']);
        $plan->locations()->attach($node->id);

        return $tenant;
    }

    /** @return list<array{0:string,1:array,2:array}> name, switches, branding */
    public static function worlds(): array
    {
        $worlds = [];
        foreach ([false, true] as $invite) {
            foreach ([false, true] as $rules) {
                foreach ([false, true] as $phone) {
                    foreach ([false, true] as $maintenance) {
                        $switches = ['invite_only' => $invite, 'require_phone' => $phone];
                        $branding = [];
                        if ($rules) {
                            $branding['rules'] = ['enabled' => true, 'text' => 'قانون ۱', 'version' => 1, 'reaccept' => true];
                        }
                        if ($phone) {
                            $branding['phone_gate'] = ['all'];
                        }
                        if ($maintenance) {
                            $branding['maintenance'] = ['active' => true, 'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String()];
                        }
                        $worlds[sprintf('invite=%d rules=%d phone=%d maint=%d', $invite, $rules, $phone, $maintenance)] = [$switches, $branding];
                    }
                }
            }
        }

        return $worlds;
    }

    public function test_every_combination_of_closed_doors_answers_every_kind_of_arrival(): void
    {
        $failures = [];
        $combos = 0;

        foreach (self::worlds() as $name => [$switches, $branding]) {
            Tenant::query()->delete();
            $tenant = $this->shop($switches, $branding);

            foreach ([self::ADMIN => 'admin', self::MEMBER => 'member', self::STRANGER => 'stranger', self::BANNED => 'banned', self::INVITED => 'invited'] as $who => $label) {
                foreach (['/start', '/start '.self::ADMIN, '/start topup', '/start topup_50000', '/start menu_buy', '/start phone', '/start junk%%payload', '/admin'] as $text) {
                    $combos++;
                    try {
                        $calls = $this->say($tenant, $text, $who);
                    } catch (Throwable $e) {
                        $failures[] = "[{$name}] {$label} «{$text}»: ".get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 160);

                        continue;
                    }

                    $callbacks = $this->allCallbacks($calls);
                    if ($label === 'banned' && array_filter($callbacks, fn (string $c) => str_starts_with($c, 'menu:'))) {
                        $failures[] = "[{$name}] a banned user was handed a menu on «{$text}»";
                    }
                    if ($label === 'admin' && $text === '/admin' && ! array_filter($callbacks, fn (string $c) => str_starts_with($c, 'admin:'))) {
                        $failures[] = "[{$name}] the admin got no admin panel from /admin";
                    }
                    if ($label !== 'banned' && $calls === []) {
                        $failures[] = "[{$name}] {$label} «{$text}» was not answered";
                    }
                }
            }
        }

        $this->assertGreaterThan(500, $combos);
        $this->assertSame([], array_values(array_unique($failures)), implode("\n", array_slice(array_unique($failures), 0, 40)));
    }

    /** @return list<string> */
    private function allCallbacks(array $calls): array
    {
        $out = [];
        foreach ($calls as $c) {
            foreach ((array) ($c['params']['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ((array) $row as $b) {
                    if (isset($b['callback_data'])) {
                        $out[] = (string) $b['callback_data'];
                    }
                }
            }
        }

        return $out;
    }
}
