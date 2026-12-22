<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\CancelRouter;
use App\Bot\Kernel\TextRouter;
use App\Bot\Screens\PanelScreen;
use App\Bot\Screens\PayCardScreen;
use App\Bot\Screens\UserAdminScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Support\AdminNav;
use App\Support\InvoiceView;
use App\Support\MainMenuLayout;
use App\Support\PaymentKeyboard;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class BotUiIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_literal_button_callback_has_a_registered_handler(): void
    {
        $source = $this->botSource();

        preg_match_all("/onCallbackQueryData\(\s*(['\"])([^'\"]+)\\1/", $source, $routeMatches);
        preg_match_all("/callback_data:\s*(['\"])([^'\"]+)\\1/", $source, $buttonMatches);

        // `callback_data: sprintf('nodeplans:%d:%d', …)` — invisible to the scan above, which stops at
        // the first quote after `callback_data:`. That is how «بعدی» in a location's plan picker
        // shipped as `nodeplans:5:2` with only `nodeplans:{id}` registered: Nutgram read «5:2» as
        // the id, cast it to 5 and drew page 1 again. Each format becomes a
        // sample with every placeholder filled.
        preg_match_all("/callback_data:\s*sprintf\(\s*(['\"])([^'\"]+)\\1/", $source, $formatMatches);
        $formatted = array_map(fn (string $format) => preg_replace('/%[-+0-9.]*[dsu]/', '1', $format), $formatMatches[2]);

        $routes = array_values(array_unique($routeMatches[2]));
        $this->assertCount(count($routeMatches[2]), $routes, 'Callback patterns must not be registered twice.');

        foreach ([...$buttonMatches[2], ...$formatted] as $callback) {
            $sample = preg_replace('/\{\$[^}]+\}/', '1', $callback);

            // A literal ending in ':' is a PREFIX being concatenated with a computed tail —
            // `callback_data: "sgifts:{$filter}:".($page - 1)`. The regex above stops at the closing
            // quote and cannot see the `.(…)`, so the sample would carry an empty final segment and
            // fail to match a route that requires one. Substituting a value for the invisible tail
            // keeps the prefix checked, which is the part a typo actually breaks.
            //
            // This only surfaced when the scan widened from BotHandlers.php to the whole handler
            // layer: the one concatenated callback in the codebase lives in a Concerns trait.
            if (str_ends_with($sample, ':')) {
                $sample .= '1';
            }

            $matched = false;

            foreach ($routes as $route) {
                $pattern = preg_quote($route, '/');
                $pattern = preg_replace('/\\\\\{[^}]+\\\\\}/', '[^:]+', $pattern);
                if (preg_match('/^'.$pattern.'$/', $sample) === 1) {
                    $matched = true;
                    break;
                }
            }

            $this->assertTrue($matched, "Button callback [{$callback}] has no registered handler.");
        }
    }

    /**
     * Every inline keyboard in the bot, as rows of button labels, keyed by the method that
     * builds it. Static analysis of the source — good enough to police layout rules that would
     * otherwise silently drift back (a 4-up row, a 30-char label, a stray wide row).
     *
     * @return array<string, list<list<string>>>
     */
    private function keyboards(): array
    {
        $out = [];
        foreach ($this->botSourceFiles() as $file) {
            $source = file_get_contents($file);
            $starts = [];
            preg_match_all('/\n    (?:protected|public|private) (?:static )?function (\w+)/', $source, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as $i => [$name, $_]) {
                $starts[] = [$m[0][$i][1], $name];
            }
            foreach ($starts as $i => [$offset, $name]) {
                $end = $starts[$i + 1][0] ?? strlen($source);
                $body = substr($source, $offset, $end - $offset);
                preg_match_all('/addRow\(((?:[^()]|\([^()]*(?:\([^()]*\)[^()]*)*\))*)\)/', $body, $rows);
                foreach ($rows[1] as $chunk) {
                    preg_match_all('/new InlineKeyboardButton\(\s*[\'"]([^\'"]*)[\'"]/', $chunk, $labels);
                    if ($labels[1] !== []) {
                        $out[$name][] = $labels[1];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Telegram lays inline buttons out edge to edge, so a row's labels share the screen width.
     * Past roughly these budgets a Persian label wraps to a second line and the row goes ragged.
     */
    /**
     * Every `meta['awaiting']` state a wizard sets must have an arm in handleFallback's router.
     *
     * A state with no arm is the worst kind of dead end: the customer or admin is asked for
     * something, types it, and match() falls through to the default — the input vanishes, the
     * prompt does not come back, and the wizard is simply stuck with no error to explain it.
     * The sibling test above guards buttons; this guards the text half of the same state machine.
     */
    /**
     * No `{param}` pattern may also match a callback registered as a literal.
     *
     * `{id}` compiles to `(?<id>.*?)`, so a `thing:{id}` handler matched `thing:panel` perfectly well
     * — and Nutgram fires EVERY matching handler rather than the first. A customer tapping a
     * literal button therefore got an admin detail screen's «not found» alert popped over a screen
     * that had rendered correctly underneath it.
     *
     * Two things make that worth a permanent guard. It is invisible to anybody who is not an admin —
     * the owner check stops the second handler before it can say anything — and registration order
     * does not fix it, so the only defence is not overlapping in the first place.
     */
    public function test_no_callback_pattern_swallows_another_that_is_registered_literally(): void
    {
        preg_match_all("/onCallbackQueryData\\('([^']+)'/", $this->botSource(), $m);

        $patterns = array_unique($m[1]);
        $literals = array_values(array_filter($patterns, fn ($p) => ! str_contains($p, '{')));
        $parameterised = array_filter($patterns, fn ($p) => str_contains($p, '{'));

        $this->assertNotEmpty($literals, 'no callbacks found — this guard needs rewriting');

        $clashes = [];
        foreach ($parameterised as $pattern) {
            // The same compilation Nutgram\Handlers\Handler applies: {name} becomes (.*?).
            $regex = '/^'.preg_replace('/\\\\\{(\w+)\\\\\}/', '(.*?)', preg_quote($pattern, '/')).'$/u';

            foreach ($literals as $literal) {
                if (preg_match($regex, $literal) === 1) {
                    $clashes[] = "{$pattern}  also matches  {$literal}";
                }
            }
        }

        $this->assertSame([], $clashes, "two handlers will fire on one tap:\n  ".implode("\n  ", $clashes));
    }

    /**
     * No two REGISTERED patterns may both match the same callback.
     *
     * The sibling above compares a parameterised pattern against the LITERAL registrations, and that
     * is half the rule. Two parameterised patterns can overlap just as easily, and the failure is
     * worse because neither looks like a constant anybody would grep for:
     *
     *     audm:{origin}          «✉️ پیام مستقیم به کاربر»
     *     audm:{for}:{seg}       the mood audiences on «🎯 هدف‌گیری دقیق‌تر»
     *
     * `{origin}` compiles to `(.*?)`, so it swallows `audm:bc:happy` whole. Nutgram fires EVERY
     * matching handler, so one tap ran both: the seller picked «مشتریان راضی», got the compose
     * prompt — and the second handler armed `dmwho` behind it, so the broadcast they then typed was
     * eaten by the direct-message wizard. Reported as «پیام همگانی قسمت مشتریان راضی و ناراضی کار
     * نمیکنه», which is exactly what it looked like from the outside.
     *
     * Registration order does not fix it and neither does care, so the only defence is not
     * overlapping — which is a property of the two strings and therefore checkable here.
     */
    public function test_no_two_registered_patterns_match_the_same_callback(): void
    {
        preg_match_all("/onCallbackQueryData\\('([^']+)'/", $this->botSource(), $m);
        $patterns = array_values(array_unique($m[1]));

        // Each pattern as the regex Nutgram compiles, and as a SAMPLE callback it would produce.
        // The sample substitutes a value with no colon in it — the narrow case. A parameter that
        // really does carry colons (a segment like «plan:12») only widens the overlap, so a clash
        // found on the narrow sample is a clash for certain.
        $regex = [];
        $sample = [];
        foreach ($patterns as $pattern) {
            $regex[$pattern] = '/^'.preg_replace('/\\\\\{(\w+)\\\\\}/', '(.*?)', preg_quote($pattern, '/')).'$/u';
            $sample[$pattern] = preg_replace('/\{(\w+)\}/', 'X', $pattern);
        }

        $clashes = [];
        foreach ($patterns as $a) {
            foreach ($patterns as $b) {
                if ($a === $b) {
                    continue;
                }
                if (preg_match($regex[$b], $sample[$a]) === 1) {
                    // One direction is enough to report: both handlers fire on that tap.
                    $pair = [$a, $b];
                    sort($pair);
                    $clashes[implode('  ⇄  ', $pair)] = true;
                }
            }
        }

        $this->assertSame([], array_keys($clashes),
            "two handlers fire on one tap:\n  ".implode("\n  ", array_keys($clashes)));
    }

    public function test_every_awaiting_state_has_a_router_arm(): void
    {
        $files = $this->botSourceFiles();
        $source = implode("\n", array_map('file_get_contents', $files));

        // The router dispatches on the segment BEFORE the first colon — and there are now TWO
        // routers. TextRouter::STEPS claims the steps whose screen has migrated, and handleFallback's
        // match keeps the rest; a state is handled if either one names it. Reading only the match
        // would report every migrated wizard as a dead end, which is the opposite of the truth.
        $router = $this->fallbackMatchBlock();
        preg_match_all("/^\s*'([a-z_0-9]+)'\s*=>/m", $router, $armMatches);

        $migrated = array_keys(
            (new \ReflectionClass(TextRouter::class))->getConstant('STEPS')
        );

        $handled = array_flip([...$armMatches[1], ...$migrated]);

        // States written as a literal, e.g. 'awaiting' => 'cbname' or "giftrecip:{$id}".
        preg_match_all("/'awaiting'\s*=>\s*(['\"])([a-z_0-9]+)(?:[:'\"])/", $source, $writtenMatches);

        $dangling = [];
        foreach (array_unique($writtenMatches[2]) as $state) {
            if (! isset($handled[$state])) {
                $dangling[] = $state;
            }
        }

        $this->assertSame([], $dangling, 'these wizard states swallow the user\'s reply: '.implode(', ', $dangling));
    }

    /**
     * A prompt that offers «❌ لغو» must leave the step armed.
     *
     * handleFallback clears `awaiting` before it dispatches, so a step handler that rejects the
     * input has to put the state back itself. When it forgets, the reply still reads «send a valid
     * number» and still carries a Cancel button — but the state machine has already exited, so the
     * next thing the user types falls through to «برای شروع دستور /start را بزنید». The keyboard is
     * then lying about the state, and the only way out is to walk back through the menus.
     *
     * Pairing the cancel keyboard with a re-arm is the invariant that keeps the two in step.
     */
    public function test_retry_prompts_keep_the_step_armed(): void
    {
        $files = $this->botSourceFiles();

        $offenders = [];

        foreach ($files as $file) {
            $lines = explode("\n", file_get_contents($file));
            $name = basename($file);
            $function = '?';
            $bodyStart = 0;

            foreach ($lines as $i => $line) {
                if (preg_match('/function (\w+)\(/', $line, $m)) {
                    $function = $m[1];
                    $bodyStart = $i;
                }

                if (trim($line) !== 'return;') {
                    continue;
                }

                // Look back over the statement that produced this return, clipped to the enclosing
                // function — without the clip the window reaches into the PREVIOUS method and picks
                // up its prompt, flagging every plain `return;` guard that happens to follow one.
                $from = max($bodyStart, $i - 6);
                $window = implode("\n", array_slice($lines, $from, $i - $from + 1));

                if (! str_contains($window, 'self::cancelKeyboard()')) {
                    continue;
                }

                // Re-armed explicitly, or via the shared helper → the prompt is honest.
                if (str_contains($window, 'self::rearm(') || str_contains($window, "'awaiting'")) {
                    continue;
                }

                // Replies armed from a notify channel ride a different rail: the arm is stored per
                // channel, not per user, and a step stays armed by NOT clearing it. Nothing to
                // re-arm, so long as this path does not clear it on the way out.
                $body = implode("\n", array_slice($lines, $bodyStart, $i - $bodyStart + 1));
                if (str_contains($body, 'pendingChannelReply(') && ! str_contains($body, 'clearChannelRepl')) {
                    continue;
                }

                $offenders[] = $name.':'.($i + 1).' '.$function.'()';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "these prompts show «❌ لغو» but leave `awaiting` empty, so the retry they ask for is impossible:\n  "
                .implode("\n  ", $offenders),
        );
    }

    /**
     * An error must say WHAT was not found, not just that something wasn't.
     *
     * «یافت نشد.» appeared on about 130 lines, telling the user nothing they could act on: not which
     * thing was missing, not that it had probably been deleted, and — arriving as a bare message with
     * no keyboard — not where to go instead. The subject is always known at the point the message is
     * written, so there is no reason to drop it.
     */
    public function test_not_found_messages_name_what_was_not_found(): void
    {
        $bare = [];

        foreach ($this->botSourceFiles() as $file) {
            foreach (explode("\n", file_get_contents($file)) as $i => $line) {
                if (preg_match("/text: 'یافت نشد\.?'/u", $line) || preg_match('/text: "یافت نشد\.?"/u', $line)) {
                    $bare[] = basename($file).':'.($i + 1);
                }
            }
        }

        $this->assertSame([], $bare, "a subject-less «یافت نشد» came back at:\n  ".implode("\n  ", $bare));
    }

    /**
     * A terse message with no keyboard strands whoever reads it.
     *
     * These fire at the END of a flow — the record went away between opening a screen and answering
     * its question — so there is no prompt left to carry the user onward and no wizard still armed.
     * Without a button the only way out is to remember a command.
     */
    public function test_short_dead_end_messages_offer_a_way_back(): void
    {
        $allowed = [
            // This one IS the instruction — there is nothing a button could add.
            'برای شروع دستور /start را بزنید.',
            // Flood control, sent while their updates are being dropped. A button here would invite
            // exactly the tapping the throttle exists to absorb.
            '⏳ کمی آرام‌تر! لطفاً چند لحظه صبر کنید.',
        ];
        $stranded = [];

        foreach ($this->botSourceFiles() as $file) {
            foreach (explode("\n", file_get_contents($file)) as $i => $line) {
                if (! preg_match("/^\s*\\\$bot->sendMessage\(text: '([^']{1,40})'\);\s*$/u", $line, $m)) {
                    continue;
                }
                if (in_array($m[1], $allowed, true)) {
                    continue;
                }
                $stranded[] = basename($file).':'.($i + 1).' «'.$m[1].'»';
            }
        }

        $this->assertSame([], $stranded, "these leave the user on a message with no way out:\n  ".implode("\n  ", $stranded));
    }

    /** The body of handleFallback's `match ($action)`, for the state-machine checks. */
    private function fallbackMatchBlock(): string
    {
        $source = $this->botSource();
        $start = strpos($source, 'protected static function handleFallback');
        $this->assertNotFalse($start, 'handleFallback moved — this guard needs updating.');

        $open = strpos($source, 'match ($action) {', $start);
        $this->assertNotFalse($open, 'the fallback router is no longer a match() on $action.');

        $depth = 0;
        $i = strpos($source, '{', $open);
        for ($j = $i; $j < strlen($source); $j++) {
            $depth += $source[$j] === '{' ? 1 : ($source[$j] === '}' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }

        return substr($source, $i, $j - $i);
    }

    /**
     * A wizard prompt must not carry its own «(۲ از ۳)» — StepRenderer already prepends one.
     *
     * `ask()` composes the progress marker so that every one of the ~130 steps in the bot numbers
     * itself the same way. Thirteen prompts wrote the marker into their TITLE as well, so the admin
     * read it twice:
     *
     *     (۲ از ۳)
     *     🤝 افزودن همکار (۲ از ۳)
     *
     * Worth a guard rather than a one-time fix, because the duplicate is invisible in the source —
     * the two halves are written in different files — and because a hand-written marker is the one
     * that goes stale when a step is inserted.
     */
    public function test_no_wizard_prompt_numbers_itself_twice(): void
    {
        $digits = '۰۱۲۳۴۵۶۷۸۹';
        $offenders = [];

        foreach ($this->botSourceFiles() as $file) {
            $source = (string) file_get_contents($file);

            foreach (['$this->ask(', '$this->steps->ask(', 'self::askStep('] as $open) {
                $at = 0;
                while (($at = strpos($source, $open, $at)) !== false) {
                    $call = $this->balancedCall($source, $at + strlen($open) - 1);
                    $at += strlen($open);

                    // Only steps that actually ASK for a number — `step: 0` draws no marker.
                    $numbered = preg_match('/(?:step:\s*[1-9]|,\s*[1-9]\s*,\s*[1-9]\s*[,)])/', $call) === 1;
                    if ($numbered && preg_match('/\(['.$digits.']+ از ['.$digits.']+\)/u', $call, $m) === 1) {
                        $line = substr_count(substr($source, 0, $at), "\n") + 1;
                        $offenders[] = basename($file).':'.$line.' '.$m[0];
                    }
                }
            }
        }

        $this->assertSame([], $offenders,
            "these prompts print their step number twice — ask() already adds it:\n  ".implode("\n  ", $offenders));
    }

    /** The source of one `foo( … )` call, from its opening paren to the matching close. */
    private function balancedCall(string $source, int $openParen): string
    {
        $depth = 0;

        for ($i = $openParen; $i < strlen($source); $i++) {
            $depth += $source[$i] === '(' ? 1 : ($source[$i] === ')' ? -1 : 0);
            if ($depth === 0) {
                return substr($source, $openParen, $i - $openParen + 1);
            }
        }

        return substr($source, $openParen);
    }

    public function test_no_keyboard_row_is_too_crowded_to_read(): void
    {
        $budget = [2 => 24, 3 => 16, 4 => 10]; // buttons in the row => max label length
        $offenders = [];

        foreach ($this->keyboards() as $method => $rows) {
            foreach ($rows as $labels) {
                $count = count($labels);
                if ($count < 2) {
                    continue;
                }
                $this->assertLessThanOrEqual(4, $count, "{$method}() has a {$count}-button row; Telegram squeezes past 4.");
                $widest = max(array_map(fn ($l) => mb_strlen(preg_replace('/\{\$[^}]+\}/', 'XXXX', $l)), $labels));
                if ($widest > $budget[$count]) {
                    $offenders[] = "{$method}(): {$count}-up row with a {$widest}-char label — ".implode(' | ', $labels);
                }
            }
        }

        $this->assertSame([], $offenders, "Rows that will wrap:\n".implode("\n", $offenders));
    }

    /**
     * A destructive button must never share a row with a NAVIGATION button. «بازگشت» is tapped
     * reflexively to leave a screen, so a delete sitting next to it is a mis-tap with no undo —
     * exactly what «🗑 حذف محصول» beside «🔙 فروش دستی» used to be.
     *
     * Pairing a delete with a sibling action inside a LIST row (edit/delete, promote/delete) is
     * left alone on purpose: giving every list item its own extra row pushes the list off-screen,
     * and those deletes open a confirmation step rather than firing immediately.
     */
    public function test_destructive_buttons_never_sit_beside_a_back_button(): void
    {
        $offenders = [];

        foreach ($this->keyboards() as $method => $rows) {
            foreach ($rows as $labels) {
                if (count($labels) < 2) {
                    continue;
                }
                $hasDestructive = (bool) array_filter($labels, fn ($l) => str_contains($l, '🗑') || str_contains($l, '⛔'));
                $hasNav = (bool) array_filter($labels, fn ($l) => str_contains($l, '🔙'));
                if ($hasDestructive && $hasNav) {
                    $offenders[] = "{$method}(): ".implode(' | ', $labels);
                }
            }
        }

        $this->assertSame([], $offenders, "Destructive button beside «back»:\n".implode("\n", $offenders));
    }

    /**
     * Deleting a collection item goes through a confirmation screen (`*delask*`), never straight
     * to the delete handler. A handful of list deletes still fire on the first tap — they are listed
     * here so the gap is explicit rather than silently accepted.
     *
     * The label is matched in EITHER quote style, which is the whole point.
     *
     * This guard used to read single-quoted labels only, so any 🗑 button whose label interpolated
     * something — and therefore had to be written with double quotes — was invisible to it. Five were:
     * removing an admin, deleting a lottery prize and a force-join channel. All three were unconfirmed one-tap deletes that this test reported as absent
     * rather than as accepted, which is the worse of the two failures: a gap nobody had decided on.
     *
     * Three more have since left the list. `faqdel` and `appdel` gained a confirmation step — the
     * content is a question and answer somebody typed, with nothing to rebuild it from. `manualdel`
     * was never unconfirmed at all: its confirm button was labelled «🗑 حذف محصول», so a properly
     * guarded delete read as a raw one here. Relabelling it «✅ بله، حذف کن» is what makes the label
     * convention actually mean something, and the two that remain are real gaps.
     */

    /**
     * Every `use` in the bot layer names a class that exists.
     *
     * The sibling of the import check above, and it catches what that one cannot: an import that is
     * present but WRONG. `use App\Models\OfferCode` for a class that lives in App\Support satisfies
     * "is it imported" perfectly and still throws, because the name resolves to nothing.
     *
     * That shipped in BotScreen::source(), the method a reseller's bot uses to read the parent's
     * catalogue — so the failure was one level down from the guards, on the path that decides which
     * shop's plans a customer is shown.
     *
     * Checked against the FILESYSTEM rather than with class_exists, which autoloads: resolving a few
     * hundred imports that way pulls in the framework's own eager classes and takes the test process
     * down. First-party only — a wrong `App\` namespace is the bug that happens, and a wrong vendor
     * import composer would have refused to install.
     */
    public function test_every_import_in_the_bot_layer_resolves(): void
    {
        $broken = [];

        foreach ($this->botSourceFiles() as $file) {
            preg_match_all('/^use (App\\\\[\w\\\\]+);/m', (string) file_get_contents($file), $m);
            foreach ($m[1] as $fqn) {
                $path = base_path('app/'.str_replace('\\', '/', substr($fqn, 4)).'.php');
                if (! is_file($path)) {
                    $broken[] = basename($file).': '.$fqn;
                }
            }
        }

        $this->assertSame([], $broken, 'imports naming nothing: '.implode(', ', $broken));
    }

    /**
     * Every `self::` call in a Screen resolves to a method that exists.
     *
     * The sibling of the handler-layer check below, for the same reason and a worse consequence. A
     * `self::` left behind by the migration is not a compile error — PHP looks the method up when the
     * line runs, and if the call sits inside a try/catch the Error is swallowed and the feature
     * simply stops working with a polite message.
     *
     * That is exactly how a `self::tellUser(...)` could survive in a rewritten screen: a
     * multi-line call the rewrite's single-line pattern did not match, wrapped in the try that was
     * there to report a Telegram failure, so the action answered a polite failure and
     * reported an undefined-method Error to the log nobody was reading.
     *
     * Constants are excluded — `self::GIFTS_PER_PAGE` is not a call, and PHP does check those.
     */
    public function test_every_self_call_in_a_screen_resolves(): void
    {
        $dangling = [];

        foreach (glob(base_path('app/Bot/Screens/*.php')) ?: [] as $file) {
            $class = 'App\\Bot\\Screens\\'.basename($file, '.php');
            $code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', (string) file_get_contents($file)) ?: '';

            preg_match_all('/self::(\w+)\s*\(/', $code, $calls);
            foreach (array_unique($calls[1]) as $method) {
                if (! method_exists($class, $method)) {
                    $dangling[] = basename($file, '.php')."::{$method}()";
                }
            }
        }

        $this->assertSame([], $dangling,
            'These are called on a Screen but defined nowhere on it — every one is an Error when its line runs: '
            .implode(', ', $dangling));
    }

    /**
     * Every `self::` call in the handler layer resolves to a method that exists.
     *
     * PHP does not check this until the line runs, so a handler nobody has a test for is a fatal error
     * waiting for the first admin to press the button. The migration makes that easy to cause: a method
     * moves to a Screen, its shim is written from a hand-maintained list, and one name is missed. That
     * is exactly how `panelToggleDelivery` — both «send subscription» and «send configs» — shipped
     * broken with a green suite behind it.
     *
     * Cheap to check, and it covers every trait at once rather than one button at a time.
     */
    public function test_every_self_call_in_the_handler_layer_has_a_definition(): void
    {
        $called = [];
        $defined = [];

        foreach ($this->botSourceFiles() as $file) {
            $source = file_get_contents($file);
            if (! str_contains($source, 'namespace App\\Bot\\Concerns') && ! str_ends_with($file, 'BotHandlers.php')) {
                continue;   // screens are objects; `self::` there means something else
            }
            preg_match_all('/self::(\w+)\(/', $source, $c);
            preg_match_all('/function (\w+)\(/', $source, $d);
            $called = array_merge($called, $c[1]);
            $defined = array_merge($defined, $d[1]);
        }

        $missing = array_values(array_unique(array_diff($called, $defined)));
        sort($missing);

        $this->assertSame([], $missing,
            'These are called on BotHandlers but defined nowhere in the composed class — every one is a '
            ."fatal error the moment its button is pressed:\n  ".implode("\n  ", $missing));
    }

    /**
     * A CROSS-CLASS static call in the bot layer names a method that exists.
     *
     * The blind spot between the two guards above. One reads `self::` inside BotHandlers, the other
     * reads `self::` inside a Screen — and neither sees `BotHandlers::openNotifications(...)` written
     * in a Screen, because that is neither. The extraction produces exactly that shape by the dozen:
     * a screen reaches back into the handler layer by name, the method later moves out to a screen of
     * its own, and the caller keeps pointing at a static that no longer exists.
     *
     * Two shipped that way and both failed in silence, which is the reason this is worth a test:
     *
     *  • `BotHandlers::openNotifications` — every notification toggle saved the switch and then threw
     *    before redrawing, so the screen never came back and the button spun until Telegram gave up.
     *  • `BotHandlers::announceTicketMessage` — the customer was told their ticket was filed, and the
     *    shop was never told at all. No error anybody would see; support simply stopped arriving.
     *
     * PHP resolves none of this until the line runs, so a green suite means nothing here.
     */
    public function test_every_cross_class_static_call_in_the_bot_layer_resolves(): void
    {
        $dangling = [];

        foreach ($this->botSourceFiles() as $file) {
            // Comments carry example call sites and superseded names; they are not code.
            $code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', (string) file_get_contents($file)) ?: '';

            // Resolved by hand rather than by regex. The pattern needed to read `use App\Bot\X;`
            // survives two rounds of escaping — PHP string, then regex — and the version that did
            // not matched nothing at all, so this test passed while seeing no call sites whatever.
            // A guard that cannot fail is worse than no guard: it reports safety it never checked.
            $names = [];
            $namespace = '';
            foreach (explode("\n", $code) as $line) {
                $line = trim($line);
                if (str_starts_with($line, 'namespace ')) {
                    $namespace = rtrim(substr($line, 10), ';');
                }
                if (! str_starts_with($line, 'use ') || ! str_ends_with($line, ';')) {
                    continue;
                }
                $import = rtrim(substr($line, 4), ';');
                if (str_contains($import, ' as ')) {
                    [$import, $alias] = array_map('trim', explode(' as ', $import, 2));
                    $names[$alias] = $import;

                    continue;
                }
                $names[(string) substr((string) strrchr('\\'.$import, '\\'), 1)] = $import;
            }

            preg_match_all('/(?<![\w\\\\$>])([A-Z]\w+)::(\w+)\s*\(/', $code, $calls, PREG_SET_ORDER);

            foreach ($calls as [, $short, $method]) {
                // An unimported name resolves in the file's OWN namespace — which is how every
                // App\Support class calls its neighbours.
                $class = $names[$short] ?? ($namespace !== '' ? $namespace.'\\'.$short : null);

                // First-party only. A vendor static is somebody else's contract to keep, and
                // autoloading the whole framework is what took this process down before.
                if ($class === null || ! str_starts_with($class, 'App\\')) {
                    continue;
                }
                if (! file_exists(base_path('app/'.str_replace('\\', '/', substr($class, 4)).'.php'))) {
                    continue;
                }
                // A class with __callStatic answers names it does not declare — every Eloquent
                // model does, which is what `Order::where()` is. There is nothing to verify there.
                if (method_exists($class, '__callStatic')) {
                    continue;
                }
                if (! method_exists($class, $method)) {
                    $dangling[] = basename($file, '.php').' calls '.$short.'::'.$method.'()';
                }
            }
        }

        $dangling = array_values(array_unique($dangling));
        sort($dangling);

        $this->assertSame([], $dangling,
            "These are called by name and defined nowhere — each is a fatal error the moment its line runs:\n  "
            .implode("\n  ", $dangling));
    }

    public function test_collection_deletes_ask_before_destroying(): void
    {
        $unconfirmed = [];
        foreach ($this->botSourceFiles() as $file) {
            preg_match_all(
                '/new InlineKeyboardButton\(\s*(["\'])((?:(?!\1).)*🗑(?:(?!\1).)*)\1[^)]*?callback_data:\s*["\']([^"\']+)["\']/u',
                file_get_contents($file),
                $m,
            );
            foreach ($m[3] as $callback) {
                $target = strtok($callback, ':');
                if (! str_contains($target, 'ask') && ! str_contains($target, 'clear')) {
                    $unconfirmed[] = $target;
                }
            }
        }

        sort($unconfirmed);
        $this->assertSame(
            // `emojikwdel` removes ONE keyword from an emoji's list — a word typed in a second to put back.
            // `emojiglyphdel` removes ONE plain glyph from a premium emoji's alias list. Deliberately
            // one tap: the glyph is re-added by sending that emoji again, nothing is destroyed, and a
            // confirmation dialog on something this cheap is friction pretending to be safety.
            // Deleting the emoji ENTRY still confirms (`emojidelask`) — its custom-emoji id is the
            // part a seller cannot get back without hunting through Telegram again.
            // `cgxdel`/`cghdel` remove ONE key/value pair from a custom gateway's extra fields or
            // headers. One tap for the same reason as emojiglyphdel: the pair is two taps to put
            // back, both halves are visible on the row being deleted, and nothing that took money
            // depends on it. Deleting the GATEWAY still confirms (`cgdelask`) — that one holds a
            // secret and can strand a payment mid-flight.
            // `pfoptdrop`/`pfoptdel` remove ONE option from a form question's choice list — while it
            // is being built, and after it is saved. Same argument again: the option's whole text is
            // on the row being tapped, «➕ افزودن گزینه» puts it back in two taps, and no order
            // depends on it. Deleting the QUESTION still confirms (`pfdelask`), because that is the
            // one a customer's answers were addressed to.
            // `aresdisc` is «🗑 حذف تخفیف» on a reseller's card: it sets their percent to 0, the same
            // one-tap setting as the ٪۱۰…٪۳۰ presets beside it, which put a figure back in one tap.
            // Nothing is destroyed — the old figure is in the audit line (`from`) — and a preset
            // tapped by mistake was never confirmed either.
            // `rfqwoptdel`/`rfqoptdel` are the same one-option delete on the reseller application form
            // (ResellerFormScreen), and `rshrrdel` removes one saved refusal reason — a single line of
            // text shown whole on the row, typed back in two taps, and nothing decided rests on it.
            // Deleting a form QUESTION still confirms (`rfqdelask`).
            ['aresdisc', 'cghdel', 'cgxdel', 'emojiglyphdel', 'emojikwdel', 'pfoptdel', 'pfoptdrop', 'refunddel', 'rfqoptdel', 'rfqwoptdel', 'rshrrdel'],
            array_values(array_unique($unconfirmed)),
            'A new one-tap delete appeared, or a known one was fixed — update this list.',
        );
    }

    /**
     * The add-panel wizard is the one place a seller has to copy values out of a third-party
     * dashboard, so each panel type must get its own concrete instructions — and the 3x-ui
     * random web base path must be called out, since omitting it is the usual reason a brand
     * new panel refuses to connect.
     */
    public function test_add_panel_wizard_gives_concrete_help_per_panel_type(): void
    {
        $hints = new ReflectionMethod(PanelScreen::class, 'setupHints');
        $screen = app(PanelScreen::class);
        $seen = [];

        foreach (['3x-ui', 'marzban', 'pasarguard'] as $type) {
            $help = $hints->invoke($screen, $type);
            $this->assertNotEmpty($help['url'], "[{$type}] has no URL guidance.");
            $this->assertNotEmpty($help['credential'], "[{$type}] has no credential guidance.");
            $this->assertStringContainsString('نمونه', $help['url'], "[{$type}] URL step shows no worked example.");
            $seen[$type] = $help;
        }

        // Each type authenticates differently — identical copy would mean a stale default.
        $this->assertNotSame($seen['3x-ui']['credential'], $seen['marzban']['credential']);
        $this->assertNotSame($seen['marzban']['url'], $seen['pasarguard']['url']);

        $this->assertStringContainsString('web base path', $seen['3x-ui']['url']);
        $this->assertStringContainsString('Security', $seen['3x-ui']['credential']);
        $this->assertStringContainsString('marzban cli admin create --sudo', $seen['marzban']['credential']);
        $this->assertStringContainsString('pasarguard cli generate-temp-key', $seen['pasarguard']['credential']);
    }

    /**
     * These prompts are sent with parse_mode HTML. Telegram rejects the WHOLE message on a stray
     * `<` or unescaped `&`, so a typo here would show the admin nothing at all mid-wizard.
     */
    public function test_html_wizard_prompts_contain_only_valid_markup(): void
    {
        $hints = new ReflectionMethod(PanelScreen::class, 'setupHints');
        $screen = app(PanelScreen::class);

        foreach (['3x-ui', 'marzban', 'pasarguard'] as $type) {
            foreach ($hints->invoke($screen, $type) as $key => $text) {
                $stripped = preg_replace('#</?(?:b|i|u|s|code|pre)>#', '', $text);
                $this->assertStringNotContainsString('<', $stripped, "[{$type}.{$key}] has a stray '<'.");
                $this->assertStringNotContainsString('>', $stripped, "[{$type}.{$key}] has a stray '>'.");
                $this->assertDoesNotMatchRegularExpression(
                    '/&(?!amp;|lt;|gt;|quot;|#\d+;)/',
                    $stripped,
                    "[{$type}.{$key}] has an unescaped '&'.",
                );
                $this->assertSame(
                    substr_count($text, '<code>'),
                    substr_count($text, '</code>'),
                    "[{$type}.{$key}] has an unbalanced <code> tag.",
                );
            }
        }
    }

    public function test_cancel_returns_each_wizard_to_its_nearest_parent(): void
    {
        $method = new ReflectionMethod(BotHandlers::class, 'cancelDestination');

        $cases = [
            ['svcname:42', false, false, 'svc:42'],
            ['discount:91', false, false, 'orderback:91'],
            ['utreply:7', false, false, 'uticket:7'],
            ['userwallet:12', true, false, 'auser:12'],
            ['gfield:amount:8', true, false, 'gift:8'],
            ['pfield:price:9', true, false, 'aplan:9'],
            ['pefield:url:10', true, false, 'apanel:10'],
            ['locname:11', true, false, 'aloc:11'],
            ['noderef:12', true, false, 'panelloc:12'],
            ['nodename:12', true, false, 'panelloc:12'],
            ['nodefield:capacity:13', true, false, 'aloc:13'],
            ['resbrand', true, true, 'admin:menu'],
            // Wizards whose only cancel route used to be the (unreachable) meta fallback — with
            // `awaiting` set, cancelDestination is the ONLY thing consulted, so a missing arm
            // dropped the admin on the top-level panel instead of the section they came from.
            ['', false, false, 'menu:main'],
        ];

        foreach ($cases as [$awaiting, $isAdmin, $isResellerBot, $expected]) {
            $this->assertSame($expected, $method->invoke(null, $awaiting, $isAdmin, $isResellerBot));
        }
    }

    /**
     * cancelDestination() and navigateAfterCancel() are two halves of one router: a destination
     * the second half can't reach silently falls through to its generic default, stranding the
     * user on the admin root (or the main menu). Every wizard state must survive the round trip.
     */
    public function test_every_cancel_destination_can_actually_be_navigated_to(): void
    {
        $source = $this->botSource();
        $destination = new ReflectionMethod(BotHandlers::class, 'cancelDestination');

        // Asks the ROUTER rather than scraping a method body for match arms, which is what this did
        // while the table lived in navigateAfterCancel. Reading source was always a proxy for the
        // question; now that CancelRouter::handles() answers it directly there is no reason to guess,
        // and no way for the guard to drift from the thing it is guarding.
        $router = app(CancelRouter::class);

        // An unknown target still lands on the admin root, so admin:menu is reachable without a row.
        $nav = substr($source, strpos($source, 'function navigateAfterCancel'));
        $nav = substr($nav, 0, strpos($nav, "\n    }\n") + 6);
        $this->assertStringContainsString('AdminHubScreen::class)->index(', $nav);

        // Every free-text state the fallback router can put a user into.
        $fallback = substr($source, strpos($source, 'function handleFallback'));
        $fallback = substr($fallback, 0, strpos($fallback, 'default => $bot->sendMessage'));
        preg_match_all("/^\s*'([a-z_0-9]+)' =>/m", $fallback, $states);

        // …and every state that has MIGRATED to TextRouter. Reading handleFallback alone is the
        // narrowing this whole file warns about: as a domain moves out, its states leave the match
        // and this guard silently stops covering them. `setval` had moved, and its cancel resolved
        // to «قیمت‌های پایه» for keys asked from «تنظیمات پشتیبانی» and «پرداخت‌ها» — so a scoped
        // admin's «❌ لغو» answered with «این بخش در دسترسی شما نیست», unchecked by a test written
        // for exactly that failure.
        $migrated = array_keys((new \ReflectionClass(TextRouter::class))->getConstant('STEPS'));

        foreach (array_unique([...$states[1], ...$migrated]) as $state) {
            foreach ([['x', true], ['7', true], ['', false]] as [$context, $isAdmin]) {
                $awaiting = $context === '' ? $state : "{$state}:{$context}";
                $target = $destination->invoke(null, $awaiting, $isAdmin, false);

                $reachable = $target === 'admin:menu' || $router->handles($target);

                $this->assertTrue(
                    $reachable,
                    "Cancelling [{$awaiting}] resolves to [{$target}], which navigateAfterCancel() cannot render.",
                );
            }
        }
    }

    public function test_section_back_button_follows_the_hub_a_screen_lives_under(): void
    {
        $seller = new Tenant(['type' => 'seller']);
        $reseller = new Tenant(['type' => 'reseller']);

        $payments = AdminNav::sectionBack($seller, 'admin:payments');
        $this->assertSame('admin:payments', $payments->callback_data);
        $this->assertSame('🔙 بازگشت', $payments->text);

        // A hub name from before the regrouping lands on the hub that holds its screens now.
        $old = AdminNav::sectionBack($seller, 'admin:catalog');
        $this->assertSame('admin:vpn', $old->callback_data);
        $this->assertSame('🔙 بازگشت', $old->text);

        // The owner-only hubs don't exist inside a reseller's own bot — guardOwner would bounce
        // them right back out — so there the button must return to the reseller panel.
        $inSubBot = AdminNav::sectionBack($reseller, 'admin:payments');
        $this->assertSame('admin:menu', $inSubBot->callback_data);
        $this->assertSame('🔙 بازگشت', $inSubBot->text);
    }

    public function test_payment_keyboard_remembers_the_real_parent_screen(): void
    {
        $tenant = Tenant::create([
            'slug' => 'ui', 'name' => 'UI', 'type' => 'seller', 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 100, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'renew',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['account_id' => 33],
        ]);

        // The keyboard is Support\PaymentKeyboard now — it is drawn by the invoice screen, the
        // mini-app and the notifier, none of which is a screen's business to own.
        PaymentKeyboard::forOrder($tenant, $order->id, 'svc:33');

        $this->assertSame('svc:33', $order->fresh()->meta['payment_back']);
    }

    /**
     * The invoice is sent with parse_mode HTML, so every tag in it has to be one Telegram knows.
     *
     * It did not have to be. The plan description ran through nl2br(), and Telegram's HTML mode
     * supports a FIXED set of tags — `<br>` is not among them, and an unknown tag does not degrade,
     * it fails the entire send with «can't parse entities». So one seller pressing Enter inside a
     * plan description made every invoice for that plan unsendable: the customer picked a location,
     * or answered the «نام اشتراک» step, and nothing arrived at all. 87 dead sends in one evening.
     *
     * Asserted as «only tags on the list», not «no <br>», because the next one will be some other
     * tag somebody reaches for out of HTML habit.
     */
    public function test_the_invoice_contains_only_markup_telegram_can_parse(): void
    {
        $tenant = Tenant::create([
            'slug' => 'inv', 'name' => 'Inv', 'type' => 'seller', 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 101]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P & Q',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
            // The real shape of the description that broke production: prose, a hard line break,
            // a run of blank lines and a separator rule at the end.
            'description' => "خط اول.\nخط دوم <b>پررنگ</b> & نه\n\n\n--------------------",
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $text = InvoiceView::text($order->fresh());

        preg_match_all('#</?([a-zA-Z][a-zA-Z0-9-]*)#', $text, $m);
        $used = array_values(array_unique(array_map('strtolower', $m[1])));
        // https://core.telegram.org/bots/api#html-style
        $supported = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'span',
            'tg-spoiler', 'tg-emoji', 'a', 'code', 'pre', 'blockquote'];

        $this->assertSame([], array_diff($used, $supported),
            'Telegram rejects the WHOLE message for one unknown tag: '.implode(', ', array_diff($used, $supported)));
        // The seller's own markup and ampersand are escaped rather than passed through, and their
        // line breaks survive as line breaks.
        $this->assertStringContainsString('&lt;b&gt;', $text);
        $this->assertStringContainsString("خط اول.\nخط دوم", $text);
        $this->assertStringNotContainsString("\n\n\n", $text, 'a wall of blank lines pushes the amount off screen');
    }

    /**
     * The habit that caused it, banned at the source.
     *
     * Every message the bot composes is read by Telegram, not by a browser, and `<br>` is the one
     * HTML reflex that produces a tag it refuses. There is no place in this codebase where nl2br is
     * the right answer: the newline already IS the line break.
     */
    public function test_no_message_turns_a_newline_into_a_br_tag(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            // Comments are stripped first, so the explanation of WHY this is banned — which has to
            // name the function to be worth reading — does not trip the guard that bans it.
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }

            $this->assertStringNotContainsString(
                'nl2br',
                $code,
                str_replace(app_path(), 'app', $file->getPathname())
                    .' calls nl2br — Telegram HTML has no <br>, and an unknown tag fails the whole send.',
            );
        }
    }

    public function test_a_card_number_must_be_sixteen_digits_that_agree_with_their_check_digit(): void
    {
        // Length alone is a shape, not a validation. Every Iranian card is ISO/IEC 7812 and carries
        // the Luhn check digit, so the mistake this actually catches is the one that costs real
        // money: a single mistyped digit, or a transposed pair, saved and then printed on every
        // card-to-card invoice the shop issues — money that leaves the customer and arrives
        // nowhere the seller can see.
        $method = new ReflectionMethod(PayCardScreen::class, 'isValidNumber');
        $method->setAccessible(true);
        $screen = app(PayCardScreen::class);

        $this->assertTrue($method->invoke($screen, '6037991234567893'), 'a well-formed card passes');
        $this->assertTrue($method->invoke($screen, '6037991122334455'));

        // Wrong length, both directions, plus separators (which saveNumber strips before it gets here).
        $this->assertFalse($method->invoke($screen, '603799123456'));
        $this->assertFalse($method->invoke($screen, '60379912345678935'));
        $this->assertFalse($method->invoke($screen, '6037-9912-3456-7893'));
        $this->assertFalse($method->invoke($screen, ''));

        // Sixteen digits and still not a card — the two mistakes people actually make.
        $this->assertFalse($method->invoke($screen, '6037991234567890'), 'one digit wrong');
        $this->assertFalse($method->invoke($screen, '6037991234567839'), 'last two transposed');
    }

    public function test_cancel_clears_every_transient_state_without_touching_profile_meta(): void
    {
        $method = new ReflectionMethod(BotHandlers::class, 'withoutTransientMeta');
        $meta = [
            'awaiting' => 'planname',
            'awaiting_payment' => 5,
            'pending_broadcast' => ['message' => 'x'],
            'pending_forward' => ['message_id' => 10],
            'plan_wizard' => ['name' => 'x'],
            'custom_wizard' => ['gb' => 50],
            'panel_node_wizard' => ['panel_id' => 3],
            'admin_note' => 'keep me',
        ];

        $this->assertSame(['admin_note' => 'keep me'], $method->invoke(null, $meta));
    }

    public function test_callback_picker_wizards_keep_their_own_cancel_destination(): void
    {
        $method = new ReflectionMethod(BotHandlers::class, 'cancelDestinationFromMeta');

        $this->assertSame('admin:discounts', $method->invoke(null, ['disc_wizard' => ['code' => 'OFF']], 'admin:menu'));
        $this->assertSame('admin:plans', $method->invoke(null, ['plan_wizard' => []], 'admin:menu'));
        $this->assertSame('admin:panels', $method->invoke(null, ['panel_wizard' => []], 'admin:menu'));
        $this->assertSame('panelloc:3', $method->invoke(null, ['panel_node_wizard' => ['panel_id' => 3]], 'admin:menu'));
        $this->assertSame('menu:buy', $method->invoke(null, ['custom_wizard' => ['gb' => 10]], 'menu:main'));
        $this->assertSame('admin:menu', $method->invoke(null, ['plan_wizard' => null], 'admin:menu'));
    }

    public function test_master_switch_still_allows_an_admin_to_recover_the_bot(): void
    {
        $tenant = Tenant::create([
            'slug' => 'off-bot', 'name' => 'Off Bot', 'type' => 'seller', 'currency' => 'IRT',
            'switches' => ['bot' => false], 'branding' => ['admin_ids' => [9001]],
        ]);
        $method = new ReflectionMethod(BotHandlers::class, 'canProcessBotUpdate');

        $this->assertTrue($method->invoke(null, $tenant, 9001));
        $this->assertFalse($method->invoke(null, $tenant, 42));
        $this->assertFalse($method->invoke(null, $tenant, null));
    }

    /**
     * The rail label map is duplicated across the bot, the admin alerts and the Filament tables;
     * a rail missing from it renders as «—» or as a raw English key in front of the seller.
     */
    public function test_every_payment_rail_has_a_persian_label(): void
    {
        $manager = app(PaymentManager::class);

        foreach (['card', 'wallet', 'gateway', 'crypto', 'nowpay', 'rcredit', 'customgw'] as $rail) {
            $this->assertSame($rail, $manager->forRail($rail)->rail(), "Rail [{$rail}] is not resolvable.");
            $this->assertArrayHasKey($rail, Payment::RAIL_LABELS, "Rail [{$rail}] has no Persian label.");
            $this->assertNotSame('—', Payment::railLabel($rail));
        }

        $this->assertSame('—', Payment::railLabel(null));
        $this->assertSame('رایگان', Payment::railLabel(null, 'رایگان'));
    }

    /** Admin screens must never surface a raw DB enum (e.g. «وضعیت: paid») to a Persian reader. */
    public function test_order_and_reseller_statuses_are_translated(): void
    {
        $order = new ReflectionMethod(BotHandlers::class, 'orderStatusLabel');
        $reseller = new ReflectionMethod(BotHandlers::class, 'resellerStatusLabel');

        foreach (['pending', 'paid', 'provisioning', 'active', 'failed', 'canceled', 'refunded'] as $status) {
            $this->assertNotSame($status, $order->invoke(null, $status), "Order status [{$status}] is untranslated.");
        }
        foreach (['pending', 'active', 'suspended'] as $status) {
            $this->assertNotSame($status, $reseller->invoke(null, $status), "Reseller status [{$status}] is untranslated.");
        }
    }

    /** The mini-app toasts `error` verbatim, so only codes the client branches on may be English. */
    public function test_mini_app_errors_are_persian_except_the_ones_the_client_branches_on(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/MiniAppController.php'));
        preg_match_all("/'error' => '([^']+)'/", $source, $matches);

        // `forbidden` and `empty_layout` are the admin menu-editor's codes: the client branches on
        // the second to say «چیدمان خالی قابل ذخیره نیست», and the first never reaches a toast at all
        // — a non-admin has no editor tab to see it in.
        $branched = ['insufficient', 'no_user', 'auth_failed', 'forbidden', 'empty_layout'];
        foreach (array_unique($matches[1]) as $message) {
            if (in_array($message, $branched, true)) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '/\p{Arabic}/u',
                $message,
                "Mini-app error [{$message}] would be shown to the user as a raw code.",
            );
        }
    }

    public function test_sales_and_hidden_menu_guards_cover_stale_callbacks(): void
    {
        $sales = new ReflectionMethod(BotHandlers::class, 'isSalesCallback');
        $menu = new ReflectionMethod(BotHandlers::class, 'menuButtonForCallback');

        foreach (['menu:buy', 'buyp:2', 'buypc:2:3', 'buypp:2:4', 'buymanual', 'cat:3', 'plan:4', 'loc:4:5', 'custom:start', 'customrand', 'customloc:8'] as $callback) {
            $this->assertTrue($sales->invoke(null, $callback), "Callback [{$callback}] must be blocked when sales are off.");
        }
        $this->assertFalse($sales->invoke(null, 'menu:wallet'));
        $this->assertSame('wallet', $menu->invoke(null, 'menu:wallet'));
        $this->assertSame('lottery', $menu->invoke(null, 'menu:lottery'));
        $this->assertNull($menu->invoke(null, 'svc:10'));
    }

    // ── the design system (App\Support\Ui) ──────────────────────────────

    /**
     * Button colour has to keep meaning something.
     *
     * Telegram offers three styles and the bot uses all three, but they were written as bare string
     * literals scattered over eleven files — so nothing said what "danger" was for, and nothing
     * stopped the next one being "warning" (which Telegram silently ignores, leaving an unstyled
     * button and no error anywhere). Ui::PRIMARY/CONFIRM/DESTRUCTIVE name the three, and this
     * insists they are what gets used.
     */
    public function test_button_styles_come_from_the_named_vocabulary(): void
    {
        $offenders = [];
        foreach ($this->handlerFiles() as $file) {
            foreach (file($file) as $n => $line) {
                if (! preg_match('/style:\s*(.+?)[,)]/', $line, $m)) {
                    continue;
                }
                $expr = trim($m[1]);
                // A literal style string is the thing being outlawed; anything going through Ui::,
                // MainMenuLayout (the seller's own per-button choice) or a variable is fine.
                if (preg_match("/'(danger|success|primary|warning|secondary)'/", $expr)) {
                    $offenders[] = basename($file).':'.($n + 1).' — '.$expr;
                }
            }
        }

        $this->assertSame([], $offenders, "Use Ui::PRIMARY / Ui::CONFIRM / Ui::DESTRUCTIVE:\n".implode("\n", $offenders));
    }

    /**
     * At most one blue button per KEYBOARD.
     *
     * PRIMARY means "the one thing this screen is for". Two of them is the same as none — the eye has
     * no single place to land — and it is easy to add one without noticing the screen already had one.
     *
     * Counted per `new InlineKeyboardMarkup`, not per method, because one method routinely builds
     * several mutually exclusive screens: pay() has three (paid / gateway hand-off / card-to-card) and
     * each rightly has its own primary. Per-method counting flagged that as a fault, which is the test
     * being too coarse rather than the screens being wrong.
     */
    public function test_no_keyboard_has_two_primary_buttons(): void
    {
        $offenders = [];
        $seen = 0;
        foreach ($this->handlerFiles() as $file) {
            $source = file_get_contents($file);
            preg_match_all('/\n    (?:protected|public|private) (?:static )?function (\w+)/', $source, $m, PREG_OFFSET_CAPTURE);
            $starts = [];
            foreach ($m[1] as $i => [$name, $_]) {
                $starts[] = [$m[0][$i][1], $name];
            }
            foreach ($starts as $i => [$offset, $name]) {
                $body = substr($source, $offset, ($starts[$i + 1][0] ?? strlen($source)) - $offset);
                // Each chunk from one keyboard's construction up to the next one is a single screen.
                foreach (array_slice(explode('new InlineKeyboardMarkup', $body), 1) as $k => $keyboard) {
                    $seen++;
                    $count = preg_match_all('/style:\s*Ui::PRIMARY/', $keyboard);
                    if ($count > 1) {
                        $offenders[] = "{$name}() keyboard #".($k + 1)." has {$count} primary buttons";
                    }
                }
            }
        }

        $this->assertGreaterThan(300, $seen, 'the scan no longer recognises how a keyboard is built');
        $this->assertSame([], $offenders, implode("\n", $offenders));
    }

    /**
     * A screen that emphasises anything must be sent with parse_mode, or the customer reads the
     * markup instead of the emphasis.
     *
     * This is the failure mode of adding `<b>` to a message that was previously plain: nothing
     * throws, Telegram just delivers "<b>200,000 تومان</b>" to the buyer. The pre-invoice, both
     * insufficient-balance screens and the gateway hand-off all gained emphasis, and all four are
     * built by helpers whose callers had to be updated to match.
     */
    public function test_messages_with_markup_declare_a_parse_mode(): void
    {
        $offenders = [];
        foreach ($this->handlerFiles() as $file) {
            $source = file_get_contents($file);
            // Each editMessageText/sendMessage call, as a chunk up to its closing paren.
            preg_match_all('/(editMessageText|sendMessage)\((?:[^()]|\([^()]*(?:\([^()]*\)[^()]*)*\))*\)/s', $source, $calls);
            foreach ($calls[0] as $call) {
                $hasMarkup = (bool) preg_match('/<\/(b|code|i|u|a|pre)>/', $call);
                if ($hasMarkup && ! str_contains($call, 'parse_mode')) {
                    $offenders[] = basename($file).': '.mb_substr(preg_replace('/\s+/', ' ', $call), 0, 90);
                }
            }
        }

        $this->assertSame([], $offenders, "Markup with no parse_mode — the customer sees the tags:\n".implode("\n", $offenders));
    }

    /**
     * One rule width, everywhere.
     *
     * Every screen title is followed by the same horizontal rule, and it only reads as a rule while
     * they all match — a 12 next to a 14 just looks broken. Ui::RULE is the single definition; this
     * catches a hand-typed one drifting back in.
     */
    public function test_every_header_rule_is_the_same_width(): void
    {
        $widths = [];
        foreach (array_merge($this->handlerFiles(), [app_path('Support/BotText.php'), app_path('Support/Ui.php')]) as $file) {
            preg_match_all('/━+/u', file_get_contents($file), $m);
            foreach ($m[0] as $rule) {
                $widths[mb_strlen($rule)] = true;
            }
        }

        $this->assertSame([mb_strlen(Ui::RULE)], array_keys($widths), 'header rules must all be Ui::RULE wide');
    }

    /** @return list<string> every file that builds bot UI. */
    private function handlerFiles(): array
    {
        return $this->botSourceFiles();
    }

    /**
     * BotHandlers composes no traits, and must not start again.
     *
     * This used to check that every `use SomeHandlers;` named a file that exists — worth a test
     * because of how the alternative failed: a missing trait does not raise «trait not found», the
     * autoloader keeps looking and the process dies with «Allowed memory size exhausted» pointing at
     * a random line. That cost real time during the split.
     *
     * There are no traits left. The assertion is inverted rather than deleted, because the shape it
     * was defending against is exactly what a future extraction would reach for: a `use XHandlers;`
     * here means behaviour has started collecting in the wiring again, which is the thing forty
     * traits and 15 000 lines were spent undoing.
     */
    public function test_bot_handlers_composes_no_traits(): void
    {
        preg_match_all('/^    use ([A-Z][A-Za-z0-9]*);$/m', file_get_contents(app_path('Bot/BotHandlers.php')), $m);

        $this->assertSame([], $m[1],
            'BotHandlers is the wiring, not a place to put behaviour — these belong in a Screen or in Support: '
            .implode(', ', $m[1]));
    }

    /**
     * Every class a Screen calls statically is imported by that Screen.
     *
     * The Screens sit in one namespace, so an unimported `AuditLog::record(...)` does not fail to
     * compile — it resolves to `App\Bot\Screens\AuditLog`, a class that does not exist, and throws
     * the moment that line runs. Which line runs matters: the constructor of a screen is fine, the
     * seldom-pressed toggle three menus down is not, and a suite can be entirely green with four of
     * these in it. Four is not hypothetical — that is how many this found the first time it ran,
     * left behind by a split whose import lists were written by hand.
     *
     * Docblock mentions are deliberately excluded. A class named in prose is not a call.
     */
    public function test_every_screen_imports_what_it_calls(): void
    {
        // No allow-list of «classes we know about». In a namespaced file EVERY unqualified name
        // resolves LOCALLY, whoever owns the real class — so an unimported `DB::transaction(...)` is
        // App\Bot\Screens\DB and just as broken as an unimported model. Two earlier versions of this
        // guard kept a map built from app/ and skipped anything not in it, which made every framework
        // class invisible to them; the second also left that map undefined after an edit, so
        // `isset($known[...])` was false for everything and the guard passed on every file it read.
        //
        // A name is fine if it is imported, or if it is a sibling file in this file's own directory.
        // Nothing else needs to be known, which is the point: there is no map left to get wrong.
        $missing = [];
        // Kernel too, and for the same reason: BotScreen::source() shipped with `App\Models\
        // OfferCode` imported for a class that lives in App\Support, so it resolved to nothing and
        // threw for every reseller reading a parent's catalogue. Namespace does not matter — what
        // matters is that PHP resolves an unimported name locally and finds out at run time.
        // Tests are swept too. `app(CancelRouter::class)` in an unimported test file resolves to
        // Tests\Feature\CancelRouter and throws — which happened here, in this very file, one commit
        // after the guard was written. A guard that does not read the file it lives in is a guard
        // with a blind spot exactly where its author is working.
        $files = array_merge(
            glob(base_path('app/Bot/Screens/*.php')) ?: [],
            glob(base_path('app/Bot/Kernel/*.php')) ?: [],
            glob(base_path('app/Bot/Concerns/*.php')) ?: [],
            glob(base_path('app/Support/*.php')) ?: [],
            glob(base_path('tests/Feature/*.php')) ?: [],
        );
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            // Strip docblocks, line comments AND string literals first. Prose naming a class is not
            // a call to it, and neither is a string: `'MassCreditScreen::index' => 'finance'` is a
            // guard's lookup key, not code. Without this the sweep reported thirty findings of which
            // every one was a quoted name — a guard that cries wolf gets muted, which costs more than
            // the guard was worth.
            $code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $source) ?? $source;
            // Deliberately the simple pattern rather than one that honours backslash escapes: the
            // careful version backtracks catastrophically on a thousand-line file, preg_replace
            // returns null, and `?? $code` hands back the UNSTRIPPED source — a silent no-op that
            // looked exactly like thirty real findings. An escaped quote inside a literal would leak
            // a name through here; that is a false positive I would see, not a miss I would not.
            $code = preg_replace(["#'[^'\n]*'#", '#"[^"\n]*"#'], "''", $code) ?? $code;

            // An ALIAS is the name in scope, not the tail of the path: `use …\Collection as
            // EloquentCollection` puts EloquentCollection in scope and nothing called Collection.
            // Reading only the tail reported that file as broken when it was correct.
            $imported = [];
            preg_match_all('/use ([\w\\\\]+)(?:\s+as\s+(\w+))?;/', $code, $uses, PREG_SET_ORDER);
            foreach ($uses as $use) {
                $imported[] = $use[2] ?? substr((string) strrchr('\\'.$use[1], '\\'), 1);
            }
            $imported[] = basename($file, '.php');

            // Static calls, instantiations, type hints, AND catch clauses. The catch is the worst of
            // the four, because it does not crash: `catch (Throwable $e)` in a file that never
            // imported Throwable catches App\Bot\Screens\Throwable, which nothing ever throws, so
            // the block silently stops catching and the error the code was written to swallow escapes
            // to the customer instead. That shipped in UserAdminScreen::saveWallet, where the message
            // it should have shown was «موجودی برای کسر کافی نیست».
            //
            // Static calls, instantiations, AND type hints. The hint is the one that keeps being
            // missed, because it reads like documentation and fails like a call: a shim written as
            // `(Nutgram $bot, Tenant $tenant, BotUser $admin)` in a file that never imported BotUser
            // declares a parameter of type App\Bot\Concerns\BotUser, and every caller gets a
            // TypeError against a class that does not exist. Three separate times in one migration.
            preg_match_all('/(?<![\\\\\w$>])([A-Z]\w+)::/', $code, $calls);
            preg_match_all('/\bnew ([A-Z]\w+)\s*\(/', $code, $news);
            preg_match_all('/(?:function \w+|function)\s*\(([^)]*)\)/', $code, $params);
            preg_match_all('/catch\s*\(\s*([\w|\\\\ ]+?)\s*[$)]/', $code, $catches);
            $hinted = [];
            foreach ($params[1] as $list) {
                preg_match_all('/(?<![\\\\\w])\??([A-Z]\w+)\s+[&.]*\$/', $list, $h);
                $hinted = array_merge($hinted, $h[1]);
            }

            $caught = [];
            foreach ($catches[1] as $list) {
                foreach (explode('|', $list) as $one) {
                    $one = trim($one);
                    if ($one !== '' && $one[0] !== '\\' && ctype_upper($one[0])) {
                        $caught[] = $one;
                    }
                }
            }

            foreach (array_unique(array_merge($calls[1], $news[1], $hinted, $caught)) as $class) {
                if (in_array($class, $imported, true)) {
                    continue;
                }

                // A sibling in this file's OWN directory needs no import — same namespace, genuinely
                // resolvable. That is the only exemption; a name that is neither imported nor a
                // sibling resolves locally to nothing, whoever owns the real class.
                if (is_file(dirname($file).'/'.$class.'.php')) {
                    continue;
                }

                $missing[] = basename($file, '.php').": {$class}";
            }
        }

        $this->assertSame([], array_values(array_unique($missing)),
            'These resolve into their own namespace and are fatal the moment the line runs: '.implode(', ', $missing));
    }

    /**
     * Every Screen actually loads.
     *
     * A screen method that shadows a BotScreen method with a different signature is rejected by PHP
     * at CLASS LOAD, not at the call — so the failure is not «that button is broken», it is «any code
     * path that mentions this class dies». And it hides completely until something loads the class:
     * BulkPriceScreen shipped with an `ask()` that shadowed the base for several commits, fatal from
     * the moment anyone opened bulk repricing, and no test touched it. It surfaced only when
     * CancelRouter imported the class for an unrelated reason.
     *
     * Checked in a SUBPROCESS, because the failure is a fatal: calling class_exists() in-process on
     * a screen that cannot load takes the test runner down with it and reports nothing. A separate
     * php -r exits non-zero instead, so the guard can name the screen rather than dying beside it.
     */
    public function test_every_screen_class_loads(): void
    {
        $broken = [];

        foreach (glob(base_path('app/Bot/Screens/*.php')) ?: [] as $file) {
            $class = 'App\\Bot\\Screens\\'.basename($file, '.php');
            $probe = sprintf(
                'php -r %s 2>/dev/null',
                escapeshellarg("require '".base_path('vendor/autoload.php')."'; class_exists('".addslashes($class)."') or exit(1);"),
            );
            exec($probe, $out, $code);
            if ($code !== 0) {
                $broken[] = basename($file, '.php');
            }
        }

        $this->assertSame([], $broken, 'these screens cannot even be loaded: '.implode(', ', $broken));
    }
}
