<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Every entry of routes/console.php must name a command that exists, and must survive an empty
 * install (no tenant, no panel, no user) — the scheduler runs them all from the first minute.
 */
class ScheduledCommandsSmokeTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string,string}> [name, full command line] */
    private function scheduled(): array
    {
        $out = [];
        foreach (app(Schedule::class)->events() as $event) {
            /** @var ScheduleEvent $event */
            $line = trim(preg_replace('/^.*artisan[\'"]?\s+/', '', (string) $event->command));
            if ($line === '') {
                continue;
            }
            $out[] = [explode(' ', $line)[0], $line];
        }

        return $out;
    }

    public function test_every_scheduled_command_exists(): void
    {
        $known = array_keys(Artisan::all());
        $this->assertNotEmpty($this->scheduled());
        foreach ($this->scheduled() as [$name]) {
            $this->assertContains($name, $known, "{$name} is scheduled but not registered");
        }
    }

    public function test_every_scheduled_command_runs_on_an_empty_database(): void
    {
        $this->runAll();
    }

    public function test_every_scheduled_command_runs_with_active_and_suspended_shops_holding_services(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        foreach (['active', 'suspended'] as $i => $status) {
            $t = Tenant::create([
                'slug' => 'sm'.$i, 'name' => 'Shop', 'type' => 'seller', 'status' => $status,
                'currency' => 'IRT', 'bot_token' => "1:SM{$i}", 'bot_username' => "smbot{$i}",
                'branding' => ['name' => 'Shop', 'admin_ids' => [7001]],
            ]);
            $panel = Panel::create([
                'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p'.$i.'.test',
                'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            ]);
            $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 4200 + $i, 'first_name' => 'C']);
            $o = Order::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'plan_id' => null, 'type' => 'new',
                'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => []]);
            foreach ([now()->addDay(), now()->subDays(2)] as $k => $exp) {
                Account::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'panel_id' => $panel->id,
                    'order_id' => $o->id, 'external_id' => "a{$i}{$k}", 'status' => 'active',
                    'expires_at' => $exp, 'data_limit_gb' => 10, 'meta' => []]);
            }
        }
        try {
            $this->runAll();
        } finally {
            BotFactory::fakeUsing(null);
        }
    }

    private function runAll(): void
    {
        foreach ($this->scheduled() as [$name, $line]) {
            if (in_array($name, ['bot:backup', 'bot:backup-panels', 'horizon:snapshot', 'queue:prune-failed'], true)) {
                continue; // touch disk / redis, covered elsewhere
            }
            $args = trim(substr($line, strlen($name)));
            $input = ['command' => $name];
            if ($args !== '') {
                foreach (preg_split('/\s+/', $args) as $a) {
                    $input[$a] = true;
                }
            }
            try {
                $code = Artisan::call($name, array_slice($input, 1));
            } catch (\Throwable $e) {
                $this->fail("{$name} crashed on an empty DB: ".$e::class.': '.$e->getMessage());
            }
            $this->assertSame(0, $code, "{$name} exited {$code}: ".Artisan::output());
        }
    }
}
