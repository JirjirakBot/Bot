<?php

namespace App\Bot\Kernel;

use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\CustomServiceScreen;
use App\Bot\Screens\HomeScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Ticket;
use App\Services\PricingService;
use App\Support\CategoryLabel;
use App\Support\CustomServiceName;
use App\Support\DurationTabs;
use App\Support\HelpEntries;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\PlanLabel;
use App\Support\PlanStock;
use App\Support\PremiumEmoji;
use App\Support\ProductShelf;
use App\Support\ReplyMenu;
use App\Support\Switches;
use App\Support\TransferLimits;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

/**
 * The bottom menu that FOLLOWS the customer, instead of standing still under every screen.
 *
 * «منو دکمه پایین فعال میکنم، باید با منو پایین کار کرد، رفت داخل زیر منو ها… ولی منو پایین تغییر
 * نمیکنه، ثابت میمونه.» The reply keyboard was installed once and never changed: whatever screen the
 * customer opened, the buttons under their message box were still the nine top-level ones. Pressing
 * «🛒 خرید سرویس» changed the message above and nothing below it, so the bottom menu could start a
 * journey and never continue one — every step after the first had to be taken on the inline keyboard,
 * which is the other menu the seller was trying not to use.
 *
 * ── The keyboard rides on the anchor, so this costs no extra messages ────────────────────────
 *
 * Telegram has no «edit reply keyboard»: a keyboard can only arrive attached to a message the bot
 * SENDS. That is what made a moving bottom menu look expensive — one extra message per navigation,
 * forever. SyntheticTap already sends exactly one message per bottom-menu tap (the anchor the tapped
 * screen is then drawn into), so the new keyboard travels on that. Zero extra messages, and the
 * keyboard is in place before the screen it belongs to has finished drawing.
 *
 * ── Why the destination's children, and not a mirror of the drawn screen ────────────────────
 *
 * Mirroring the inline keyboard a screen actually drew would need the screen to be rendered first,
 * and by then the anchor has been sent and the free ride is gone. So the children are resolved from
 * the destination BEFORE it draws — and resolved by asking the same queries the screen will ask
 * (`BuyScreen::sellablePanels()` and friends), not by a second table of what the shop sells. Two
 * menus that can disagree about which servers exist are two menus somebody has to keep agreeing.
 *
 * ── Unmapped destinations leave the keyboard alone ──────────────────────────────────────────
 *
 * Most of the bot is not a menu: an invoice, a QR code, a wizard step. Those return null here, the
 * customer keeps the keyboard of the section they are in, and every button on it still works. That is
 * the difference between a keyboard that lags and one that lies — a stale keyboard offering «۵۰ گیگ»
 * from a category the customer has left would be the second.
 */
final class ReplyNav
{
    /** Where the CURRENT bottom keyboard's label => callback map lives on the customer's row. */
    public const MAP = 'reply_nav';

    /** …and which destination that keyboard belongs to, so «🔙 بازگشت» knows what it is going back from. */
    public const AT = 'reply_nav_at';

    private const BACK = '🔙 بازگشت';

    private const HOME = '🏠 منوی اصلی';

    /**
     * The keyboard for wherever this tap is going, or null to leave the bottom menu as it is.
     *
     * Also STORES the label => callback map, because a bottom keyboard listing a shop's own panels and
     * plans cannot be routed from a constant: «🖥 آلمان» means `buyp:7` in one shop and nothing in the
     * next. ReplyMenu::actionFor() reads that map back when the label arrives as a message.
     */
    public function install(BotContext $context, string $destination): ?ReplyKeyboardMarkup
    {
        if (! ReplyMenu::enabled($context->tenant)) {
            return null;
        }

        // Home is not a section with children — it is the shop's own menu, and HomeScreen owns it.
        // Asking IT for the keyboard, rather than returning null and letting installReplyMenu send
        // one, is what makes coming home free: the top level rides on the anchor exactly as every
        // section does, instead of «⌨️ منوی سریع فعال شد» arriving as a second message every time
        // somebody presses «🏠 منوی اصلی».
        // …and on the compact bar, EVERY destination is home as far as the keyboard is concerned.
        // Its two buttons are the same from every screen by design; building a section keyboard here
        // would swap them for the buy menu's categories the first time somebody typed «خرید سرویس»,
        // and the one thing the seller chose this bar for — a way out that never moves — would be gone.
        if ($destination === 'menu:main' || ReplyMenu::compact($context->tenant)) {
            $this->forget($context->user());

            return app(HomeScreen::class)->mainReplyKeyboard($context);
        }

        $rows = $this->rowsFor($context, $destination);
        if ($rows === null) {
            return null;
        }

        $map = [];
        $keyboard = new ReplyKeyboardMarkup(resize_keyboard: true);
        $drawn = false;

        foreach ($rows as $row) {
            $buttons = [];
            foreach ($row as $label => $callback) {
                // A catalogue row may carry the seller's button colour beside its callback
                // (ButtonColor) — [callback, style]. Everything else is a bare callback string.
                [$callback, $style] = is_array($callback) ? $callback : [$callback, null];
                // Ui::clean() + PremiumEmoji::truncate(), not Ui::label(): the cut has to count a
                // `<tg-emoji …>` tag as the one glyph a reader sees. mb_substr counts its ~50
                // characters of markup and can stop inside them, which leaves half a tag printed on a
                // button. No label reaching this point carries a tag today — plan and panel names are
                // plain text — and that is exactly the kind of thing one new wizard changes.
                $label = PremiumEmoji::truncate(Ui::clean((string) $label), 60);
                if ($label === '') {
                    continue;
                }
                // The label as the PHONE will send it back, which is not always the label we draw.
                // PremiumEmoji moves a button's first emoji into `icon_custom_emoji_id` — a button's
                // text cannot carry an entity — so «🖥 آلمان» leaves as «آلمان» plus an icon, and
                // «آلمان» is what arrives when somebody taps it. Keyed by the drawn string, every
                // server, category, plan, service and ticket on this keyboard was a dead button in
                // any shop using premium emoji: «از دکمه های پایین استفاده میکنم اینجوری میشه».
                $sent = PremiumEmoji::buttonLabel($context->tenant, $label);
                // A shop with two identically named plans would otherwise have one label standing for
                // two callbacks. First one wins and the other stays reachable on the inline keyboard,
                // which is a worse button rather than a wrong one. Judged on the SENT label, because
                // two labels that arrive as the same words are ambiguous however they were written.
                if (isset($map[$sent]) || isset($map[$label])) {
                    continue;
                }
                $map[$sent] = $callback;
                // Both spellings, so a keyboard already on a customer's screen keeps working when the
                // seller switches their emoji set off — the buttons up there still say «🖥 آلمان».
                $map[$label] = $callback;
                $buttons[] = new KeyboardButton($label, style: $style);
            }
            if ($buttons !== []) {
                $keyboard->addRow(...$buttons);
                $drawn = true;
            }
        }

        if (! $drawn) {
            return null;   // nothing to show — better the section's parent keyboard than an empty one
        }

        // The way out, always last and always present: a bottom menu you cannot leave is worse than
        // one that does not move.
        // Set last, so a plan whose name happens to read «بازگشت» cannot take the way out.
        foreach ([self::BACK => $this->parentOf($context, $destination), self::HOME => 'menu:main'] as $label => $callback) {
            $map[$label] = $callback;
            $map[PremiumEmoji::buttonLabel($context->tenant, $label)] = $callback;
        }
        $keyboard->addRow(new KeyboardButton(self::BACK), new KeyboardButton(self::HOME));

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::MAP => $map, self::AT => $destination])]);
        // This customer no longer holds the main keyboard, and ReplyMenu's fingerprint stamp is the
        // only record of what they do hold. Clearing it is what lets ANY later route back to the main
        // menu — including one taken on an inline button — put the top level back, instead of seeing
        // «already installed» and leaving them on the buy keyboard for the rest of the visit.
        ReplyMenu::forgetInstalled($user);

        return $keyboard;
    }

    /** Drop any section keyboard: the customer is back at the shop's own menu. */
    public function forget(BotUser $user): void
    {
        if (($user->meta[self::MAP] ?? null) === null && ($user->meta[self::AT] ?? null) === null) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [self::MAP => null, self::AT => null])]);
    }

    /** What a label on the CURRENT bottom keyboard means, or null if it is not one of them. */
    public static function actionFor(BotUser $user, string $text): ?string
    {
        $map = $user->meta[self::MAP] ?? null;
        if (! is_array($map)) {
            return null;
        }

        $action = $map[trim($text)] ?? null;

        // Direction marks are invisible and a client may drop them from the text it sends back — and
        // a keyboard drawn before PlanLabel started writing them has none. Either way the label is the
        // same label to the person who tapped it, so match on the text without them.
        if ($action === null) {
            $bare = self::withoutDirectionMarks($text);
            foreach ($map as $label => $callback) {
                if (self::withoutDirectionMarks((string) $label) === $bare) {
                    $action = $callback;
                    break;
                }
            }
        }

        return is_string($action) && $action !== '' ? $action : null;
    }

    /** The label as a person reads it: no LRM/RLM/ALM or bidi isolates, surrounding space trimmed. */
    public static function withoutDirectionMarks(string $text): string
    {
        return trim((string) preg_replace('/[\x{200E}\x{200F}\x{061C}\x{2066}-\x{2069}]/u', '', $text));
    }

    /** Every callback currently reachable from the bottom keyboard — what an inline row may drop. */
    public static function installedCallbacks(BotUser $user): array
    {
        $map = $user->meta[self::MAP] ?? null;

        // Unique because the map holds two spellings of every label — the drawn one and the one the
        // phone sends back — and this is a set of callbacks, not of buttons.
        return is_array($map) ? array_values(array_unique(array_filter($map, 'is_string'))) : [];
    }

    /**
     * The children of one destination: rows of label => callback, or null when it is not a menu.
     *
     * @return list<array<string, string|array{0:string,1:?string}>>|null
     */
    private function rowsFor(BotContext $context, string $destination): ?array
    {
        $parts = explode(':', $destination);

        return match (true) {
            $destination === 'menu:buy' => $this->buyRows($context),
            $parts[0] === 'buyp' && isset($parts[1]) => $this->categoryRows($context, (int) $parts[1]),
            $parts[0] === 'buypc' && isset($parts[2]) => $this->planRows($context, (int) $parts[1], (int) $parts[2]),
            $parts[0] === 'buyptab' && isset($parts[3]) => $this->planRows($context, (int) $parts[1], (int) $parts[2], (int) $parts[3]),
            // The main-menu shortcut opens the same shelf, so it gets the same keyboard.
            $destination === 'buyproducts', $destination === 'menu:store' => $this->productCategoryRows($context),
            $parts[0] === 'buypcat' && isset($parts[1]) => $this->productRows($context, (int) $parts[1]),
            $destination === 'menu:services' => $this->serviceRows($context),
            $destination === 'menu:wallet' => $this->walletRows($context),
            $destination === 'menu:support' => $this->supportRows($context),
            $destination === 'menu:help' => $this->helpRows($context),
            default => null,
        };
    }

    /** Where «🔙 بازگشت» goes from a destination — one level up its own tree. */
    private function parentOf(BotContext $context, string $destination): string
    {
        $parts = explode(':', $destination);

        return match (true) {
            // The product branch climbs its OWN tree. Without these two it fell to `menu:main`,
            // so «🔙 بازگشت» out of a gift-card category left the shop's whole buy menu behind.
            // Its root climbs to the door the customer came in by — «خرید سرویس», or the main menu
            // for somebody who used the «🛍 سرویس‌های آماده» shortcut (BuyScreen::productRootBack()).
            $destination === 'menu:store' => 'menu:main',
            $destination === 'buyproducts' => app(BuyScreen::class)->productRootBack($context),
            // A group inside a group climbs to ITS group, not to the root. The parent is READ rather
            // than encoded in the callback, because a callback lives in a customer's chat for ever
            // and a seller who reorganises their shelves must not leave old buttons climbing to one
            // that no longer holds them.
            $parts[0] === 'buypcat' && ctype_digit((string) ($parts[1] ?? '')) => $this->groupAbove((int) $parts[1]),
            $parts[0] === 'buypcat' => 'buyproducts',
            $parts[0] === 'buyp' => 'menu:buy',
            ($parts[0] === 'buypc' || $parts[0] === 'buyptab') && isset($parts[1]) => 'buyp:'.$parts[1],
            default => 'menu:main',
        };
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function buyRows(BotContext $context): array
    {
        $buy = app(BuyScreen::class);
        $user = $context->user();
        $rows = [];

        foreach ($buy->sellablePanels($context, $user) as $panel) {
            $rows[] = ['🖥 '.$panel->name => "buyp:{$panel->id}"];
        }

        if (MainMenuLayout::storeInBuy($context->tenant) && $buy->sellableProducts($context, $user)->isNotEmpty()) {
            $rows[] = [MenuLabels::label($context->tenant, 'store') => 'buyproducts'];
        }
        if (CustomServiceScreen::availableTo($context->tenant, $context->user())) {
            $rows[] = [CustomServiceName::button($context->tenant) => 'custom:start'];
        }

        return $rows;
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function categoryRows(BotContext $context, int $panelId): array
    {
        $rows = [];
        foreach (app(BuyScreen::class)->sellableCategories($context, $context->user(), $panelId) as $category) {
            // CategoryLabel, as every inline category button does — with a subtitle a bare
            // name here was the one keyboard that still said «پرو» where the other said «پرو | …».
            $rows[] = [CategoryLabel::button($category) => ["buypc:{$panelId}:{$category->id}", CategoryLabel::style($category)]];
        }

        return $rows;
    }

    /**
     * One category's plans on one server — and, when they come in more than one length, the same
     * duration tabs BuyScreen::plansOf() draws above them. Without the tabs this keyboard listed every
     * duration mixed together under an inline message showing only one of them.
     *
     * @return list<array<string, string|array{0:string,1:?string}>>
     */
    private function planRows(BotContext $context, int $panelId, int $categoryId, ?int $days = null): array
    {
        [$plans, $durations, $selected] = DurationTabs::split(
            app(BuyScreen::class)->sellablePlans($context, $context->user(), $panelId, $categoryId),
            $days,
        );

        $rows = [];
        foreach (array_chunk($durations, DurationTabs::PER_ROW) as $chunk) {
            $tabs = [];
            foreach ($chunk as $d) {
                $tabs[DurationTabs::label($d, $d === $selected)] = "buyptab:{$panelId}:{$categoryId}:{$d}";
            }
            $rows[] = $tabs;
        }
        // The group's own price where it has one (or a reseller's level price) — the same figure the
        // inline list shows. With the server, as there: a reseller bot's margin is per server, and without
        // it this keyboard offered the parent's price beside an inline button and an invoice that did not.
        $special = app(PricingService::class)->shelfPrices($context->user(), $plans, $panelId);
        foreach ($plans as $plan) {
            // The same label the inline button carries, so the two menus read alike and a customer
            // comparing them is comparing the same products.
            // A sold-out plan is marked «⛔️», uncoloured, exactly as BuyScreen::plansOf()
            // draws it inline — a coloured buy button here was a green «buy» on a plan nobody can buy.
            $rows[] = PlanStock::soldOut($plan)
                ? ['⛔️ '.PlanLabel::button($plan, PricingService::shelfPrice($special, $plan), hold: true) => "buypp:{$panelId}:{$plan->id}"]
                : [PlanLabel::button($plan, PricingService::shelfPrice($special, $plan), hold: true) => ["buypp:{$panelId}:{$plan->id}", PlanLabel::style($plan)]];
        }

        return $rows;
    }

    /**
     * The product branch's step 1 — its categories, or its products when there is only one.
     *
     * The fall-through matters as much as the rows: BuyScreen::products() skips a menu of one and
     * draws the product list itself, so a keyboard that dutifully offered that single category would
     * be describing a screen the customer is not on.
     *
     * @return list<array<string, string|array{0:string,1:?string}>>
     */
    private function productCategoryRows(BotContext $context): array
    {
        $categories = app(BuyScreen::class)->sellableProductCategories($context, $context->user());

        // Both skips the screen makes: into the single group, or past grouping entirely.
        if ($categories->count() === 1) {
            return $this->productRows($context, (int) $categories->first()->id);
        }
        if ($categories->isEmpty()) {
            return $this->productRows($context, null);
        }

        $rows = [];
        foreach ($categories as $category) {
            $rows[] = [CategoryLabel::button($category) => ["buypcat:{$category->id}", CategoryLabel::style($category)]];
        }

        return $rows;
    }

    /**
     * The products themselves. A null category is the flat list — «every product in the shop».
     *
     * A sold-out product is marked «⛔️» here exactly as it is on the inline keyboard;
     * drawProductList() made that decision for one menu and this is the other one making it too.
     *
     * @return list<array<string, string|array{0:string,1:?string}>>
     */
    private function productRows(BotContext $context, ?int $categoryId): array
    {
        $buy = app(BuyScreen::class);
        $user = $context->user();
        $rows = [];

        // The groups under this one come first, exactly as BuyScreen::productsOf() draws them — a
        // bottom keyboard listing a different set from the message above it is two menus again.
        if ($categoryId !== null) {
            foreach ($buy->sellableProductCategories($context, $user, $categoryId) as $child) {
                $rows[] = [CategoryLabel::button($child) => ["buypcat:{$child->id}", CategoryLabel::style($child)]];
            }
        }

        $products = $buy->sellableProducts($context, $user, $categoryId);
        // The same layout as the message above, whose text carries the prices or numbers these name.
        $shelf = ProductShelf::of($products, app(PricingService::class)->shelfPrices($user, $products), $context->tenant);
        foreach ($products as $plan) {
            $rows[] = PlanStock::soldOut($plan)
                ? [$shelf->bare[$plan->id] => "buyprod:{$plan->id}"]
                : [$shelf->bare[$plan->id] => ["buyprod:{$plan->id}", PlanLabel::style($plan)]];
        }

        return $rows;
    }

    /** Where «🔙 بازگشت» goes from inside a product group: its own group, or the root. */
    private function groupAbove(int $categoryId): string
    {
        $parent = Category::whereKey($categoryId)->value('parent_id');

        return $parent ? "buypcat:{$parent}" : 'buyproducts';
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function serviceRows(BotContext $context): array
    {
        $user = $context->user();
        $rows = [];

        // The first page only. A customer with more services than one page has the pager on the
        // inline keyboard, and a bottom menu is not the place to grow without bound.
        $accounts = $user->accounts()->with(['location', 'order.plan'])->latest('id')->limit(20)->get();
        $labels = Ui::accountLabels($accounts);

        foreach ($accounts as $account) {
            $rows[] = [Ui::accountDot($account).' '.$labels[$account->id] => "svc:{$account->id}"];
        }
        if ($context->tenant->switch('import_config', true)) {
            $rows[] = ['➕ افزودن سرویس قبلی' => 'svcimport'];
        }

        return $rows;
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function walletRows(BotContext $context): array
    {
        // The same rule as WalletScreen's inline keyboard: no transfer button while transfers are off.
        $giftRow = ['🎁 ثبت کد هدیه' => 'wallet:gift'];
        if (TransferLimits::enabled($context->tenant)) {
            $giftRow['🔄 انتقال موجودی'] = 'wallet:transfer';
        }

        return [
            ['💳 شارژ کیف پول' => 'wallet:topup'],
            $giftRow,
            ['📜 تاریخچه تراکنش‌ها' => 'wallet:history'],
        ];
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function supportRows(BotContext $context): array
    {
        $tickets = Switches::enabled($context->tenant, 'support_tickets');
        $rows = $tickets ? [['➕ تیکت جدید' => 'ticketnew']] : [];

        // The same buttons SupportScreen draws, under the same switches — a bottom menu offering a
        // page the screen above it has withdrawn would be the two menus disagreeing again. A reply
        // keyboard cannot carry a URL, so the direct-contact button has no bottom twin; it stays on
        // the message, which is where a tappable link belongs anyway.
        $rows[] = array_filter([
            '📡 وضعیت سرویس‌ها' => Switches::enabled($context->tenant, 'service_status') ? 'menu:serverstatus' : null,
            '🐞 گزارش مشکل' => $tickets ? 'reportproblem' : null,
        ]);

        // The same open tickets SupportScreen lists, newest first — a closed one is not something
        // the customer is waiting on, and it is reachable from the screen's own pager.
        if (! $tickets) {
            return array_values(array_filter($rows));
        }

        $open = Ticket::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->whereIn('status', ['open', 'pending'])
            ->latest('last_message_at')->limit(10)->get();
        foreach ($open as $ticket) {
            $flag = $ticket->status === 'pending' ? '💬' : '🟢';
            $rows[] = ["{$flag} تیکت #{$ticket->id}" => "uticket:{$ticket->id}"];
        }

        return $rows;
    }

    /** @return list<array<string, string|array{0:string,1:?string}>> */
    private function helpRows(BotContext $context): array
    {
        $rows = [];
        // Help content belongs to the SOURCE shop: a reseller's customers read the owner's FAQ.
        // The inline screen's first page only, as with services: its pager reaches the rest, and a
        // bottom menu is not the place to grow without bound.
        [$items] = app(HomeScreen::class)->helpPage($context, 0);
        foreach ($items as $item) {
            $question = trim((string) ($item['entry']['q'] ?? ''));
            if ($item['kind'] === 'faq' && $question !== '') {
                $rows[] = ['❓ '.PremiumEmoji::truncate($question, 40) => 'faq:'.$item['ref']];
            }
            // A help that opens on FAQ categories offers the categories here too.
            if ($item['kind'] === 'cat') {
                $rows[] = [PremiumEmoji::truncate(HelpEntries::categoryLabel($item['entry']), 40) => 'helpcat:'.$item['ref']];
            }
        }

        // App download links are `url` buttons. A reply keyboard cannot carry a URL, so those stay
        // on the inline keyboard where they work — see the stripper, which only removes what this
        // keyboard actually replaces.
        return $rows;
    }
}
