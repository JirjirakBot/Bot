<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Admin toggles must actually toggle.
 *
 * `adminToggle` flips a switch only if its key is on an allowlist, so a key that is missing there
 * renders a completely normal-looking 🟢/🔴 button that does nothing at all when tapped — no
 * error, no alert, the screen just redraws in the same state. «ارتقای خودکار سطح مشتری»
 * (loyalty_tiers) shipped exactly like that and could never be switched on.
 *
 * These are source-level guards in the spirit of BotUiIntegrityTest: they cost nothing and they
 * make an entire class of silently-dead UI impossible to reintroduce.
 */
class SwitchIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> every key rendered as a switch button anywhere in the bot layer */
    private function renderedSwitchKeys(): array
    {
        $keys = [];
        foreach ($this->botSourceFiles() as $file) {
            // Two spellings, one meaning: the legacy `self::switchButton($tenant, 'k')` on the
            // handler layer and `Switches::button($context->tenant, 'k')` in a migrated screen. A
            // regex that knew only the first would have quietly reported every migrated toggle as
            // never rendered — which is exactly what it did the first time a domain moved.
            $source = (string) file_get_contents($file);
            preg_match_all("/(?:switchButton|Switches::button)\(\\\$[\w>-]+(?:->\w+)?,\s*'([a-z_]+)'/", $source, $m);
            $keys = array_merge($keys, $m[1]);

            // The payments hub draws its rails through a local `$rail('key', 'label')` closure —
            // one row per rail, each carrying that rail's toggle. The scanner could not see it, so
            // every rail had to be named in the exemption list below, and adding a rail meant
            // remembering to edit a test that would otherwise fail for the one reason it should not:
            // a switch that IS rendered. Reading the closure removes both the list and the trap.
            preg_match_all("/\\\$rail\\('([a-z_]+)'/", $source, $r);
            $keys = array_merge($keys, $r[1]);
            // …and through SettingsScreen::RAIL_GROUPS, the one list both rails pages draw their buttons from.
            if (preg_match('/const RAIL_GROUPS = \[(.*?)\n    \];/s', $source, $groups) === 1) {
                preg_match_all("/'(payment_[a-z]+)'/", $groups[1], $g);
                $keys = array_merge($keys, $g[1]);
            }

            // A key named by a CONSTANT instead of typed as a string. «درخواست بازگشت وجه توسط
            // مشتری» is drawn from `RefundRequests::SWITCH`, and both patterns above see only a
            // quoted literal — so the one guard whose whole job is «a rendered switch must be
            // flippable» read that screen as rendering nothing, and the feature shipped with a
            // button that could never turn it on: «دکمه نمایش داده میشه ها، فعال نمیشه». Naming a
            // key once and referring to it is the better habit of the two, so the scanner has to
            // follow it — otherwise this guard is weakest exactly where the code is strongest.
            preg_match_all(
                "/(?:switchButton|Switches::button)\(\\\$[\w>-]+(?:->\w+)?,\s*([A-Za-z_][\w]*)::([A-Z][A-Z0-9_]*)/",
                $source,
                $c,
                PREG_SET_ORDER,
            );
            foreach ($c as $match) {
                $value = $this->constantValue($source, $match[1], $match[2]);
                if ($value !== null) {
                    $keys[] = $value;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * `RefundRequests::SWITCH` → `'refund_request'`, resolved the way PHP itself would read it.
     *
     * The short name is looked up in the file's own `use` lines first, then in its namespace — the
     * two ways a screen names a class it did not define. An unresolvable reference returns null
     * rather than guessing: a scanner that invented a key would call a switch rendered when it is
     * not, which is this class's own failure mode pointing the other way.
     */
    private function constantValue(string $source, string $class, string $constant): ?string
    {
        $quoted = preg_quote($class, '/');
        $fqcn = null;

        if (preg_match('/^use\s+([\w\\\\]*\\\\'.$quoted.')\s*;/m', $source, $m)) {
            $fqcn = $m[1];
        } elseif (preg_match('/^use\s+([\w\\\\]+)\s+as\s+'.$quoted.'\s*;/m', $source, $m)) {
            $fqcn = $m[1];
        } elseif (preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $source, $m)) {
            $fqcn = $m[1].'\\'.$class;
        }

        if ($fqcn === null || ! defined($fqcn.'::'.$constant)) {
            return null;
        }

        $value = constant($fqcn.'::'.$constant);

        return is_string($value) ? $value : null;
    }

    /** @return list<string> */
    private function toggleable(): array
    {
        return Switches::toggleable();
    }

    public function test_every_switch_button_can_actually_be_toggled(): void
    {
        $rendered = $this->renderedSwitchKeys();
        $this->assertNotEmpty($rendered, 'the scan found no switch buttons at all — the regex has drifted');

        $dead = array_values(array_diff($rendered, $this->toggleable()));

        $this->assertSame([], $dead, 'These switches render but adminToggle ignores them: '.implode(', ', $dead));
    }

    /**
     * The third link, and the one nothing checked: a switch that toggles but that NOTHING READS.
     *
     * The two tests above prove a switch can be rendered and flipped. Neither proves it does
     * anything. A control that stores a boolean nobody consults is worse than a missing feature —
     * the seller turns it on, believes the shop's behaviour changed, and it did not. That is exactly
     * the shape of «تأیید واقعی سفارش» before auto-approval was wired up, and of the panel delivery
     * buttons that called a method which no longer existed.
     *
     * Scanned across all of app/, not just the bot layer: the reader is usually a job, a service or
     * a provider — cron_traffic is read by SyncPanelAccountsJob, payment_* by the rails themselves.
     */
    public function test_every_switch_is_read_by_something(): void
    {
        $source = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $source .= (string) file_get_contents($file->getPathname());
            }
        }

        $unread = [];
        foreach ($this->toggleable() as $key) {
            $quoted = preg_quote($key, '/');
            // Two spellings count as a read, and both name the key as a literal — the registry lists
            // keys as bare strings, so it cannot satisfy either by accident.
            //
            //   $tenant->switch('key', $default)     the original, and most of the 100-odd readers
            //   Switches::enabled($tenant, 'key')    the same question with the default looked up
            //                                        from OFF_BY_DEFAULT instead of restated here
            //
            // The second was added when this class was, and had no callers until a switch needed the
            // registry's own default; a guard that only knew the first reported those as unread —
            // which is a real control being called dead.
            $isRead = preg_match('/switch\(\s*[\'"]'.$quoted.'[\'"]/', $source) === 1
                || preg_match('/enabled\([^;)]*[\'"]'.$quoted.'[\'"]/', $source) === 1
                // …or asked for through a CONSTANT holding the key, which is how a feature that owns
                // its switch spells it: `Switches::enabled($tenant, self::SWITCH)` in RefundRequests.
                // Both scans in this class read only literals, so the first switch to be named once
                // and referred to was invisible to all of them at the same time — reported as never
                // rendered, and reported as read by nothing, while being both.
                || $this->isReadThroughAConstant($source, $key);

            if (! $isRead) {
                $unread[] = $key;
            }
        }

        $this->assertSame([], $unread,
            "These switches can be toggled and nothing reads them, so flipping one changes nothing:\n  "
            .implode("\n  ", $unread));
    }

    /**
     * Is this key reached through a class constant rather than written out at the call site?
     *
     * `const SWITCH = 'refund_request';` … `Switches::enabled($tenant, self::SWITCH)`. The constant
     * is found by its VALUE — so a constant that merely names the key without anybody consulting it
     * still counts as unread, which is the thing this guard is for.
     */
    private function isReadThroughAConstant(string $source, string $key): bool
    {
        preg_match_all("/const\s+([A-Z][A-Z0-9_]*)\s*=\s*'".preg_quote($key, '/')."'\s*;/", $source, $m);

        foreach ($m[1] as $name) {
            if (preg_match('/(?:switch|enabled)\([^;)]*::'.$name.'\b/', $source) === 1) {
                return true;
            }
        }

        return false;
    }

    /** End to end: the reported bug — tapping a switch really flips it now. */
    public function test_the_exact_card_amount_switch_turns_on_and_off(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'branding' => ['admin_ids' => [42]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 42]);

        $this->assertFalse($tenant->switch('card_exact_amount', false), 'off by default');

        $this->tap($tenant, 'admin:toggle:card_exact_amount', 42);
        $this->assertTrue($tenant->fresh()->switch('card_exact_amount', false), 'the tap turned it ON');

        $this->tap($tenant->fresh(), 'admin:toggle:card_exact_amount', 42);
        $this->assertFalse($tenant->fresh()->switch('card_exact_amount', false), 'and back OFF');
    }

    /** A non-admin must still not be able to flip anything. */
    public function test_a_non_admin_cannot_toggle(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop2', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'branding' => ['admin_ids' => [42]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999]);

        $this->tap($tenant, 'admin:toggle:card_exact_amount', 999);

        $this->assertFalse($tenant->fresh()->switch('card_exact_amount', false));
    }

    /**
     * Every cron on «⏱ کرون‌ها» flips, and its dot agrees with the default the JOB reads.
     *
     * The screen drew these buttons by hand — `"{$mark} {$label}"` with `switch($key, true)` — which
     * put them outside both guards above, and both were wrong at once:
     *
     *  • a cron could have a button and no entry in the allow-list, so tapping it stored nothing
     *    and redrew the screen unchanged. A dead control that looked live.
     *  • every row was drawn with a hard-coded default of ON, while `cron_autorelocate` ships OFF —
     *    so a shop that had never touched it saw «🟢 انتقال خودکار» for something
     *    CheckPanelHealthJob was not doing, and tapping the green button to turn it «off» switched
     *    it on.
     *
     * The screen renders from Switches::CRONS through Switches::button now, so a new cron cannot be
     * added with a button and no way to turn it off — and this asserts the two properties directly
     * rather than trusting that it stays that way.
     */
    public function test_every_cron_toggles_and_shows_the_default_its_job_reads(): void
    {
        $tenant = Tenant::create([
            'slug' => 'crons', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'branding' => ['admin_ids' => [42]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 42]);

        $screen = $this->render($tenant, 'admin:crons');

        foreach (array_keys(Switches::CRONS) as $key) {
            $expected = Switches::defaultFor($key) ? '🟢' : '🔴';

            $this->assertMatchesRegularExpression(
                '/"text":"'.$expected.'[^"]*"[^}]*"callback_data":"admin:toggle:'.$key.'"/u',
                $screen,
                "«{$key}» is drawn with the wrong dot: the screen says the opposite of what its job reads.",
            );

            $before = Switches::enabled($tenant->fresh(), $key);
            $this->tap($tenant->fresh(), "admin:toggle:{$key}", 42);

            $this->assertSame(
                ! $before,
                Switches::enabled($tenant->fresh(), $key),
                "«{$key}» renders a switch that tapping does not flip.",
            );
        }
    }

    /** The rendered keyboard for one callback, as JSON — for asserting on a button's dot. */
    private function render(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => 42, 'type' => 'private'],
                    'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request']);
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $telegramId): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $telegramId, 'type' => 'private'],
                    'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));
    }
}
