<?php

namespace App\Support;

use App\Models\Tenant;

final class MainMenuLayout
{
    /** @var array<string, string> */
    public const BUTTONS = [
        'buy' => '🛒 خرید سرویس',
        'trial' => '🎁 تست رایگان',
        'services' => '📦 سرویس‌های من',
        'wallet' => '👛 کیف پول',
        'invite' => '👥 دعوت دوستان',
        'support' => '🆘 پشتیبانی',
        'lottery' => '🎰 گردونه شانس',
        // The customer's own card: numeric id, purchase history, wallet transactions, invite link, and
        // the doors that are not worth a main-menu button (reseller application, the raffle).
        'account' => '👤 حساب کاربری',
        'help' => '📚 راهنما',
        'miniapp' => '🚀 مینی‌اپ',
        // «🧾 سوابق خرید» and «🤝 درخواست نمایندگی» are no longer menu buttons: both live inside
        // «👤 حساب کاربری» (AccountScreen). An approved reseller still reaches their own panel through
        // a role entry HomeScreen draws outside the layout, the way the admin button is drawn.
        // «🛍 سرویس‌های آماده» — the ready (stock-pool) configs, one tap from the menu instead of two. The
        // same shelf «خرید سرویس» still opens beside its servers; this is a second door, not a move.
        // Drawn only while the shop has a product this customer may buy (HomeScreen), and OFF until
        // the seller turns it on — see DEFAULT_HIDDEN.
        'store' => '🛍 سرویس‌های آماده',
    ];

    /**
     * Buttons that ship switched OFF, so that a deploy does not rearrange a menu nobody touched.
     *
     * Every other button arrives on, because each one is a feature the shop already offered and the
     * button is the only way to reach it. «🛍 سرویس‌های آماده» is not: the store it opens has always
     * been reachable from «خرید سرویس», and turning a second door on in every shop at once would put a
     * new button above thousands of customers in shops that never asked for one. «🚀 مینی‌اپ» is off
     * too: the chat's own menu button already opens the mini app, so a main-menu copy is a second
     * door the seller may add, not one to ship.
     *
     * Applied when the id first enters a layout — the moment normalize() appends it — and never again:
     * from then on the id sits in the layout's rows and its on/off is whatever `hidden` says, so the
     * seller's own choice is what persists.
     */
    public const DEFAULT_HIDDEN = ['store', 'miniapp'];

    /**
     * Buttons a menu row may hold: one, or a pair. Three in a row made each label too narrow to read on
     * a phone and it was ruled out; the editor offers «تکی» or «دوتایی».
     */
    public const PER_ROW = 2;

    /**
     * Shop switch: does «خرید سرویس» still list the product shelf beside the servers? Default ON.
     *
     * «کسایی که میخان فقط توی منوی اصلی باشه دیگه توی خرید سرویس نشون نده»: with the main-menu
     * shortcut on, a seller may want the shelf behind that door only. See storeInBuy() for why the
     * switch alone does not decide it.
     */
    public const STORE_IN_BUY = 'store_in_buy';

    /**
     * Should «خرید سرویس» show the product shelf for this shop?
     *
     * Yes unless the seller turned STORE_IN_BUY off — AND the main-menu «🛍 سرویس‌های آماده» is
     * actually showing. Switching the shelf out of «خرید سرویس» while its only other door is closed
     * would leave the products unreachable from anywhere; so the moment the shortcut goes off, the
     * shelf comes back here by itself, whatever the switch says.
     */
    public static function storeInBuy(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, self::STORE_IN_BUY)
            || ! self::isVisible(self::forTenant($tenant), 'store');
    }

    /**
     * Every button this shop has, named the way this shop names it.
     *
     * The one label lookup every renderer should use. A bare `BUTTONS[$id]` draws «c_1» for a custom
     * button — or nothing at all, which is how the reply keyboard silently dropped them — and now
     * also ignores the shop's own wording for the built-ins (MenuLabels).
     */
    public static function buttonsFor(?Tenant $tenant): array
    {
        return array_merge(self::BUTTONS, MenuLabels::of($tenant), CustomMenuButtons::labels($tenant));
    }

    /**
     * May this shop's layout contain this id — built-in, or one of its own buttons?
     *
     * The guard every layout ACTION needs, and the one the editor did not have. Its screens each
     * checked `isset(BUTTONS[$id])`, which is the registry of built-ins only — so a shop's own
     * «کانال ما» was drawn in the preview by buttonsFor() above and then refused by every control on
     * it («این دکمه از یک پیام قدیمی است»), while both the layout screen and «دکمه‌های دلخواه» told
     * the seller custom buttons move like any other.
     *
     * Still a closed check, not an open one: an id that is neither a built-in nor one of THIS
     * tenant's custom buttons is refused, which is what keeps a value out of tenant JSON from
     * reaching a keyboard. See CustomMenuButtons.
     */
    public static function allows(?Tenant $tenant, string $id): bool
    {
        return isset(self::BUTTONS[$id]) || in_array($id, CustomMenuButtons::ids($tenant), true);
    }

    /** Is this one of the shop's own buttons rather than one the bot ships with? */
    public static function isCustom(string $id): bool
    {
        return str_starts_with($id, CustomMenuButtons::PREFIX);
    }

    public const STYLE_LABELS = [
        'default' => '⚪ پیش‌فرض',
        'primary' => '🔵 آبی',
        'success' => '🟢 سبز',
        'danger' => '🔴 قرمز',
    ];

    /** @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>} */
    public static function defaults(): array
    {
        return [
            'rows' => [
                ['buy'],
                ['trial'],
                ['services', 'wallet'],
                ['invite', 'support'],
                ['lottery'],
                ['help'],
                ['account'],
                ['miniapp'],
                ['store'],
            ],
            'styles' => [],
            'hidden' => self::DEFAULT_HIDDEN,
        ];
    }

    /**
     * The arrangement every shop had before the menu redesign — the old default, verbatim.
     *
     * @var list<list<string>>
     */
    private const LEGACY_ROWS = [
        ['buy'], ['trial'], ['services', 'wallet'], ['orders'], ['invite', 'support'], ['lottery'],
        ['help'], ['miniapp'], ['reseller'], ['account'], ['store'],
    ];

    /**
     * Was this saved layout never really arranged by the seller — just the old default written back?
     *
     * A layout is saved the moment a seller opens any control on the editor, so a saved row set is not
     * proof of a choice. One that is exactly the old default (no colours, nothing hidden but the
     * shipped-off shelf) carries no preference, so it gets the NEW defaults. Anything else — a moved
     * button, a colour, a hidden or revealed one — is the seller's own and is kept as it is.
     */
    private static function isUntouchedLegacy(array $layout): bool
    {
        if ($layout === [] || ($layout['rows'] ?? null) !== self::LEGACY_ROWS) {
            return false;
        }
        $hidden = array_values((array) ($layout['hidden'] ?? []));

        return empty($layout['styles']) && $hidden === ['store'];
    }

    /** @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>} */
    public static function forTenant(Tenant $tenant): array
    {
        // The shop's own invented buttons are part of what its layout may legally contain — see
        // CustomMenuButtons for why they are passed in rather than added to BUTTONS.
        return self::normalize(
            $tenant->branding['main_menu_layout'] ?? [],
            CustomMenuButtons::ids($tenant),
        );
    }

    /**
     * Keep every known button exactly once, discard unknown/corrupt values, and append newly
     * introduced buttons using their default row so old tenant configurations remain forward-compatible.
     *
     * @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>}
     */
    public static function normalize(mixed $layout, array $customIds = []): array
    {
        $layout = is_array($layout) ? $layout : [];
        if (self::isUntouchedLegacy($layout)) {
            $layout = [];
        }
        $allowed = array_merge(array_keys(self::BUTTONS), array_values(array_filter(
            $customIds,
            fn ($id): bool => is_string($id) && str_starts_with($id, CustomMenuButtons::PREFIX),
        )));
        $seen = [];
        $rows = [];

        foreach (($layout['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $clean = [];
            foreach ($row as $id) {
                if (is_string($id) && in_array($id, $allowed, true) && ! isset($seen[$id])) {
                    $clean[] = $id;
                    $seen[$id] = true;
                }
            }

            // At most PER_ROW to a row (a deliberate rule): a layout saved when three were
            // allowed is split, in order, rather than refused — the seller's arrangement survives.
            foreach (array_chunk($clean, self::PER_ROW) as $chunk) {
                $rows[] = $chunk;
            }
        }

        // Which ids THIS call put into the layout, as opposed to found there — the only ones a
        // default-off button may be switched off for (DEFAULT_HIDDEN).
        $appended = [];
        foreach (self::defaults()['rows'] as $defaultRow) {
            $missing = array_values(array_filter($defaultRow, fn (string $id): bool => ! isset($seen[$id])));
            if ($missing !== []) {
                $rows[] = $missing;
                foreach ($missing as $id) {
                    $seen[$id] = true;
                    $appended[$id] = true;
                }
            }
        }

        // A button the shop added a moment ago is in no row yet. It goes at the END, on its own line:
        // appending is what makes «add a button» a complete action, and the bottom is the one place
        // that cannot displace something the seller already arranged.
        foreach ($allowed as $id) {
            if (str_starts_with($id, CustomMenuButtons::PREFIX) && ! isset($seen[$id])) {
                $rows[] = [$id];
                $seen[$id] = true;
            }
        }

        $known = array_fill_keys($allowed, true);

        $styles = [];
        foreach (($layout['styles'] ?? []) as $id => $style) {
            if (isset($known[$id]) && is_string($style) && in_array($style, ['primary', 'success', 'danger'], true)) {
                $styles[$id] = $style;
            }
        }

        $hidden = [];
        foreach (($layout['hidden'] ?? []) as $id) {
            if (is_string($id) && isset($known[$id]) && ! in_array($id, $hidden, true)) {
                $hidden[] = $id;
            }
        }
        // A default-off button arriving in this layout for the first time arrives off. Only when it
        // was appended: once it is in the saved rows, a seller who switched it on has it on.
        foreach (self::DEFAULT_HIDDEN as $id) {
            if (isset($appended[$id]) && ! in_array($id, $hidden, true)) {
                $hidden[] = $id;
            }
        }

        return ['rows' => $rows, 'styles' => $styles, 'hidden' => $hidden];
    }

    /** @return list<list<string>> */
    public static function visibleRows(array $layout, array $available): array
    {
        // `$available` is the button map the caller actually built (HomeScreen's, or the reply menu's),
        // so it — not BUTTONS — is what decides whether an id may be drawn. Intersecting with BUTTONS
        // is what used to silently drop every custom button before it reached a customer.
        $custom = array_values(array_filter(
            $available,
            fn ($id): bool => is_string($id) && str_starts_with($id, CustomMenuButtons::PREFIX),
        ));
        $available = array_fill_keys(
            array_merge(array_intersect(array_keys(self::BUTTONS), $available), $custom),
            true,
        );
        $rows = [];

        $layout = self::normalize($layout, $custom);
        $hidden = array_fill_keys($layout['hidden'], true);

        foreach ($layout['rows'] as $row) {
            $visible = array_values(array_filter($row, fn (string $id): bool => isset($available[$id]) && ! isset($hidden[$id])));
            if ($visible !== []) {
                $rows[] = $visible;
            }
        }

        return $rows;
    }

    /**
     * The custom ids an editor action must keep allowed: the button it acts on, plus every `c_*` the
     * layout already holds.
     *
     * Each action used to normalize with `[$id]` alone. For a built-in button that allowed no custom id
     * at all, and for a custom one it allowed only itself — so every OTHER custom button dropped out of
     * the rows, the styles and the hidden list, and save() appended it back at the bottom, plain and
     * switched on. A seller painted «📣 کانال ما» green, hid another button, and the green was gone:
     * «دکمه‌ی دلخواه … قابلیت تغییر رنگ رو نداره». The layout these actions receive comes from
     * forTenant(), which already admitted exactly this shop's ids, so the ids in its rows are the ones
     * to keep; save() still re-checks them against CustomMenuButtons::ids().
     *
     * @return list<string>
     */
    private static function customIdsKept(array $layout, string $id): array
    {
        $ids = [$id];
        foreach (($layout['rows'] ?? []) as $row) {
            foreach (is_array($row) ? $row : [] as $rowId) {
                if (is_string($rowId) && str_starts_with($rowId, CustomMenuButtons::PREFIX)) {
                    $ids[] = $rowId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>} */
    public static function move(array $layout, string $id, string $direction): array
    {
        $layout = self::normalize($layout, self::customIdsKept($layout, $id));
        $positions = [];

        foreach ($layout['rows'] as $rowIndex => $row) {
            foreach ($row as $columnIndex => $buttonId) {
                $positions[] = [$rowIndex, $columnIndex, $buttonId];
            }
        }

        $index = array_search($id, array_column($positions, 2), true);
        if ($index === false) {
            return $layout;
        }

        $target = $direction === 'previous' ? $index - 1 : ($direction === 'next' ? $index + 1 : $index);
        if (! isset($positions[$target])) {
            return $layout;
        }

        [$rowA, $columnA] = $positions[$index];
        [$rowB, $columnB] = $positions[$target];
        [$layout['rows'][$rowA][$columnA], $layout['rows'][$rowB][$columnB]] = [
            $layout['rows'][$rowB][$columnB],
            $layout['rows'][$rowA][$columnA],
        ];

        return $layout;
    }

    /**
     * A button beside others becomes its own row; a button already alone joins the nearest
     * row (at most PER_ROW buttons) so the admin can control both row and column placement.
     *
     * @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>}
     */
    public static function toggleOwnRow(array $layout, string $id): array
    {
        $layout = self::normalize($layout, self::customIdsKept($layout, $id));
        [$rowIndex, $columnIndex] = self::position($layout, $id);
        if ($rowIndex === null || $columnIndex === null) {
            return $layout;
        }

        if (count($layout['rows'][$rowIndex]) > 1) {
            array_splice($layout['rows'][$rowIndex], $columnIndex, 1);
            array_splice($layout['rows'], $rowIndex + 1, 0, [[$id]]);

            return $layout;
        }

        $target = null;
        if ($rowIndex > 0 && count($layout['rows'][$rowIndex - 1]) < self::PER_ROW) {
            $target = $rowIndex - 1;
        } elseif (isset($layout['rows'][$rowIndex + 1]) && count($layout['rows'][$rowIndex + 1]) < self::PER_ROW) {
            $target = $rowIndex + 1;
        }

        if ($target === null) {
            return $layout;
        }

        array_splice($layout['rows'], $rowIndex, 1);
        if ($target > $rowIndex) {
            $target--;
            array_unshift($layout['rows'][$target], $id);
        } else {
            $layout['rows'][$target][] = $id;
        }

        return $layout;
    }

    /** @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>} */
    public static function withStyle(array $layout, string $id, string $style): array
    {
        $layout = self::normalize($layout, self::customIdsKept($layout, $id));
        $known = isset(self::BUTTONS[$id]) || str_starts_with($id, CustomMenuButtons::PREFIX);
        if (! $known || ! isset(self::STYLE_LABELS[$style])) {
            return $layout;
        }

        if ($style === 'default') {
            unset($layout['styles'][$id]);
        } else {
            $layout['styles'][$id] = $style;
        }

        return $layout;
    }

    public static function style(array $layout, string $id): ?string
    {
        return self::normalize($layout, self::customIdsKept($layout, $id))['styles'][$id] ?? null;
    }

    public static function styleKey(array $layout, string $id): string
    {
        return self::style($layout, $id) ?? 'default';
    }

    public static function isVisible(array $layout, string $id): bool
    {
        $known = isset(self::BUTTONS[$id]) || str_starts_with($id, CustomMenuButtons::PREFIX);

        return $known && ! in_array($id, self::normalize($layout, self::customIdsKept($layout, $id))['hidden'], true);
    }

    /** @return array{rows: list<list<string>>, styles: array<string, string>, hidden: list<string>} */
    public static function toggleVisible(array $layout, string $id): array
    {
        $layout = self::normalize($layout, self::customIdsKept($layout, $id));
        if (! isset(self::BUTTONS[$id]) && ! str_starts_with($id, CustomMenuButtons::PREFIX)) {
            return $layout;
        }

        $index = array_search($id, $layout['hidden'], true);
        if ($index === false) {
            $layout['hidden'][] = $id;
        } else {
            array_splice($layout['hidden'], $index, 1);
        }

        return $layout;
    }

    /** Stamp on a layout saved by the redesigned editor — its absence marks one from before. */
    public const VERSION_KEY = 'main_menu_layout_v';

    /**
     * Did this shop hide «🚀 مینی‌اپ» in a layout saved BEFORE the redesign? Then it meant «no mini-app
     * for my customers» — the button was the only switch — and MiniApp::closed() keeps honouring it.
     */
    public static function legacyHidMiniApp(Tenant $tenant): bool
    {
        $branding = (array) ($tenant->branding ?? []);

        return ! isset($branding[self::VERSION_KEY])
            && in_array('miniapp', (array) ($branding['main_menu_layout']['hidden'] ?? []), true);
    }

    public static function save(Tenant $tenant, array $layout): void
    {
        $branding = $tenant->branding ?? [];
        // Write the old meaning of «hidden» down before the stamp makes it unreadable.
        if (! array_key_exists(MiniApp::CLOSED_KEY, $branding) && self::legacyHidMiniApp($tenant)) {
            $branding[MiniApp::CLOSED_KEY] = true;
        }
        $branding[self::VERSION_KEY] = 2;
        // Normalized with THIS shop's custom ids: every caller has a tenant in hand here, so none of
        // them has to remember to pass them — and a save that forgot would delete the shop's own
        // buttons out of its layout.
        $branding['main_menu_layout'] = self::normalize($layout, CustomMenuButtons::ids($tenant));
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * Where a button sits in a layout that has ALREADY been normalized.
     *
     * It used to re-normalize on the way in — and with no custom ids to allow, which strips every
     * `c_*` out of the rows before looking. So a shop's own button was always «not found»: the editor
     * reported it at «ردیف ۱، جایگاه ۱» wherever it actually was (null + 1), and toggleOwnRow() below
     * read its row as empty and offered the wrong half of the row control.
     *
     * Both callers hand it a layout from forTenant() or from normalize(), so there was nothing to
     * gain by doing it twice. A layout with no rows at all is still normalized, for the caller that
     * passes raw tenant JSON.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public static function position(array $layout, string $id): array
    {
        $rows = isset($layout['rows']) && is_array($layout['rows'])
            ? $layout['rows']
            : self::normalize($layout)['rows'];

        foreach ($rows as $rowIndex => $row) {
            $columnIndex = is_array($row) ? array_search($id, $row, true) : false;
            if ($columnIndex !== false) {
                return [$rowIndex, $columnIndex];
            }
        }

        return [null, null];
    }
}
