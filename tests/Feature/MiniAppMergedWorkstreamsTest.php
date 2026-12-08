<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * The mini app after three workstreams edited it independently — info blocks on the catalogue, the
 * live ticket thread, and the rules / forced-join gate — and were merged without anyone opening the
 * three together.
 *
 * The client half is read as source (the suite has no JS runtime), and the server half is driven.
 */
class MiniAppMergedWorkstreamsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:MERGED_TOKEN';

    /** @return array<string, string> flow file name → source (every screen lives in one of these) */
    private function flows(): array
    {
        $out = [];
        foreach (glob(resource_path('js/miniapp-v2/{app,flow-*}.js'), GLOB_BRACE) ?: [] as $file) {
            $out[basename($file)] = (string) file_get_contents($file);
        }

        return $out;
    }

    // ── the merged script still parses as one ───────────────────────────────────────────────

    /**
     * Two authors adding a helper with the same name is a silent override for `function`, and a
     * SyntaxError that kills the WHOLE app for `const`/`let` — every tab blank, on every phone.
     *
     * Since the rebuild each flow is its own file and scope, so the hazard is per file at its top
     * level, and ACROSS files in what they share: a route, an action or a `JK.*` name registered by
     * two files — the one loaded later wins and the other's screen or button quietly does nothing.
     */
    public function test_no_top_level_name_is_declared_twice(): void
    {
        $routes = $actions = $shared = [];
        foreach ($this->flows() as $file => $js) {
            preg_match_all('/^  (?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*\(/m', $js, $fn);
            preg_match_all('/^  (?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=/m', $js, $vars);
            $dupFunctions = array_keys(array_filter(array_count_values($fn[1]), fn ($n) => $n > 1));
            $dupVars = array_keys(array_filter(array_count_values($vars[1]), fn ($n) => $n > 1));
            $this->assertSame([], $dupFunctions, "{$file}: functions declared twice: ".implode(', ', $dupFunctions));
            $this->assertSame([], $dupVars, "{$file}: const/let declared twice: ".implode(', ', $dupVars));
            $this->assertSame([], array_values(array_intersect($fn[1], $vars[1])), "{$file}: a name that is both a function and a const/let");

            preg_match_all("/JK\.route\(\s*'([\w-]+)'/", $js, $r);
            preg_match_all("/JK\.on\(\s*'([\w-]+)'/", $js, $o);
            preg_match_all('/^\s*JK\.([A-Za-z_$][\w$]*)\s*=(?!=)/m', $js, $j);
            foreach ($r[1] as $name) {
                $routes[$name][] = $file;
            }
            foreach ($o[1] as $name) {
                $actions[$name][] = $file;
            }
            foreach (array_unique($j[1]) as $name) {
                $shared[$name][] = $file;
            }
        }

        $this->assertNotEmpty($routes, 'the scan found no routes — the flow convention changed; fix this guard');
        $twice = fn (array $map) => array_map(fn ($k) => $k.' ('.implode(', ', $map[$k]).')', array_keys(array_filter($map, fn ($files) => count($files) > 1)));
        $this->assertSame([], $twice($routes), 'a route registered twice');
        $this->assertSame([], $twice($actions), 'an action registered twice');
        $this->assertSame([], $twice($shared), 'a JK.* name assigned in two files');
    }

    public function test_no_static_element_id_is_used_twice(): void
    {
        // The v2 pages are built in the flow files: a literal id="…" is a document-wide singleton, so the
        // ticket and account flows (and their neighbours) must not draw the same one in two places.
        $seen = [];
        foreach (['flow-support.js', 'flow-account.js'] as $file) {
            preg_match_all('/\bid="([A-Za-z][\w-]*)"/', (string) file_get_contents(resource_path('js/miniapp-v2/'.$file)), $m);
            foreach ($m[1] as $id) {
                $seen[$id][] = $file;
            }
        }
        $dups = array_keys(array_filter($seen, fn (array $where) => count($where) > 1));

        $this->assertNotEmpty($seen, 'the scan found no ids; fix this guard');
        $this->assertSame([], $dups, 'duplicate element ids: '.implode(', ', $dups));
    }

    // ── the live thread × leaving the tab ───────────────────────────────────────────────────

    /**
     * Open a ticket, tap «خانه» before it has loaded: the late response must not start the poll again —
     * polling every three seconds behind the home screen, and each poll marks support's replies read.
     */
    public function test_a_ticket_that_loads_after_the_customer_left_does_not_restart_the_poll(): void
    {
        $js = (string) file_get_contents(resource_path('js/miniapp-v2/flow-support.js'));

        // Leaving invalidates every poll in flight (the generation moves on) …
        $this->assertMatchesRegularExpression('/function liveStop\(\) \{ LIVE\.gen\+\+;/', $js);
        $this->assertMatchesRegularExpression('/JK\.route\(\'ticket\', \(p\) => \{\s*liveStop\(\);/', $js, 'opening a thread does not stop the previous poll');
        // … and the poll starts from the after-hook only when THIS thread is the one in the document: a
        // response that arrives after the customer left mounts nothing, so nothing starts.
        $this->assertStringContainsString("h.getAttribute('data-ticket') === String(id)) {", $js);
        $this->assertStringContainsString('liveStart(id)', $js);
    }

    public function test_a_late_failed_poll_of_an_old_thread_leaves_the_open_one_alone(): void
    {
        $js = (string) file_get_contents(resource_path('js/miniapp-v2/flow-support.js'));
        $poll = substr($js, strpos($js, "JK.api('ticketPoll'"), 2600);

        // Both the success and the failure handler first check that the thread they were sent for is still
        // the one being polled; an old failure neither shows «قطع شد» nor backs the open thread off.
        $this->assertSame(2, substr_count($poll, 'if (gen !== LIVE.gen) return;'));
        $this->assertLessThan(strpos($poll, 'LIVE.fails += 1'), strpos($poll, 'if (gen !== LIVE.gen) return;', strpos($poll, '(e) =>')));
    }

    // ── info blocks × the catalogue accordion ───────────────────────────────────────────────

    public function test_an_open_server_is_not_cut_off_by_the_accordion_cap_once_plans_carry_info_blocks(): void
    {
        $js = file_get_contents(resource_path('js/miniapp-v2/flow-buy.js'));
        $this->assertStringContainsString('infoNotes(blocks)', $js, 'blocks are drawn in the plan sheet');

        // The v2 picker has no accordion: a server is a card, its plans a plain list. Nothing that holds
        // a plan list or the details sheet's blocks has a height cap to cut a long list off; the sheet scrolls.
        $css = file_get_contents(resource_path('css/miniapp-v2.css'));
        preg_match('/\.jk-sheet \{([^}]*)\}/', $css, $sheet);
        $this->assertNotEmpty($sheet, 'the sheet rule is gone');
        $this->assertStringContainsString('overflow-y: auto', $sheet[1], 'a long details sheet must scroll');
        foreach (['.jk-body', '.jk-card', '.jk-list'] as $frame) {
            preg_match('/'.preg_quote($frame, '/').' \{([^}]*)\}/', $css, $rule);
            $this->assertStringNotContainsString('max-height', $rule[1] ?? '', "$frame is capped");
        }
    }

    // ── the gate × support ──────────────────────────────────────────────────────────────────

    /**
     * The gate stops buying until the rules are accepted — and must never stop a customer asking
     * support WHY. A customer who cannot read the rules (or cannot join the channel) writes a ticket.
     */
    public function test_a_customer_stopped_by_the_rules_can_still_open_a_ticket_but_not_renew(): void
    {
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        TelegramSender::flushBots();
        $tenant = Tenant::create([
            'slug' => 'mamerged', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'mamergedbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [1], 'rules' => ['enabled' => true, 'text' => 'قانون', 'version' => 1, 'reaccept' => true]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7331, 'first_name' => 'C']);

        $this->post("/app/{$tenant->slug}/api/ticketCreate", ['initData' => $this->initData($user), 'body' => 'قوانین باز نمی‌شود'], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertSame(1, Ticket::where('tenant_id', $tenant->id)->count());

        $this->post("/app/{$tenant->slug}/api/renew", ['initData' => $this->initData($user), 'id' => 1], ['Accept' => 'application/json'])
            ->assertStatus(403)->assertJson(['code' => 'gate']);

        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }
}
