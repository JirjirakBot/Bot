<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A suspended shop must not have its customers messaged, and must not cost a sweep its budget.
 *
 * ── The trap, stated once ───────────────────────────────────────────────────────────────────
 *
 * `tenants.status` going to `suspended` changes nothing about the rows underneath it. An account
 * stays `active`, a customer stays un-banned, an order stays `paid`. So a sweep that filters on the
 * ROW's own status reads as though it were filtering the shop, and is not: it selects a dead shop's
 * rows, spends its `--limit` on them, and then tries to send through a bot token the owner revoked
 * on the way out. Half-hourly, forever, and invisible — the failures are 401s in a log.
 *
 * Worse than the waste: if the token still works, a shop that has stopped paying goes on marketing
 * to its customers in its own name.
 *
 * ── Why this file scans source rather than testing each command ─────────────────────────────
 *
 * Two of the sweeps once had the bug while eleven others did not, and
 * nothing said which was which. The rule is not «this command is correct», it is «every sweep that
 * reaches a customer is scoped», and a rule that has to be remembered at each new command is one
 * that will be forgotten at one of them. So the scan is the test, and a new sweep either scopes
 * itself or names itself here with a reason.
 */
class SweepTenantScopeTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /**
     * Sweeps that walk tenant-owned rows and legitimately see every shop.
     *
     * Meant to stay short. It used to excuse PurgeCommand («retention must cover shops
     * that have stopped trading») and SendOpsAlertsCommand («alerts the server operator about
     * tenants, including dead ones») — both stale: Purge narrows to SweepScope::tenantIds() and
     * OpsAlerts walks `Tenant::where('status', 'active')` to alert each SHOP's admins. An exemption
     * whose reason is no longer true hides the next regression in that file.
     *
     * @var array<string,string>
     */
    private const EXEMPT = [
        // Not a sweep: an operator names ONE panel and gets a read-only report on the terminal. It
        // messages nobody, and a suspended shop's ghosts are as worth seeing as a trading one's.
        'PanelOrphansCommand' => 'read-only operator report on one named panel',
        'FormSecretsAuditCommand' => 'read-only operator count of stored password-like answers; messages nobody, calls no panel, and a suspended shop\'s stored answers are exactly as much in scope',
    ];

    /**
     * Jobs that need not re-ask whether the shop is trading — each checked by hand, with the reason.
     *
     * Everything else in app/Jobs must ask in handle(): work queued before a suspension runs after
     * it, so a check at dispatch time (the command, the screen) is not enough.
     *
     * @var array<string,string>
     */
    private const EXEMPT_JOBS = [
        // Admin-started and one-off: dispatched from a working webhook seconds ago, by an admin who
        // is waiting on the answer. Nothing re-queues them on a schedule.
        'BulkServiceGiftJob' => 'admin-started one-off gift run (BulkGiftScreen)',
        'ShopImportJob' => 'admin-started migration import (MigrationScreen)',
        'TestPanelNodeJob' => 'admin tapped «test location»; reports only to that admin',
        'DeleteWgPanelWebhookJob' => 'the panel row is already deleted; it only removes the webhook the bot left on the shop\'s own WGPanel and messages nobody',
        // Speaks for a bot BECAUSE its parent shop is down; it re-asks exactly that (UpstreamOutage::downAncestor)
        // and sends nothing once the parent is back.
        'SendUpstreamOutageNoticeJob' => 'tells the customers and owners of a bot whose parent shop is suspended why it is down',
        // Money already taken: the customer paid for this, so it is delivered (or falls to the
        // queue for a refund) whatever became of the shop since. Stopping it strands their money.
        'ProvisionAccountJob' => 'delivers a service the customer already paid for',
        // The wheel's prize is the customer's before the reel starts (one transaction in LotteryScreen);
        // this only shows it, seconds after their own tap. Not showing it hides a win, not a payout.
        'LotterySpinRevealJob' => 'shows a prize already granted, seconds after the customer tapped',
        'DeliverReceiptForReviewJob' => 'a customer payment in flight: the receipt must reach whoever decides it',
        // Neither messages a customer nor touches a panel.
        'ResellerWebhookJob' => "HTTP call to the reseller's own endpoint about an order already taken",
    ];

        /**
     * The same rule for queued work, asked where it runs.
     *
     * The command that dispatches a job may well have filtered to trading shops — but a job queued
     * before the suspension still runs after it, so the question has to be asked again in handle().
     * SendExpiryRemindersJob, BroadcastMessageJob, ChannelPostJob and SyncPanelNodesJob each went on
     * sending (or calling panels) for a suspended shop that way.
     *
     * Every job is in scope unless it names itself in EXEMPT_JOBS with a reason; the check has to
     * be IN handle() (not merely somewhere in the file, where a failed() handler would satisfy it).
     */
    public function test_every_job_re_asks_whether_the_shop_is_trading(): void
    {
        $unscoped = [];

        foreach (glob(base_path('app/Jobs/*.php')) as $file) {
            $name = basename($file, '.php');
            if (isset(self::EXEMPT_JOBS[$name])) {
                continue;
            }

            $body = self::methodBody((string) file_get_contents($file), 'handle');
            $asks = $body !== null && preg_match(
                "/isOperational\\(|forActiveTenant|whereHas\\(\\s*'tenant'|tenant\\??->(?:status\\s*[!=]==\\s*'active'|isActive\\(\\))/",
                $body,
            ) === 1;

            if (! $asks) {
                $unscoped[] = $name;
            }
        }

        sort($unscoped);
        $this->assertSame([], $unscoped,
            'These jobs never re-ask, in handle(), whether the shop is still trading — work queued before a '
            .'suspension will message its customers or call its panels after it. Check '
            ."Tenant::isOperational() in handle(), or add the job to EXEMPT_JOBS with the reason:\n  "
            .implode("\n  ", $unscoped));
    }

    /** Every exemption must still name a job that exists — a stale entry is a hole, not a record. */
    /**
     * `Tenant::where('status', 'active')` is the tenant's OWN status. A reseller bot under a
     * suspended seller still reads active, so a loop over active tenants that messages customers
     * must also ask isOperational() — unless it only ever visits sellers.
     */
    public function test_every_loop_over_active_tenants_also_asks_about_the_parent(): void
    {
        $missing = [];
        foreach (glob(app_path('Console/Commands/*.php')) as $file) {
            $src = (string) file_get_contents($file);
            if (! str_contains($src, "Tenant::where('status', 'active')")) {
                continue;
            }
            if (preg_match("/Tenant::where\\('type', 'seller'\\)/", $src) === 1 || str_contains($src, 'isOperational()')) {
                continue;
            }
            $missing[] = basename($file);
        }

        $this->assertSame([], $missing, 'these loop over active tenants without asking whether the parent seller is operational');
    }

    public function test_every_exemption_names_a_real_file(): void
    {
        foreach (array_keys(self::EXEMPT_JOBS) as $job) {
            $this->assertFileExists(base_path("app/Jobs/{$job}.php"));
        }
        foreach (array_keys(self::EXEMPT) as $command) {
            $this->assertFileExists(base_path("app/Console/Commands/{$command}.php"));
        }
    }

    /** The body of `function $method(` in PHP source, brace-matched; null when there is none. */
    private static function methodBody(string $source, string $method): ?string
    {
        if (! preg_match('/function\s+'.preg_quote($method, '/').'\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $open = strpos($source, '{', $m[0][1]);
        if ($open === false) {
            return null;
        }
        for ($depth = 0, $i = $open, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return substr($source, $open, $i - $open + 1);
            }
        }

        return null;
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function shop(string $slug, string $status): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => $slug, 'type' => 'seller', 'status' => $status,
            'currency' => 'IRT', 'bot_token' => "9:{$slug}", 'bot_username' => $slug.'bot',
            'branding' => ['name' => $slug],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => crc32($slug) % 100000, 'first_name' => 'C']);

        return $tenant;
    }

    /** A customer whose service lapsed a week ago — the shape both sweeps select. */
    private function lapsed(Tenant $tenant): void
    {
        $user = BotUser::where('tenant_id', $tenant->id)->firstOrFail();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create([
            'tenant_id' => $tenant->id, 'name' => 'سرویس', 'is_visible' => true,
        ]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30G', 'duration_days' => 30,
            'data_limit_gb' => 30, 'price_retail' => 100_000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100_000, 'currency' => 'IRT',
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => $tenant->slug.'_1', 'status' => 'expired',
            'expires_at' => now()->subDays(7),
        ]);
    }

    private function messagesTo(Tenant $tenant): int
    {
        $chatId = (int) BotUser::where('tenant_id', $tenant->id)->value('telegram_id');
        $sent = 0;

        foreach ($this->fakeBot->getRequestHistory() as $call) {
            if (! isset($call['request']) || ! str_contains((string) $call['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($call['request']) ?? [];
            if ((int) ($body['chat_id'] ?? 0) === $chatId) {
                $sent++;
            }
        }

        return $sent;
    }
}
