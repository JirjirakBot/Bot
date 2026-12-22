<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\TextRouter;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Large;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * Every armed step in TextRouter::STEPS, walked as the person who should NOT be able to answer it,
 * and every one of them cancelled.
 *
 * `awaiting` lives in a customer's meta for up to half an hour and outlives the role that armed it: an
 * admin removed mid-wizard, a value hand-edited, a step from a screen since deleted. So two promises
 * have to hold for every step, not just the ones somebody remembered to test:
 *
 *  · a non-admin's text into an admin step changes nothing — no shop setting, no row — and throws
 *    nothing (a throw is a webhook that never answers);
 *  · «❌ لغو» on any step, by an admin or a customer, answers — a screen, or an alert saying why
 *    not — and disarms the step.
 *
 * The anti-spam limit is cleared between updates: twenty taps in ten seconds is a flood, and a
 * dropped update would make every later step pass without having been asked anything.
 */
#[Large]
class WizardStepSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    /** Steps a customer arms for themselves, and the rows answering them is supposed to write. */
    private const CUSTOMER_WRITES = [
        'support' => ['tickets', 'ticket_messages'],
        'reportproblem' => ['tickets', 'ticket_messages'],
        'utreply' => ['ticket_messages'],
    ];

    /** Tables every update touches whatever it is (users, the queue, the cache, the audit trail). */
    private const BOOKKEEPING = ['migrations', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'audit_logs', 'bot_users', 'sqlite_sequence', 'job_batches', 'sessions'];

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'steps', 'name' => 'Steps', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TSTEPS', 'bot_username' => 'stepsbot',
            'branding' => ['name' => 'Steps', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** @return list<string> */
    private function steps(): array
    {
        return array_keys((new ReflectionClass(TextRouter::class))->getConstant('STEPS'));
    }

    public function test_a_customers_text_into_any_admin_step_changes_nothing_and_throws_nothing(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        $tables = collect(DB::select("select name from sqlite_master where type = 'table'"))->pluck('name')
            ->reject(fn (string $t) => in_array($t, self::BOOKKEEPING, true))->values()->all();
        $counts = fn (): array => array_combine($tables, array_map(fn (string $t) => DB::table($t)->count(), $tables));

        $problems = [];
        foreach ($this->steps() as $step) {
            foreach ([$step, "{$step}:1"] as $awaiting) {
                $customer->forceFill(['meta' => ['awaiting' => $awaiting]])->save();
                $branding = json_encode($tenant->fresh()->branding);
                $before = $counts();

                try {
                    $this->update($tenant, self::CUSTOMER, ['message' => [
                        'message_id' => 3, 'date' => 1000, 'text' => '123',
                        'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                        'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                    ]]);
                } catch (Throwable $e) {
                    $problems[] = "[{$awaiting}] threw ".$e::class.': '.mb_substr($e->getMessage(), 0, 120);

                    continue;
                }

                if (json_encode($tenant->fresh()->branding) !== $branding) {
                    $problems[] = "[{$awaiting}] changed the shop's settings";
                }
                foreach ($counts() as $table => $n) {
                    if ($n !== $before[$table] && ! in_array($table, self::CUSTOMER_WRITES[$step] ?? [], true)) {
                        $problems[] = "[{$awaiting}] wrote to {$table}";
                    }
                }
            }
        }

        $this->assertSame([], $problems);
    }

    public function test_cancel_on_any_step_answers_and_disarms_it_for_admin_and_customer_alike(): void
    {
        $tenant = $this->shop();

        $problems = [];
        foreach ($this->steps() as $step) {
            foreach ([$step, "{$step}:1"] as $awaiting) {
                foreach ([self::ADMIN, self::CUSTOMER] as $who) {
                    $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $who)->firstOrFail();
                    $user->forceFill(['meta' => ['awaiting' => $awaiting]])->save();

                    try {
                        $sent = $this->update($tenant, $who, ['callback_query' => [
                            'id' => '1', 'chat_instance' => '1', 'data' => 'cancel',
                            'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'C'],
                            'message' => [
                                'message_id' => 77, 'date' => 1000, 'text' => 'prompt',
                                'chat' => ['id' => $who, 'type' => 'private'],
                                'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'C'],
                            ],
                        ]]);
                    } catch (Throwable $e) {
                        $problems[] = "{$who} [{$awaiting}] threw ".$e::class.': '.mb_substr($e->getMessage(), 0, 120);

                        continue;
                    }

                    if (! array_intersect($sent, ['editMessageText', 'sendMessage', 'editMessageCaption', 'alert'])) {
                        $problems[] = "{$who} [{$awaiting}] answered nothing (".implode(', ', $sent).')';
                    }
                    if (($user->fresh()->meta['awaiting'] ?? null) !== null) {
                        $problems[] = "{$who} [{$awaiting}] is still armed";
                    }
                }
            }
        }

        $this->assertSame([], $problems);
    }

    /** @return list<string> the Bot API methods the update called */
    private function update(Tenant $tenant, int $from, array $payload): array
    {
        Cache::flush();   // the flood limit, see the class note

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));

        $methods = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $method = basename($r['request']->getUri()->getPath());
                $body = TelegramRequests::decode($r['request']) ?: [];
                // An alert is an answer too («this section is not yours», «that item is gone»).
                $methods[] = $method === 'answerCallbackQuery' && trim((string) ($body['text'] ?? '')) !== '' ? 'alert' : $method;
            }
        }

        return $methods;
    }
}
