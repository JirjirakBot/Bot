<?php

namespace Tests\Feature;

use App\Support\MiniAppPalette;
use Tests\TestCase;

/**
 * The mini-app's interface rules, pinned so they cannot rot back.
 *
 * Everything here was a real defect found by measuring rather than looking — a contrast ratio, a font
 * size and a tap target all look fine in a screenshot and are wrong on a phone.
 *
 * Since the rebuild the interface is generated from a design system:
 * tokens in resources/css/miniapp-tokens.css (light AND dark), components in
 * resources/js/miniapp-v2/components.js + resources/css/miniapp-components.css (from the design
 * component sets, measured into tests/fixtures/miniapp/), the runtime in
 * resources/js/miniapp-v2/app.js and one file per flow (flow-*.js). The rules below are the same
 * rules as before, asked of those files.
 */
class MiniAppUiTest extends TestCase
{
    private function tokens(): string
    {
        return file_get_contents(resource_path('css/miniapp-tokens.css'));
    }

    /** One theme's block of the token sheet: `:root {` (light) or `:root[data-theme="dark"] {`. */
    private function theme(string $which): string
    {
        $css = $this->tokens();
        $start = $which === 'dark' ? strpos($css, ':root[data-theme="dark"] {') : strpos($css, ':root {');
        $this->assertNotFalse($start, "the {$which} token block is gone");

        return substr($css, $start, strpos($css, '}', $start) - $start);
    }

    /** @return list<string> every flow file of the app */
    private function flows(): array
    {
        $files = glob(resource_path('js/miniapp-v2/flow-*.js')) ?: [];
        $this->assertNotEmpty($files, 'no flow files — the app has no screens');

        return $files;
    }

    private function appSource(): string
    {
        return implode("\n", array_map('file_get_contents', array_merge([resource_path('js/miniapp-v2/app.js')], $this->flows())));
    }

    /** The design component sets as the generator measured them (variant name → root size, …). */
    private function gallery(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/miniapp/gallery.json')), true);
    }

    /** WCAG relative luminance. */
    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channel = function (float $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((float) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((float) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((float) hexdec(substr($hex, 4, 2)));
    }

    private function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private function token(string $name, string $theme = 'light'): string
    {
        preg_match('/--'.preg_quote($name, '/').':\s*(#[0-9a-fA-F]{6})/', $this->theme($theme), $m);
        $this->assertNotEmpty($m, "the --{$name} token is gone from the {$theme} theme");

        return $m[1];
    }

    /**
     * Every neutral text colour on every ground it is drawn on, and every tinted ground with the
     * status colour it carries («فعال» on mint, «رو به پایان» on cream, «منقضی» on rose) — in both
     * themes, since the dark one is a separate set of values that can drift on its own.
     */
    public function test_every_text_colour_meets_aa_on_every_surface_it_is_drawn_on(): void
    {
        foreach (['light', 'dark'] as $theme) {
            $grounds = ['jk-canvas', 'jk-surface', 'jk-lavender', 'jk-mint', 'jk-cream', 'jk-peach', 'jk-rose', 'jk-sky', 'jk-disabled'];
            foreach (['jk-ink', 'jk-muted'] as $text) {
                foreach ($grounds as $ground) {
                    $ratio = $this->contrast($this->token($text, $theme), $this->token($ground, $theme));
                    $this->assertGreaterThanOrEqual(4.5, round($ratio, 2), "{$theme}: --{$text} on --{$ground} is {$ratio}:1, below AA for normal text");
                }
            }

            $pairs = [
                ['jk-green', 'jk-mint'], ['jk-green-strong', 'jk-mint'], ['jk-amber', 'jk-cream'],
                ['jk-red', 'jk-rose'], ['jk-primary', 'jk-lavender'], ['jk-primary', 'jk-surface'],
                ['jk-on-primary', 'jk-primary'], ['jk-muted', 'jk-disabled'],
            ];
            foreach ($pairs as [$text, $ground]) {
                $ratio = $this->contrast($this->token($text, $theme), $this->token($ground, $theme));
                $this->assertGreaterThanOrEqual(4.5, round($ratio, 2), "{$theme}: --{$text} on --{$ground} is {$ratio}:1, below AA for normal text");
            }
        }
    }

    /**
     * Under 16px, iOS zooms the whole viewport when an input takes focus — inside a Telegram Mini App
     * a full-screen lurch. Every field a customer types into takes the input type ramp, which is 16px.
     */
    public function test_nothing_a_customer_types_into_is_small_enough_to_zoom_ios(): void
    {
        preg_match('/--jk-text-input:\s*\d+\s+(\d+)px/', $this->tokens(), $m);
        $this->assertNotEmpty($m, 'the input type ramp is gone');
        $this->assertGreaterThanOrEqual(16, (int) $m[1], 'the input ramp is small enough to trigger iOS zoom');
        $this->assertMatchesRegularExpression('/\.jk-input\s*\{[^}]*font:\s*var\(--jk-text-input\)/', file_get_contents(resource_path('css/miniapp-v2.css')));

        $offenders = [];
        foreach ($this->flows() as $file) {
            // Real tags only — a bare `<input>` is a code comment talking about one.
            preg_match_all('/<(input|textarea)\s[^>]*>/', file_get_contents($file), $fields);
            foreach ($fields[0] as $field) {
                if (! str_contains($field, 'type="file"') && ! str_contains($field, 'type="hidden"') && ! str_contains($field, 'jk-input')) {
                    $offenders[] = basename($file).': '.mb_substr($field, 0, 90);
                }
            }
        }
        $this->assertSame([], $offenders, "a field outside the 16px input class:\n  ".implode("\n  ", $offenders));
    }

    /** 44px is the floor for anything a thumb lands on — measured on the components as design draws them. */
    public function test_the_small_controls_still_meet_the_touch_target_floor(): void
    {
        $tappable = ['Button', 'Chip', 'FilterChip', 'WalletChip', 'Segment', 'ListItem', 'PaymentMethod', 'PlanOption',
            'LocationCard', 'ActionCircle', 'ActionTile', 'MenuChip', 'FaqItem', 'MoveButton', 'TabBar'];
        $seen = [];
        foreach ($this->gallery() as $variant) {
            if (! in_array($variant['component'], $tappable, true)) {
                continue;
            }
            $seen[$variant['component']] = true;
            $this->assertGreaterThanOrEqual(44, (int) round($variant['h']), "{$variant['component']} [{$variant['variant']}] is {$variant['h']}px tall");
        }
        $this->assertSame($tappable, array_values(array_intersect($tappable, array_keys($seen))), 'a tappable component left the design system');

        // The icon-only controls inside components: the header's back tile, the sheet's close, the emoji keys.
        $js = file_get_contents(resource_path('js/miniapp-v2/components.js'));
        foreach (['IconBox', 'Close'] as $layer) {
            $this->assertStringContainsString('data-l="'.$layer.'"', $js, "the {$layer} control is gone");
        }
        $css = file_get_contents(resource_path('css/miniapp-components.css'));
        $this->assertMatchesRegularExpression('/height:44px[^}]*width:44px|width:44px[^}]*height:44px/', $css);
    }

    /**
     * An emoji cannot be recoloured by a token, renders as a different picture on every platform,
     * and is announced by its CLDR name. The app has its own SVG set — a control labelled with one
     * has escaped it.
     */
    public function test_no_control_is_drawn_with_an_emoji(): void
    {
        $offenders = [];
        foreach ($this->flows() as $file) {
            preg_match_all("/JK\.btn\(\s*(['\"`])(.*?)\1/su", file_get_contents($file), $labels);
            foreach ($labels[2] as $label) {
                if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $label, $m)) {
                    $offenders[] = basename($file).": {$m[0]} in «{$label}»";
                }
            }
        }

        $this->assertSame([], $offenders, "emoji used as a control:\n  ".implode("\n  ", $offenders));
    }

    /** The button-colour picker must not distinguish its options by colour alone. */
    public function test_the_colour_picker_does_not_rely_on_colour_alone(): void
    {
        $swatches = array_filter($this->gallery(), fn ($v) => $v['component'] === 'ColorSwatch');
        $this->assertNotEmpty($swatches, 'the colour swatch is gone');
        $labels = array_unique(array_map(fn ($v) => implode(' ', array_filter($v['params'], 'is_string')), $swatches));
        foreach (['پیش‌فرض', 'آبی', 'سبز', 'قرمز'] as $label) {
            $this->assertNotEmpty(array_filter($labels, fn ($l) => str_contains($l, $label)), "the colour swatch «{$label}» has no text label");
        }
    }

    /** Five is the ceiling for the bottom bar, in every variant (a crypto shop swaps a tab, it never adds one). */
    public function test_the_bottom_bar_offers_no_more_than_five_destinations(): void
    {
        $js = file_get_contents(resource_path('js/miniapp-v2/components.js'));
        preg_match('/C\.TabBar = \(\(\) => \{ const V = \{(.*?)\n  \};/s', $js, $bar);
        $this->assertNotEmpty($bar, 'the tab bar component is gone');

        foreach (explode("\n", trim($bar[1])) as $variant) {
            $this->assertLessThanOrEqual(5, substr_count($variant, 'data-l="Tab/'), 'a six-up bar is where the labels start truncating');
        }
    }

    /** A label nobody can read is not a label: the tab labels use the Micro ramp, never below 11px. */
    public function test_the_tab_labels_are_big_enough_to_read(): void
    {
        $bar = json_decode((string) file_get_contents(base_path('tests/fixtures/miniapp/components/TabBar.json')), true);
        // The labels inside each «Tab/…» layer; the unread counter is a badge, not a label.
        $styles = $bar['globalVars']['styles'] ?? [];
        $sizes = [];
        $walk = function (array $node, bool $inTab) use (&$walk, &$sizes, $styles): void {
            if (($node['name'] ?? '') === 'UnreadBadge') {
                return;
            }
            $inTab = $inTab || str_starts_with((string) ($node['name'] ?? ''), 'Tab/');
            if ($inTab && ($node['type'] ?? '') === 'TEXT') {
                $style = is_string($node['textStyle'] ?? null) ? ($styles[$node['textStyle']] ?? []) : ($node['textStyle'] ?? []);
                $sizes[] = (int) ($style['fontSize'] ?? 0);
            }
            foreach ($node['children'] ?? [] as $child) {
                $walk($child, $inTab);
            }
        };
        foreach ($bar['nodes'] ?? [] as $node) {
            $walk($node, false);
        }
        $this->assertNotEmpty($sizes, 'the tab bar measurement is gone');
        $this->assertGreaterThanOrEqual(11, min($sizes), 'the tab labels are below the readable floor');
    }

    /** The active tab must not be carried by colour alone: it is announced as the current page. */
    public function test_the_active_tab_says_it_is_current(): void
    {
        $app = file_get_contents(resource_path('js/miniapp-v2/app.js'));
        $this->assertMatchesRegularExpression("/setAttribute\('aria-current', 'page'\)/", $app, 'the active tab must announce itself');
        $this->assertStringContainsString('data-l^="Tab/"', $app);
    }

    /** The page carries no per-shop accent: one design system, and the storefront keeps the palette. */
    public function test_the_mini_app_ignores_the_shop_colour_setting(): void
    {
        $this->assertStringNotContainsString('$accent', file_get_contents(resource_path('views/miniapp.blade.php')));
        $this->assertStringNotContainsString('MiniAppPalette', file_get_contents(app_path('Http/Controllers/MiniAppController.php')));
    }

    /**
     * The palette now dresses the WEB STOREFRONT (the mini app is one fixed design), and its CTA is
     * still a filled accent button: five of the nine palettes put white below AA there — amber at
     * 2.15:1. The foreground is chosen per accent in PHP; this asserts that promise.
     */
    public function test_every_storefront_palette_gets_a_readable_foreground_on_its_accent(): void
    {
        foreach (MiniAppPalette::PALETTES as $key => $palette) {
            $accent = $palette['accent'];
            $on = MiniAppPalette::onAccent($accent);

            $this->assertGreaterThanOrEqual(
                4.5,
                round($this->contrast($on, $accent), 2),
                "the «{$key}» palette has no readable foreground on {$accent}",
            );
        }
    }

    /**
     * Status must never inherit the brand colour: «فعال», «رو به پایان» and «منقضی» are their own
     * tokens in both themes, so no theme change can make two of them the same colour.
     */
    public function test_status_colours_are_their_own_tokens(): void
    {
        foreach (['light', 'dark'] as $theme) {
            $status = array_map(fn ($t) => strtolower($this->token($t, $theme)), ['jk-green', 'jk-amber', 'jk-red']);
            $this->assertCount(3, array_unique($status), "{$theme}: two status colours are the same");
            $this->assertNotContains(strtolower($this->token('jk-primary', $theme)), $status, "{$theme}: a status colour is the brand colour");
        }
    }

    /**
     * Every route the app navigates to is registered.
     *
     * The old page booted to a blank white screen once because a cleanup deleted a function it still
     * called; here the same failure is a link to a route nobody registered — a tap that leads nowhere.
     */
    public function test_every_route_the_app_navigates_to_is_registered(): void
    {
        $js = $this->appSource();
        // Registered directly, or through a flow's thin wrapper of JK.route (`route(…)` in the admin
        // flow, `K.sheetRoute(…)` for the sheets over the service page).
        preg_match_all("/(?:JK\.route|(?<![.\w])route|sheetRoute)\(\s*'([\w-]+)'/", $js, $defined);
        $defined = array_unique($defined[1]);
        $this->assertNotEmpty($defined);

        preg_match_all("/(?:JK\.(?:go|replace|root)\(\s*'|JK\.go_\(\s*'|\b(?:go|root):\s*')([\w-]+)'/", $js, $used);
        $missing = array_values(array_diff(array_unique($used[1]), $defined, ['back']));
        $this->assertSame([], $missing, 'navigates to an unregistered route: '.implode(', ', $missing));

        foreach (['home', 'loading', 'offline', 'phone', 'outside'] as $critical) {
            $this->assertContains($critical, $defined, "the «{$critical}» screen is gone — the app boots into nothing without it");
        }
        foreach (['JK.boot = ', 'JK.api = ', 'JK.route = ', 'JK.sheet = '] as $runtime) {
            $this->assertStringContainsString($runtime, $js, "{$runtime} is gone from the runtime");
        }
    }

    /**
     * Nothing may write a fixed colour onto the primary: a fill with `--jk-primary` beside a literal
     * text colour breaks in dark mode, where the primary turns light and its text turns dark.
     */
    public function test_nothing_writes_a_fixed_colour_onto_the_accent(): void
    {
        $offenders = [];
        $sources = ['miniapp-v2.css' => file_get_contents(resource_path('css/miniapp-v2.css'))];
        foreach ($this->flows() as $file) {
            $sources[basename($file)] = file_get_contents($file);
        }
        foreach ($sources as $where => $source) {
            foreach (explode("\n", $source) as $i => $line) {
                if (preg_match('/background:\s*var\(--jk-primary\)/', $line) && preg_match('/(?<!-)color:\s*(#[0-9a-fA-F]{3,6}|white)/', $line, $m)) {
                    $offenders[] = "{$where} line ".($i + 1).": {$m[0]}";
                }
            }
        }

        $this->assertSame([], $offenders, "a literal colour on the primary:\n  ".implode("\n  ", $offenders));
    }

    /**
     * Reordering the customer menu must not require a drag (WCAG 2.2 «Dragging Movements»): the button
     * sheet carries explicit move controls in all four directions, each with a spoken name.
     */
    public function test_the_menu_editor_can_be_used_without_dragging(): void
    {
        $editor = file_get_contents(resource_path('js/miniapp-v2/flow-account.js'));

        $this->assertStringContainsString('menu-move', $editor, 'the non-drag move action is gone');
        $this->assertStringContainsString('data-act="menu-move" data-dir="', $editor, 'the move controls must carry their direction');
        foreach (['up', 'down', 'start', 'end'] as $direction) {
            $this->assertMatchesRegularExpression("/dir === '{$direction}'/", $editor, "the «{$direction}» move is not handled, so that direction needs a drag");
        }
        $this->assertStringContainsString('aria-label', $editor, 'the icon-led move controls must say what they do');
    }

    /** The served files are committed copies (no build step), so each must equal its source. */
    public function test_the_built_stylesheet_is_not_stale(): void
    {
        $pairs = [
            'css/miniapp-tokens.css' => resource_path('css/miniapp-tokens.css'),
            'css/miniapp-components.css' => resource_path('css/miniapp-components.css'),
            'css/miniapp-v2.css' => resource_path('css/miniapp-v2.css'),
            'css/miniapp-look.css' => resource_path('css/miniapp-look.css'),
        ];
        foreach (glob(resource_path('js/miniapp-v2/*.js')) ?: [] as $script) {
            $pairs['js/miniapp-v2/'.basename($script)] = $script;
        }
        foreach ($pairs as $public => $source) {
            $this->assertFileExists(public_path($public), "{$public} is not published — copy the file from resources/ to public/");
            $this->assertSame(md5_file($source), md5_file(public_path($public)), "{$public} is stale — copy the file from resources/ to public/");
        }
    }

    /**
     * The design's art ships with the page: the flat illustrations the components reference exist,
     * and nothing points at a temporary export URL.
     */
    public function test_the_mascot_illustrations_are_shipped_with_the_page(): void
    {
        preg_match_all('/A\(p\["Art"\]\|\|"([a-z-]+)"|A\("([a-z-]+)"/', file_get_contents(resource_path('js/miniapp-v2/components.js')), $m);
        $names = array_unique(array_filter(array_merge($m[1], $m[2])));
        $this->assertNotEmpty($names);
        foreach (['welcome', 'wallet', 'gift', 'support', 'error', 'success', 'empty', 'lock', 'mark', ...$names] as $art) {
            $file = public_path("img/miniapp/v2/{$art}.svg");
            $this->assertFileExists($file);
            $this->assertGreaterThan(500, filesize($file), "{$art}.svg is empty");
        }

        // The server pictures travel inside icons.js; an empty map draws every location card blank.
        $icons = file_get_contents(resource_path('js/miniapp-v2/icons.js'));
        foreach (['Germany', 'Netherlands', 'Global'] as $server) {
            $this->assertMatchesRegularExpression('/JK_SERVERS=\{.*"'.$server.'":"<path/s', $icons, "the {$server} server picture is missing from icons.js");
        }
    }
}
