<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\AdminInbox;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\SetupChecklist;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The admin area's front doors — the root menu and the hubs under it.
 *
 * A shop has roughly seventy admin screens. Listed flat that is a wall nobody reads; grouped into
 * servers and plans, money, people, marketing and settings, an operator can find the thing they came for. Kernel\AdminMap is the grouping, Support\AdminNav is where «back» returns to,
 * and this draws both.
 *
 * ── The hubs are rendered from a table, not written out here ────────────────────────────────
 *
 * Every row on every hub used to be hand-placed, and the two failures that produces are the ones this
 * file existed to prevent. A row could sit on a hub whose scope did not match the screen behind it —
 * «🆘 کانفیگ اضطراری» was on the marketing hub and guarded by `settings`, so a marketing admin saw
 * it, tapped it and was refused. And a hub could say nothing about what was inside it, so finding
 * «مهلت تمدید» meant opening hubs one after another and reading buttons.
 *
 * Now a hub is drawn by hub(): rows filtered by the viewer's scopes, and a body that lists each one
 * with a line saying what it is. The hub is an index you can read rather than a wall you tap through.
 *
 * ── Each hub shows only what its viewer may reach ───────────────────────────────────────────
 *
 * A scoped admin sees the sections their scopes cover and nothing else — at the root AND inside. Not
 * a courtesy: a hub that lists everything and refuses on tap teaches an operator that half the
 * buttons are lies, and they stop trusting the other half.
 *
 * A reseller's own bot has no hubs at all — those screens belong to the parent shop — so inside one
 * the root menu is the reseller panel instead.
 */
class AdminHubScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }

        // A reseller's own bot gets a scoped reseller panel, not the owner's full admin
        // (panels/catalog/pricing belong to the parent seller, not the reseller).
        if ($context->tenant->type === 'reseller') {
            app(ResellerMenuScreen::class)->show($context);

            return;
        }

        [$text, $kb] = $this->root($context);
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The same root menu, sent as a new message — what `/admin` opens.
     *
     * Reaching the panel used to mean /start, then finding «🔧 مدیریت ربات» among the customer's
     * menu buttons, which a seller running their shop from their phone does dozens of times a day.
     */
    public function open(BotContext $context): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }

        if ($context->tenant->type === 'reseller') {
            app(ResellerMenuScreen::class)->show($context);

            return;
        }

        [$text, $kb] = $this->root($context);
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /** @return array{0:string,1:InlineKeyboardMarkup} */
    private function root(BotContext $context): array
    {
        $counts = AdminInbox::counts($context->tenant);
        $pending = $counts['receipts'];

        $telegramId = (int) $context->bot->userId();
        $kb = InlineKeyboardMarkup::make();
        $lines = [];

        // ── «امروز» ──────────────────────────────────────────────────────────────────────────
        //
        // The backlog, in the one place an operator opens anyway. Every line here was previously
        // knowable only by walking into the hub that holds it or by catching the push notification
        // as it went past — and a muted channel made the second one nothing at all.
        //
        // Only what is actually waiting: a block that always lists four zeros is a block people stop
        // reading, and then the one day it says «۳» they do not see it either. Each row is filtered
        // by the viewer's own scopes, so a support agent is not told about refunds they cannot open.
        $visible = AdminInbox::visibleCounts($context->tenant, $telegramId, $this->guards, $counts);
        $today = array_filter([
            ($visible['tickets'] ?? 0) > 0 ? '🎫 '.Num::persian((string) $visible['tickets']).' تیکت منتظر پاسخ' : null,
            ($visible['receipts'] ?? 0) > 0 ? '📥 '.Num::persian((string) $visible['receipts']).' رسید در انتظار بررسی' : null,
            ($visible['refunds'] ?? 0) > 0 ? '📨 '.Num::persian((string) $visible['refunds']).' درخواست بازگشت وجه' : null,
            ($visible['panels'] ?? 0) > 0 ? '🔴 '.Num::persian((string) $visible['panels']).' سرور در دسترس نیست' : null,
        ]);
        if ($today !== []) {
            $lines[] = '📌 امروز';
            foreach ($today as $line) {
                $lines[] = $line;
            }
            $lines[] = '';
        }

        // The receipt queue keeps a row of its own: it carries a count, and it is the one row here
        // that is a task rather than a place. Shown at zero too — an operator has to be able to find
        // an empty queue, or they cannot tell «nothing waiting» from «I cannot find the queue».
        if ($this->guards->hasScope($context->tenant, $telegramId, 'finance')) {
            $kb->addRow(InlineKeyboardButton::make(
                '📥 رسیدهای در انتظار ('.Num::persian((string) $pending).')',
                callback_data: 'admin:requests',
            ));
        }

        // Right under the receipt queue, and blue, while the shop still has something open — otherwise a seller
        // never learns the recovery features exist. Drops off by itself once done or dismissed.
        if (SetupChecklist::shouldNag($context->tenant)) {
            $p = SetupChecklist::progress($context->tenant);
            $blocked = SetupChecklist::isBlocked($context->tenant);
            $kb->addRow(InlineKeyboardButton::make(
                ($blocked ? '⛔ راه‌اندازی' : '🚀 راه‌اندازی').' — '.Num::persian((string) $p['percent']).'٪',
                callback_data: 'admin:setup',
                style: Ui::PRIMARY,
            ));
            $lines[] = $blocked
                ? '⛔ فروشگاه هنوز نمی‌تواند بفروشد — «راه‌اندازی» را باز کنید.'
                : '🚀 راه‌اندازی '.Num::persian((string) $p['percent']).'٪ کامل شده.';
            $lines[] = '';
        }

        // Show a scoped admin only the hubs they can actually open. Listing all of them and refusing
        // on tap teaches nothing except that the panel is full of locked doors; a support agent
        // should simply see a panel that is about support. A hub that hangs inside another one is
        // not a root door, and a product the shop does not sell (🏪 نوع فروشگاه) is not shown at all.
        $allows = AdminMap::opener($context->tenant, $telegramId, $this->guards);
        $pair = [];
        foreach (AdminMap::HUBS as $callback => $hub) {
            if (isset($hub['parent']) || ! AdminMap::hubOffered($context->tenant, $callback, $allows)) {
                continue;
            }
            if (! $this->guards->hasAnyScope($context->tenant, $telegramId, AdminMap::scopesOf($callback))) {
                continue;
            }
            $badgeScope = AdminInbox::BADGE_SCOPES[$callback] ?? null;
            $badge = $badgeScope !== null && $this->guards->hasScope($context->tenant, $telegramId, $badgeScope)
                ? AdminInbox::badge($callback, $counts) : '';
            $lines[] = $hub['title'].$badge.' — '.$hub['blurb'];
            $pair[] = InlineKeyboardButton::make($hub['title'].$badge, callback_data: $callback);
            if (count($pair) === 2) {
                $kb->addRow(...$pair);
                $pair = [];
            }
        }
        if ($pair !== []) {
            $kb->addRow(...$pair);
        }

        $search = InlineKeyboardButton::make('🔎 جستجو', callback_data: 'admin:find');
        $kb->addRow($search);
        $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));

        $lines[] = '';
        $lines[] = '🔎 دنبال چیزی می‌گردید؟ نامش را همین‌جا تایپ کنید.';

        return [Ui::screen('🔧 مدیریت ربات', ...$lines), $kb];
    }

    /**
     * Any hub, drawn from AdminMap: the rows this admin may open, and a body that says what each is.
     *
     * One method for every hub, because the difference between them is data. Payments is the
     * exception and keeps its own screen — its rows are rails with an on/off beside each, which is a
     * layout, not a list.
     */
    public function hub(BotContext $context, string $key): void
    {
        $key = AdminMap::resolve($key);
        $meta = AdminMap::HUBS[$key] ?? null;
        if ($meta === null) {
            $context->bot->answerCallbackQuery(text: 'این بخش دیگر وجود ندارد. از «🔧 مدیریت ربات» دوباره وارد شوید.', show_alert: true);

            return;
        }

        // Asked without a scope, then widened by hand: requireOwner() can only test ONE scope, and a
        // hub gathers several — «کاتالوگ و قیمت» holds both `catalog` and `panels`, «مشتریان و
        // پشتیبانی» both `users` and `tickets`. Naming either one here would refuse the admin who
        // holds the other, which is the person the second scope exists for.
        if (! $this->requireOwner($context)) {
            return;
        }

        $telegramId = (int) $context->bot->userId();
        if (! $this->guards->hasAnyScope($context->tenant, $telegramId, AdminMap::scopesOf($key))) {
            $context->bot->answerCallbackQuery(text: 'دسترسی این بخش به شما داده نشده است.', show_alert: true);

            return;
        }

        $allows = AdminMap::opener($context->tenant, $telegramId, $this->guards);

        $rows = AdminMap::rows($key, $allows);

        $kb = InlineKeyboardMarkup::make();
        $lines = [$meta['lead'], ''];
        foreach ($rows as $row) {
            $kb->addRow(...array_map(
                fn (array $item) => InlineKeyboardButton::make(
                    $item['label'],
                    callback_data: $item['cb'],
                    style: ($item['style'] ?? null) === 'primary' ? Ui::PRIMARY : null,
                ),
                $row,
            ));
            foreach ($row as $item) {
                $lines[] = '• '.$item['label'].' — '.$item['blurb'];
            }
        }

        // The public API documentation: maintenance only. A URL button, so there is nothing to
        // route; the page itself holds no shop data.
        if ($key === 'admin:tools') {
            $kb->addRow(InlineKeyboardButton::make('📚 مستندات API', url: rtrim((string) config('app.url'), '/').'/docs/api'));
        }

        // A hub inside another one returns to it, not to the root it never hung off.
        $parent = $meta['parent'] ?? null;
        $kb->addRow($parent !== null
            ? AdminNav::sectionBack($context->tenant, $parent)
            : InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        $context->bot->editMessageText(text: Ui::screen($meta['title'], ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // Named doors onto hub(). They exist so the wiring and CancelRouter can name a method rather
    // than a method-plus-argument, and so a hub's callback stays greppable from its screen.

    public function vpn(BotContext $context): void
    {
        $this->hub($context, 'admin:vpn');
    }

    public function money(BotContext $context): void
    {
        $this->hub($context, 'admin:money');
    }

    /** The old «🗂 کاتالوگ و قیمت» door — its screens are «🖥 سرورها و پلن‌ها» now (AdminMap::ALIASES). */
    public function catalog(BotContext $context): void
    {
        $this->hub($context, 'admin:catalog');
    }

    public function people(BotContext $context): void
    {
        $this->hub($context, 'admin:people');
    }

    public function growth(BotContext $context): void
    {
        $this->hub($context, 'admin:growth');
    }

    /** The old «📊 گزارش‌ها و مالی» door — now «💳 پرداخت و مالی». */
    public function finance(BotContext $context): void
    {
        $this->hub($context, 'admin:finance');
    }

    public function config(BotContext $context): void
    {
        $this->hub($context, 'admin:config');
    }

    /** «🎨 ظاهر ربات» — menu layout, texts, premium emoji and the mini-app's look. */
    public function look(BotContext $context): void
    {
        $this->hub($context, 'admin:look');
    }

    public function tools(BotContext $context): void
    {
        $this->hub($context, 'admin:tools');
    }
}
