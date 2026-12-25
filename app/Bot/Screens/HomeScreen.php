<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\PrivateOnlyButtons;
use App\Bot\Kernel\SyntheticTap;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\BotText;
use App\Support\BuyGate;
use App\Support\CustomMenuButtons;
use App\Support\HelpEntries;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use App\Support\Pager;
use App\Support\PremiumEmoji;
use App\Support\ReplyMenu;
use App\Support\Switches;
use App\Support\Ui;
use App\Support\WelcomePhoto;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use SergiX44\Nutgram\Telegram\Types\WebApp\WebAppInfo;
use Throwable;

/**
 * Where a customer lands, and where they go for help.
 *
 * The main menu is the most-drawn screen in the bot and the only one every customer sees, which is
 * why it is worth having somewhere of its own rather than in the middle of a 4 000-line file. Its
 * shape is the seller's — MainMenuLayout decides which buttons exist, in what order and on which
 * rows — so this class mostly asks that and renders the answer.
 *
 * Help and the FAQ come with it because they read from the same place: both resolve through
 * OfferCode::source(), so a reseller's customers see the OWNER's help content, not an empty screen
 * their reseller never filled in.
 */
class HomeScreen extends BotScreen
{
    public function show(BotContext $context, bool $edit = false): void
    {
        $name = $context->tenant->brandName();
        $layout = MainMenuLayout::forTenant($context->tenant);
        $user = $context->user();

        // The main menu is «using the bot», so the onboarding gate stands in front of it — on every
        // path here, not only /start: a «🔙 منوی اصلی» left in an old message is the other way in.
        // The invite-only door likewise: `/start <own id>` and a dead gift link both ended here, and
        // drew the whole shop for a stranger the bare `/start` had just turned away.
        if (! BuyGate::invited($context->bot, $context->tenant, $user)) {
            if ($context->bot->isCallbackQuery()) {
                $context->bot->answerCallbackQuery();
            }

            return;
        }
        if (! OnboardingGate::passes($context->bot, $context->tenant, $user, OnboardingGate::START, ['tap' => 'menu:main'])) {
            return;
        }
        // Editable welcome (CMS) with legacy welcome_text honoured inside BotText::get.
        //
        // `{name}` is the SHOP's name and always was; `{user}` and `{username}` are the customer's,
        // and they are separate tokens because a shop greeting somebody by name still wants its own
        // name in the same line. `{username}` falls back to the first name rather than rendering an
        // empty «@» — a Telegram account without a handle is common, and «سلام @» is worse than a
        // greeting that quietly uses what it has.
        $text = BotText::get($context->tenant, 'welcome', [
            'name' => $name,
            'user' => self::greetingName($user),
            'username' => trim((string) $user->username) !== ''
                ? '@'.$user->username
                : self::greetingName($user),
        ]);
        $isAdmin = $this->guards->isAdmin($context->tenant, (int) $context->bot->userId());
        [$buttons, $miniAppUrl] = $this->menu($context, $layout, $isAdmin);
        $kb = new InlineKeyboardMarkup;
        foreach (MainMenuLayout::visibleRows($layout, array_keys($buttons)) as $row) {
            $kb->addRow(...array_map(fn (string $id): InlineKeyboardButton => $buttons[$id], $row));
        }

        // A ROLE entry, not a menu button — like «مدیریت ربات» under it. The offer to APPLY is a
        // layout button the shop can switch off (see menu()); the way into a panel somebody was
        // already approved for is not, because closing applications must not lock out the resellers
        // who answered the earlier ones.
        $reseller = $user->reseller;
        if ($reseller && $reseller->status === 'active') {
            $kb->addRow(new InlineKeyboardButton('🤝 مدیریت نمایندگی', callback_data: 'reseller:menu'));
        }

        if ($isAdmin) {
            $kb->addRow(new InlineKeyboardButton('🔧 مدیریت ربات', callback_data: 'admin:menu'));
        }

        // The bottom keyboard is kept in step on BOTH paths. It used to be installed only on a fresh
        // `/start`, so a shop that switched the feature off left the keyboard sitting under the chat
        // of every customer who navigates with the menu instead of retyping /start — which is all of
        // them, once they have the menu. installReplyMenu() is a no-op unless the fingerprint moved.
        $this->installReplyMenu($context, array_keys($buttons), $isAdmin, $miniAppUrl);

        if ($this->sendWithPhoto($context, $text, $kb, $edit)) {
            return;
        }

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * The main menu under the shop's welcome picture — or false, and the caller draws it as text.
     *
     * A photo message cannot be produced by editing a text one (nor the other way round), so on the
     * «🔙 منوی اصلی» path the menu is SENT and the message it was tapped from is deleted: the chat
     * ends up holding one menu, as it would after an edit. Deleting can fail on a message older than
     * 48 hours, which only leaves the old screen behind — the new menu is already there.
     *
     * Two cases stay on text, deliberately:
     *
     *  • a bottom-keyboard tap (SyntheticTap). Its anchor message is what CARRIES the bottom keyboard
     *    ReplyNav just installed, so deleting it could take the keyboard with it. The anchor is edited
     *    into the text menu instead; the picture is on /start and on every real «منوی اصلی» tap.
     *  • a photo Telegram refuses (a forgotten file_id). Reported, and the menu goes out as text —
     *    a shop is never without its main menu because of its decoration.
     *
     * A welcome longer than a caption may be is sent as the bare photo followed by the ordinary text
     * menu: see WelcomePhoto.
     */
    private function sendWithPhoto(BotContext $context, string $text, InlineKeyboardMarkup $kb, bool $edit): bool
    {
        $photo = WelcomePhoto::of($context->tenant);
        if ($photo === null || $context->bot->callbackQuery()?->id === SyntheticTap::SENTINEL) {
            return false;
        }

        $fits = WelcomePhoto::fitsCaption($text);
        try {
            $fits
                ? $context->bot->sendPhoto(photo: $photo, caption: $text, reply_markup: $kb)
                : $context->bot->sendPhoto(photo: $photo);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        if (! $fits) {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        }

        if ($edit) {
            try {
                if (($messageId = $context->bot->messageId()) !== null) {
                    $context->bot->deleteMessage($context->bot->chatId(), (int) $messageId);
                }
            } catch (Throwable) {
                // Older than 48 hours: Telegram keeps it. The new menu is already sent.
            }
            $context->bot->answerCallbackQuery();
        }

        return true;
    }

    /**
     * Bring this person's bottom keyboard up to date right now, wherever they are standing.
     *
     * For the seller who has just flipped the switch: the layout screen they are on is not the main
     * menu, so without this the keyboard they turned off stayed under their chat until their next
     * `/start` — which reads exactly like a switch that does nothing.
     */
    public function syncReplyMenu(BotContext $context): void
    {
        $isAdmin = $this->guards->isAdmin($context->tenant, (int) $context->bot->userId());
        [$buttons, $miniAppUrl] = $this->menu($context, MainMenuLayout::forTenant($context->tenant), $isAdmin);

        $this->installReplyMenu($context, array_keys($buttons), $isAdmin, $miniAppUrl);
    }

    /**
     * The main keyboard, for a caller that already has a message to hang it on.
     *
     * ReplyNav rides on SyntheticTap's anchor, so a customer coming back from «🛒 خرید سرویس» to the
     * main menu gets the top-level keyboard on the message that was going out anyway — where
     * installReplyMenu() would have sent a second one saying «منوی سریع فعال شد» every single time
     * they came home. It is stamped as installed here for exactly that reason: the keyboard IS
     * installed by the time HomeScreen draws, and the stamp is what stops it being sent twice.
     */
    public function mainReplyKeyboard(BotContext $context): ?ReplyKeyboardMarkup
    {
        if (! PrivateOnlyButtons::here($context->bot)) {
            return null;
        }

        $isAdmin = $this->guards->isAdmin($context->tenant, (int) $context->bot->userId());
        [$buttons, $miniAppUrl] = $this->menu($context, MainMenuLayout::forTenant($context->tenant), $isAdmin);
        $available = array_keys($buttons);

        $keyboard = ReplyMenu::keyboard($context->tenant, $available, $isAdmin, $miniAppUrl);
        if ($keyboard !== null) {
            ReplyMenu::remember($context->user(), ReplyMenu::fingerprint($context->tenant, $available, $isAdmin));
        }

        return $keyboard;
    }

    /**
     * The menu this shop currently offers this person: the buttons, and the mini-app URL if any.
     *
     * One place, because the bottom keyboard is drawn from the same set — «two menus that can
     * disagree are two menus somebody has to keep agreeing», and the disagreement would be silent.
     *
     * What to call this customer in a greeting: their first name, else their handle, else «کاربر».
     *
     * Never empty, because the token is interpolated into a sentence a seller wrote — «سلام {user}»
     * has to read as a greeting even for an account that tells us almost nothing about itself.
     *
     * @param  array<string, mixed>  $layout
     * @return array{0: array<string, InlineKeyboardButton>, 1: ?string}
     */
    private static function greetingName(BotUser $user): string
    {
        foreach ([$user->first_name, $user->username] as $candidate) {
            if (trim((string) $candidate) !== '') {
                return Ui::label((string) $candidate, 40);
            }
        }

        return 'کاربر';
    }

    /**
     * «🆘 پشتیبانی (۱)» — a support reply the customer has not opened yet.
     *
     * The reply already arrives as a DM, and that is the whole problem: it arrives once, into a chat
     * that also carries expiry warnings, receipts and the shop's channel posts, and a customer who
     * scrolls past it has no way left to discover that they were answered. They ask again — the
     * commonest duplicate ticket a shop gets is a customer re-asking a question that was answered.
     *
     * Counted as TICKETS with something unread rather than unread messages: «(۳)» for one ticket
     * answered in three parts overstates how much is waiting, and the number is there to be acted
     * on, not to be accurate about message counts.
     *
     * Appended to the INLINE button only, never to the reply keyboard's copy of the same label.
     * ReplyMenu routes a bottom-menu tap by matching the message text against
     * MainMenuLayout::buttonsFor(), so a label carrying «(۱)» would match nothing and the button
     * would stop working — silently, and only for the customers who have unread replies.
     */
    private function unreadBadge(BotContext $context): string
    {
        if (! Switches::enabled($context->tenant, 'support_tickets')) {
            return '';
        }

        // forCustomer(): an internal note is `sender = admin` and is never marked read by the
        // customer, so without it a note lit a badge nobody could clear.
        $unread = Ticket::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->whereHas('messages', fn ($q) => $q->forCustomer()->where('sender', 'admin')->whereNull('read_at'))
            ->count();

        return $unread > 0 ? ' ('.Num::persian((string) $unread).')' : '';
    }

    private function menu(BotContext $context, array $layout, bool $isAdmin): array
    {
        $style = fn (string $id): ?string => MainMenuLayout::style($layout, $id);
        // The shop's own wording where it has any, the shipped label otherwise. Every label here used
        // to be a literal, so «تغییر نام دکمه» could rename a button everywhere EXCEPT the menu the
        // rename was for — buttonsFor() is the one lookup that answers for both kinds of button.
        $labels = MainMenuLayout::buttonsFor($context->tenant);
        $name = fn (string $id): string => $labels[$id] ?? (MainMenuLayout::BUTTONS[$id] ?? $id);

        $buttons = [
            'buy' => new InlineKeyboardButton($name('buy'), callback_data: 'menu:buy', style: $style('buy')),
            'services' => new InlineKeyboardButton($name('services'), callback_data: 'menu:services', style: $style('services')),
            'wallet' => new InlineKeyboardButton($name('wallet'), callback_data: 'menu:wallet', style: $style('wallet')),
            'invite' => new InlineKeyboardButton($name('invite'), callback_data: 'menu:invite', style: $style('invite')),
            'support' => new InlineKeyboardButton($name('support').$this->unreadBadge($context), callback_data: 'menu:support', style: $style('support')),
            'account' => new InlineKeyboardButton($name('account'), callback_data: 'menu:account', style: $style('account')),
        ];

        // «📚 راهنما» opens a screen that says «nothing here yet» for a shop with neither a FAQ nor an
        // app link — a door to an empty room. Drawn only when there is something behind it.
        if (self::helpAvailable($context->tenant)) {
            $buttons['help'] = new InlineKeyboardButton($name('help'), callback_data: 'menu:help', style: $style('help'));
        }
        if ($context->tenant->switch('trial', true)) {
            $buttons['trial'] = new InlineKeyboardButton($name('trial'), callback_data: 'menu:trial', style: $style('trial'));
        }
        if (OfferCode::source($context->tenant)->branding['lottery']['enabled'] ?? false) {
            $buttons['lottery'] = new InlineKeyboardButton($name('lottery'), callback_data: 'menu:lottery', style: $style('lottery'));
        }
        // Telegram Mini-App. MiniApp::url() is null unless the shop offers it AND there is a public
        // HTTPS address to load it from — the same question the page controller and the bot's own menu
        // button ask, so the three cannot disagree about whether this shop has one.
        $miniAppUrl = MiniApp::url($context->tenant);
        if ($miniAppUrl !== null) {
            $buttons['miniapp'] = new InlineKeyboardButton(
                $name('miniapp'),
                web_app: new WebAppInfo(url: $miniAppUrl),
                style: $style('miniapp'),
            );
        }

        // «🛍 سرویس‌های آماده» — the product shelf «خرید سرویس» also lists, one tap from here. Only
        // while there is something on it this customer may buy (and selling is open): a door to an
        // empty room is worse than no door. Whether the seller wants it at all is the layout's
        // on/off, which ships off (MainMenuLayout::DEFAULT_HIDDEN) — visibleRows() applies it.
        // Asked FIRST, because this runs on every main-menu render of every shop and the shelf is a
        // handful of queries: a button that is off in nearly every shop must not cost them all that
        // to be left out. Dropping it from the map changes nothing drawn — visibleRows() would have
        // dropped it anyway.
        if (MainMenuLayout::isVisible($layout, 'store') && app(BuyScreen::class)->storeOffered($context->tenant, $context->user())) {
            $buttons['store'] = new InlineKeyboardButton($name('store'), callback_data: 'menu:store', style: $style('store'));
        }

        // The shop's own buttons, last in the map and placed by the layout like everything else.
        // A `url` kind is a link Telegram opens itself; a `text` kind round-trips through one callback
        // that looks the message up — callback data is 64 bytes and a paragraph is not.
        foreach (CustomMenuButtons::of($context->tenant) as $id => $custom) {
            $buttons[$id] = $custom['kind'] === 'url'
                ? new InlineKeyboardButton($custom['label'], url: $custom['value'], style: $style($id))
                : new InlineKeyboardButton($custom['label'], callback_data: "cbtn:{$id}", style: $style($id));
        }

        return [$buttons, $miniAppUrl];
    }

    /** Does the help screen have anything to show — a question, or an app with a link? */
    public static function helpAvailable(Tenant $tenant): bool
    {
        $src = OfferCode::source($tenant);

        return HelpEntries::read($src, HelpEntries::FAQS) !== [] || HelpEntries::customerApps($src) !== [];
    }

    /**
     * A custom «text» button: send what the seller wrote.
     *
     * Looked up rather than carried, and looked up on the CURRENT tenant — an id in callback data is a
     * string in a message that stays on a customer's phone, so a button the shop deleted last month
     * must answer «nothing here» rather than whatever now holds that id.
     */
    public function customButton(BotContext $context, string $id): void
    {
        $custom = CustomMenuButtons::find($context->tenant, $id);

        if (! $custom) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر در دسترس نیست.', show_alert: true);

            return;
        }

        // A `url` button reaches this only from the BOTTOM keyboard: an inline url button is opened by
        // Telegram itself and never calls back. A reply-keyboard button cannot carry a link, so the
        // link is sent — the closest thing to «open it» that keyboard can do, and better than a tap
        // that silently does nothing.
        if ($custom['kind'] === 'url') {
            $context->bot->sendMessage(
                text: Ui::screen($custom['label'], $custom['value']),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton($custom['label'], url: $custom['value']))
                    ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->sendMessage(
            text: $custom['value'],
            reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Give this customer the bottom keyboard — but only if they do not already have this one.
     *
     * Every `/start` would otherwise be two messages instead of one, forever, to re-send a keyboard
     * that is already on their screen. ReplyMenu::fingerprint() is what makes «already have this
     * one» a question with an answer; see the class for why it is stamped on the customer.
     *
     * @param  list<string>  $available  the menu ids this shop currently offers
     */
    private function installReplyMenu(BotContext $context, array $available, bool $isAdmin, ?string $miniAppUrl): void
    {
        // In a group it would appear for every member, and the stamp would keep it from the admin's own chat.
        if (! PrivateOnlyButtons::here($context->bot)) {
            return;
        }

        $user = $context->user();
        $fingerprint = ReplyMenu::fingerprint($context->tenant, $available, $isAdmin);

        if (ReplyMenu::isInstalled($user, $fingerprint)) {
            return;
        }

        $keyboard = ReplyMenu::keyboard($context->tenant, $available, $isAdmin, $miniAppUrl);

        if ($keyboard === null) {
            // Switched off. Take back a keyboard we gave out; say nothing to somebody who never
            // had one, which is every customer of every shop that has never used this feature.
            if (! ReplyMenu::wasNeverInstalled($user)) {
                try {
                    $context->bot->sendMessage(text: '⌨️ منوی دکمه‌ای پایین غیرفعال شد.', reply_markup: new ReplyKeyboardRemove(true));
                } catch (Throwable $e) {
                    report($e);
                }
                ReplyMenu::remember($user, $fingerprint);
            }

            return;
        }

        try {
            $context->bot->sendMessage(text: '⌨️ منوی سریع فعال شد — از دکمه‌های زیر کادر پیام استفاده کنید.', reply_markup: $keyboard);
        } catch (Throwable $e) {
            report($e);

            return; // unstamped, so the next /start tries again
        }

        ReplyMenu::remember($user, $fingerprint);
    }

    /**
     * The `menu_miniapp` shortcut: the mini app, one tap away.
     *
     * A web_app button is opened by Telegram itself — there is no callback behind it to replay the
     * way the other shortcuts replay theirs — and a bot cannot open a web app on somebody's behalf.
     * So the link lands on a message whose one job is that button, labelled as the shop labels it.
     */
    public function openMiniApp(BotContext $context): void
    {
        $url = MiniApp::url($context->tenant);
        if ($url === null) {
            $this->mainMenuFallback($context);

            return;
        }

        $label = MainMenuLayout::buttonsFor($context->tenant)['miniapp'] ?? MainMenuLayout::BUTTONS['miniapp'];
        $context->bot->sendMessage(
            text: Ui::screen($label, 'برای باز کردن مینی‌اپ، دکمهٔ زیر را بزنید 👇'),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton($label, web_app: new WebAppInfo(url: $url)))
                ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main')),
        );
    }

    private function mainMenuFallback(BotContext $context): void
    {
        $context->bot->sendMessage(
            text: 'این بخش در حال حاضر در دسترس نیست.',
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main')),
        );
    }

    /** Questions and app links per page of the customer's help screen — one button each. */
    public const HELP_PER_PAGE = 10;

    /**
     * The customer's help: every question, then every app link, PAGED — one button an entry, and a
     * shop with a long FAQ passed Telegram's hundred-button cap, which refused the whole screen: the
     * seller who had written the most help was the one whose customers could read none of it.
     *
     * With questions in two or more categories it opens on the CATEGORIES instead (each one's
     * questions a tap away, see helpCategory()); with one group or none, the questions are shown
     * directly, exactly as before categories existed. The apps come after, grouped by platform, each
     * in the colour the seller gave its button.
     */
    public function help(BotContext $context, int $page = 0): void
    {
        $src = OfferCode::source($context->tenant);
        $faqs = $src->branding['faqs'] ?? [];
        $apps = $src->branding['apps'] ?? [];
        [$items, $total, $page] = $this->helpPage($context, $page);

        $kb = new InlineKeyboardMarkup;
        foreach ($items as $item) {
            // By the entry's id where it has one (Support\HelpEntries): this message stays in the
            // chat, and a position names another question once the admin deletes one above it.
            $kb->addRow(match ($item['kind']) {
                'faq' => new InlineKeyboardButton('❓ '.PremiumEmoji::truncate((string) ($item['entry']['q'] ?? ''), 50), callback_data: 'faq:'.$item['ref']),
                'cat' => new InlineKeyboardButton(
                    PremiumEmoji::truncate(HelpEntries::categoryLabel($item['entry']), 44).' ('.Num::persian((string) $item['entry']['count']).')',
                    callback_data: 'helpcat:'.$item['ref'],
                    style: HelpEntries::style($item['entry']),
                ),
                default => new InlineKeyboardButton(
                    self::appIcon($item['entry']).' '.($item['entry']['name'] ?? 'App'),
                    url: $item['entry']['url'],
                    style: HelpEntries::style($item['entry']),
                ),
            });
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "helppg:{$pg}", self::HELP_PER_PAGE);
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:main'));

        $text = (empty($faqs) && empty($apps))
            ? BotText::get($context->tenant, 'help_empty')
            : BotText::get($context->tenant, 'help_header');
        if ($total > self::HELP_PER_PAGE) {
            $text .= "\n\n📄 ".Pager::label($total, $page, self::HELP_PER_PAGE);
        }
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * One page of the help screen's entries — the questions (or their categories) first, then the
     * app links that have a link — for the inline screen and for its bottom-keyboard twin (ReplyNav),
     * so both show page 1 alike.
     *
     * @return array{0: list<array{kind: string, ref: ?string, entry: array<string, mixed>}>, 1: int, 2: int} items, total, page
     */
    public function helpPage(BotContext $context, int $page): array
    {
        $items = $this->helpItems($context);
        $total = count($items);
        $page = Pager::clamp($page, $total, self::HELP_PER_PAGE);

        return [array_slice($items, Pager::offset($page, self::HELP_PER_PAGE), self::HELP_PER_PAGE), $total, $page];
    }

    /** @return list<array{kind: string, ref: ?string, entry: array<string, mixed>}> */
    private function helpItems(BotContext $context): array
    {
        $src = OfferCode::source($context->tenant);
        $items = [];
        if (HelpEntries::usesCategories($src)) {
            foreach (HelpEntries::customerCategories($src) as $category) {
                $items[] = ['kind' => 'cat', 'ref' => $category['id'], 'entry' => $category];
            }
        } else {
            foreach ((array) ($src->branding['faqs'] ?? []) as $i => $f) {
                if (is_array($f)) {
                    $items[] = ['kind' => 'faq', 'ref' => HelpEntries::ref($f, $i), 'entry' => $f];
                }
            }
        }
        foreach (HelpEntries::customerApps($src) as $a) {
            $items[] = ['kind' => 'app', 'ref' => null, 'entry' => $a];
        }

        return $items;
    }

    /**
     * The questions of one category («none» = the uncategorised ones), paged. A category deleted or
     * emptied since the button was drawn answers so and falls back to the help screen.
     */
    public function helpCategory(BotContext $context, string $ref, int $page = 0): void
    {
        $src = OfferCode::source($context->tenant);
        $category = null;
        foreach (HelpEntries::customerCategories($src) as $c) {
            if ($c['id'] === $ref) {
                $category = $c;
            }
        }
        $questions = $this->categoryQuestions($context, $ref);
        if ($category === null || $questions === []) {
            $context->bot->answerCallbackQuery(text: 'این دسته دیگر سؤالی ندارد؛ راهنما به‌روز شد.', show_alert: true);
            $this->help($context);

            return;
        }

        $total = count($questions);
        $page = Pager::clamp($page, $total, self::HELP_PER_PAGE);
        $kb = new InlineKeyboardMarkup;
        foreach (array_slice($questions, Pager::offset($page, self::HELP_PER_PAGE), self::HELP_PER_PAGE) as $item) {
            $kb->addRow(new InlineKeyboardButton('❓ '.PremiumEmoji::truncate((string) ($item['entry']['q'] ?? ''), 50), callback_data: 'faq:'.$item['ref']));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "helpcatpg:{$ref}:{$pg}", self::HELP_PER_PAGE);
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $this->helpPageOf($context, 'cat', $ref)));

        $context->bot->editMessageText(
            text: Ui::screen(HelpEntries::categoryLabel($category), 'سؤال خود را انتخاب کنید:')
                .($total > self::HELP_PER_PAGE ? "\n\n📄 ".Pager::label($total, $page, self::HELP_PER_PAGE) : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function faq(BotContext $context, string $ref): void
    {
        $src = OfferCode::source($context->tenant);
        $faqs = $src->branding['faqs'] ?? [];
        $f = HelpEntries::find((array) $faqs, $ref);
        if (! $f) {
            $context->bot->answerCallbackQuery();

            return;
        }

        // Back to the page this question is on, not the first — inside its category when the help
        // opens on categories.
        if (HelpEntries::usesCategories($src)) {
            $cat = HelpEntries::categoryOf($f, HelpEntries::read($src, HelpEntries::CATEGORIES));
            $at = 0;
            foreach ($this->categoryQuestions($context, $cat) as $n => $item) {
                if ($item['entry'] === $f) {
                    $at = intdiv($n, self::HELP_PER_PAGE);
                    break;
                }
            }
            $back = $at > 0 ? "helpcatpg:{$cat}:{$at}" : "helpcat:{$cat}";
        } else {
            $back = $this->helpPageOf($context, 'faq', $f);
        }

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $back));
        $context->bot->editMessageText(text: "❓ {$f['q']}\n\n{$f['a']}", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * One category's questions, in the admin's order, each with the ref its button carries.
     *
     * @return list<array{ref: string, entry: array<string, mixed>}>
     */
    private function categoryQuestions(BotContext $context, string $ref): array
    {
        $src = OfferCode::source($context->tenant);
        $categories = HelpEntries::read($src, HelpEntries::CATEGORIES);
        $out = [];
        foreach ((array) ($src->branding['faqs'] ?? []) as $i => $f) {
            if (is_array($f) && HelpEntries::categoryOf($f, $categories) === $ref) {
                $out[] = ['ref' => HelpEntries::ref($f, $i), 'entry' => $f];
            }
        }

        return $out;
    }

    /** The help screen page holding an item — a question (by entry) or a category (by id). */
    private function helpPageOf(BotContext $context, string $kind, mixed $needle): string
    {
        $at = 0;
        foreach ($this->helpItems($context) as $n => $item) {
            $match = $kind === 'faq'
                ? $item['kind'] === 'faq' && $item['entry'] === $needle
                : $item['kind'] === 'cat' && $item['ref'] === $needle;
            if ($match) {
                $at = intdiv($n, self::HELP_PER_PAGE);
                break;
            }
        }

        return $at > 0 ? "helppg:{$at}" : 'menu:help';
    }

    /** An app's button icon: its platform's, or the old «📥» for one saved before platforms existed. */
    private static function appIcon(array $app): string
    {
        return HelpEntries::PLATFORMS[HelpEntries::platformOf($app)][0];
    }
}
