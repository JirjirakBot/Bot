<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\SyntheticTap;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Support\BotText;
use App\Support\Jalali;
use App\Support\LinkTrace;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PurchaseReport;
use App\Support\ServiceView;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The customer's own list: services they hold, and orders they placed.
 *
 * Two lists, deliberately separate. A service is a thing that works right now and has an expiry; an
 * order is a receipt. Merging them produces a list where half the rows are actionable and half are
 * history, and the customer has to read each one to find out which.
 */
class MyServicesScreen extends BotScreen
{
    public function index(BotContext $context, int $page = 0): void
    {
        $user = $context->user();

        // Paged: `take(20)` meant a customer with more than twenty configs simply could not reach
        // the rest — they were absent from the screen with nothing to say so.
        $total = $user->accounts()->count();
        $page = Pager::clamp($page, $total);
        $accounts = $user->accounts()->with(['location', 'order.plan'])->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        // A service is named for its panel account, and that name is only unique per PANEL. A
        // customer with one service on each of four nodes therefore saw the same string four times
        // and could not tell which button was the service they were actually using.
        $labels = Ui::accountLabels($accounts);

        $kb = InlineKeyboardMarkup::make();

        self::addServiceRows($kb, $accounts, $labels, Switches::enabled($context->tenant, self::TWO_PER_ROW));
        Pager::addNav($kb, $total, $page, fn (int $p) => "svcpage:{$p}");
        // Offered once the list stops fitting on a screen. A customer with three services can see
        // all three; a reseller holding forty is paging through them looking for «the one I called
        // ali-office», which is a search, and until now the only way to do it was to page.
        if ($total > Pager::PER_PAGE) {
            $kb->addRow(InlineKeyboardButton::make('🔍 جستجوی سرویس', callback_data: 'svcfind'));
        }
        // Out of time or out of volume: one tap clears them, instead of a confirm per service.
        $finished = $user->accounts()->whereIn('status', ServiceScreen::FINISHED)->count();
        if ($finished > 0) {
            $kb->addRow(InlineKeyboardButton::make('🧹 حذف سرویس‌های تمام‌شده ('.Num::persian((string) $finished).')', callback_data: 'svcclean'));
        }
        // Let the customer adopt a config they already own (created outside the bot) so they
        // can renew/manage it here.
        if ($context->tenant->switch('import_config', true)) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن سرویس قبلی', callback_data: 'svcimport'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));

        $text = $accounts->isEmpty()
            ? BotText::get($context->tenant, 'services_empty')
            : BotText::get($context->tenant, 'services_list');
        // Only say "page 2 of 3" when there is more than one page, so a one-service customer
        // sees no clutter.
        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $text .= "\n\n📄 {$nav}";
        }
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «📦 دکمه‌های «سرویس‌های من» دوتایی» on «📐 چیدمان منو». On by default — two to a row; a shop
     * whose customers hold one or two services each may prefer the full-width buttons.
     */
    public const TWO_PER_ROW = 'services_two_per_row';

    /** A label longer than this does not share its row: half a row would cut off what tells it apart. */
    public const PAIR_MAX = 18;

    /**
     * The services, two to a row — the list was one long column, a screen of scrolling for a
     * customer with a handful of services.
     *
     * Only short labels are paired. A long one is usually long BECAUSE it carries what tells it apart
     * («alice_1000001 — آلمان», see Ui::accountLabels), and Telegram cuts a button's text at the
     * END — so half a row would drop exactly that part and leave two buttons that read the same. Such
     * a label keeps a row of its own; the order of the list is never changed to make pairs.
     *
     * @param  iterable<Account>  $accounts
     * @param  array<int, string>  $labels
     */
    public static function addServiceRows(InlineKeyboardMarkup $kb, iterable $accounts, array $labels, bool $pair = true): void
    {
        $waiting = null;
        foreach ($accounts as $a) {
            $label = $labels[$a->id];
            $button = InlineKeyboardButton::make(Ui::accountDot($a).' '.$label, callback_data: "svc:{$a->id}");

            if (! $pair || mb_strlen($label) > self::PAIR_MAX) {
                if ($waiting !== null) {
                    $kb->addRow($waiting);
                    $waiting = null;
                }
                $kb->addRow($button);

                continue;
            }

            if ($waiting === null) {
                $waiting = $button;

                continue;
            }

            $kb->addRow($waiting, $button);
            $waiting = null;
        }

        if ($waiting !== null) {
            $kb->addRow($waiting);
        }
    }

    /**
     * The customer's own purchase history (🧾 سوابق خرید).
     *
     * Admins could always look an order up by tracking number; the person who actually placed it
     * could not see it anywhere. That tracking number is what support asks for, so the customer
     * needs a screen that shows it — plus what they paid and how the order ended.
     */
    public function orders(BotContext $context, int $page = 0): void
    {
        $user = $context->user();

        // Zero-amount bookkeeping orders (family children, gift claims, referral free-days, bulk
        // gifts) are not purchases the customer made — showing them as «۰ تومان» rows would just
        // be noise. Trials are kept: the customer did ask for those.
        $query = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->where(fn ($q) => $q->where('amount', '>', 0)->orWhere('meta->trial', true))
            ->whereNotIn('status', ['canceled']);

        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $orders = $query->with('plan')->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $lines = ['🧾 سوابق خرید', '━━━━━━━━━━━━━━'];
        if ($orders->isEmpty()) {
            $lines[] = 'هنوز خریدی ثبت نشده است.';
        } else {
            foreach ($orders as $o) {
                // One naming for an order, the report's — it knows a panel seat from a service.
                $what = PurchaseReport::what($o);
                $lines[] = $this->orderDot((string) $o->status).' '.$what
                    .' · '.number_format((int) $o->amount).' تومان';
                $lines[] = '   🏷 '.$o->tracking_number
                    .' · '.Ui::orderStatus((string) $o->status)
                    .' · '.Jalali::date($o->created_at);
            }
        }
        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => "ordpage:{$p}");
        // A date range, with totals and a file — see PurchaseReportScreen.
        if ($total > 0) {
            $kb->addRow(InlineKeyboardButton::make('🧾 گزارش بازهٔ زمانی', callback_data: 'ordrep'));
        }
        $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── finding one service among many ─────────────────────────────────

    /**
     * «🔍 جستجوی سرویس» — ask for the words, then show only what matches.
     *
     * A service is named for its panel account, so a customer's list is a column of near-identical
     * strings: «alice_1000001» four times over, told apart only by a node name appended when
     * the bot notices the collision. Paging through that to reach the fortieth one is not a list, it
     * is a haystack — and the customer already knows the needle: the name they gave it, the country
     * they bought it for, or «the expired one».
     *
     * So the same words are matched against all of those: the name the customer chose, the panel
     * username, the node and its country, and the status in Persian. Whichever they happen to
     * remember is the one that works.
     */
    /**
     * A subscription link pasted into the chat: open that service, or say what it is.
     *
     * Customers paste their link to ask «چقدر مونده؟». It is matched on its credential (LinkTrace),
     * among this shop's services only. The owner gets the service itself; anybody else holding the
     * link sees what the link already tells them — usage and expiry — and nothing to manage.
     *
     * @return bool false when the text is not a subscription link, so the caller answers as before
     */
    public function fromLink(BotContext $context, string $text): bool
    {
        $needle = LinkTrace::isUrl($text) ? LinkTrace::needle($text) : null;
        if ($needle === null) {
            return false;
        }

        $account = Account::where('tenant_id', $context->tenant->id)
            ->where(fn ($q) => $q->whereRaw("subscription_url LIKE ? ESCAPE '!'", [LinkTrace::contains($needle)])
                ->orWhere('sub_token', $needle))
            ->first();

        if (! $account) {
            $context->bot->sendMessage(text: '🔎 این لینک بین سرویس‌های این فروشگاه پیدا نشد.', reply_markup: $this->backTo('menu:services', '📦 سرویس‌های من'));

            return true;
        }

        if ((int) $account->bot_user_id === (int) $context->user()->id) {
            if (! SyntheticTap::open($context->bot, "svc:{$account->id}")) {
                $context->bot->sendMessage(text: '📦 این لینک مال سرویس خودتان است.', reply_markup: $this->backTo("svc:{$account->id}", '📦 مشاهده سرویس'));
            }

            return true;
        }

        $context->bot->sendMessage(
            text: Ui::screen('🔎 اطلاعات لینک',
                Ui::accountDot($account).' '.Ui::accountName($account),
                ServiceView::statusLine($account),
                '',
                'این سرویس در حساب دیگری ثبت شده است؛ تمدید و مدیریت آن از حساب صاحب سرویس انجام می‌شود.',
            ),
            reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'),
        );

        return true;
    }

    public function askSearch(BotContext $context): void
    {
        $user = $context->user();
        $this->wizard->arm($user, 'svcfind');

        $context->bot->editMessageText(
            text: Ui::screen('🔍 جستجوی سرویس',
                'چند حرف از آنچه به یاد دارید را بفرستید:',
                '',
                Ui::field('🏷', 'نام سرویس', 'نامی که خودتان گذاشته‌اید'),
                Ui::field('🌍', 'لوکیشن', 'مثلاً «آلمان» یا «هلند»'),
                Ui::field('🔖', 'وضعیت', '«فعال»، «منقضی» یا «قطع»'),
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The words arrived: remember them and show the first page of what they match. */
    public function search(BotContext $context, BotUser $user, string $term): void
    {
        $term = self::searchTerm($term);

        if ($term === null) {
            $this->wizard->arm($user, 'svcfind');
            $context->bot->sendMessage(
                text: '❌ حداقل ۲ حرف بفرستید:',
                reply_markup: $this->stepKeyboard($user),
            );

            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => null,
            // Kept on the user so paging the RESULTS does not have to carry the words in callback
            // data, where they would be truncated, re-encoded, and readable by anyone.
            'svc_search' => $term,
        ])]);

        $this->results($context, 0, send: true);
    }

    /** The words as the search takes them — cleaned, clipped to what is kept — or null under two characters. */
    public static function searchTerm(string $typed): ?string
    {
        $term = trim(Ui::clean($typed));

        return mb_strlen($term) < 2 ? null : mb_substr($term, 0, 60);
    }

    /** One page of search results. */
    public function results(BotContext $context, int $page = 0, bool $send = false): void
    {
        $user = $context->user();
        $term = trim((string) ($user->meta['svc_search'] ?? ''));

        if ($term === '') {
            $this->index($context);

            return;
        }

        $query = $this->matching($user, $term);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $accounts = $query->with('location')->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $labels = Ui::accountLabels($accounts);
        $kb = InlineKeyboardMarkup::make();
        self::addServiceRows($kb, $accounts, $labels, Switches::enabled($context->tenant, self::TWO_PER_ROW));
        Pager::addNav($kb, $total, $page, fn (int $p) => "svcfindpage:{$p}", Pager::PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔍 جستجوی دیگر', callback_data: 'svcfind'))
            ->addRow(InlineKeyboardButton::make('📦 همهٔ سرویس‌ها', callback_data: 'menu:services'));

        $lines = [Ui::field('🔍', 'جستجو', $term)];
        if ($total === 0) {
            $lines[] = '';
            $lines[] = 'سرویسی با این عبارت پیدا نشد. نام دیگری را امتحان کنید یا همهٔ سرویس‌ها را ببینید.';
        } else {
            $lines[] = Ui::field('📦', 'نتیجه', Pager::label($total, $page));
        }

        $text = Ui::screen('🔍 نتیجهٔ جستجو', ...$lines);

        // A search entered by TYPING has no message of the bot's own to replace, so the first page
        // is sent; every page after it is a button tap on this screen and edits in place.
        if ($send) {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);

            return;
        }

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * This customer's services matching some words — by name, node, or status.
     *
     * Scoped to the customer's own accounts before anything else, so the search can never be a way
     * to read somebody else's list. The status words are translated rather than matched literally:
     * the column holds `active`/`expired`/`disabled`, and no customer types those.
     */
    public function matching(BotUser $user, string $term): HasMany
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
        $statuses = $this->statusesFor($term);

        return $user->accounts()->where(function ($q) use ($like, $statuses) {
            $q->where('meta->label', 'like', $like)
                ->orWhere('external_id', 'like', $like)
                ->orWhereHas('location', fn ($l) => $l->where('name', 'like', $like))
                ->orWhereHas('panel', fn ($p) => $p->where('name', 'like', $like));

            if ($statuses !== []) {
                $q->orWhereIn('status', $statuses);
            }
        });
    }

    /**
     * The service states these words could mean.
     *
     * «فعال» is what a customer types; `active` is what the column holds. Kept as a list rather than
     * a single value because «قطع» covers both a disabled service and one that ran out of traffic,
     * which is exactly the distinction the customer does not have and does not need.
     *
     * @return list<string>
     */
    private function statusesFor(string $term): array
    {
        $needle = mb_strtolower($term);

        foreach ([
            [['فعال', 'active'], ['active']],
            [['منقضی', 'تمام‌شده', 'expire'], ['expired']],
            [['قطع', 'غیرفعال', 'مسدود', 'disable', 'limit'], ['disabled', 'limited']],
        ] as [$words, $statuses]) {
            foreach ($words as $word) {
                if (mb_strpos($needle, mb_strtolower($word)) !== false) {
                    return $statuses;
                }
            }
        }

        return [];
    }

    /** Order status as a glanceable marker for the customer's history list. */
    private function orderDot(string $status): string
    {
        return match ($status) {
            'active' => '✅',
            'paid', 'provisioning' => '⏳',
            'pending' => '🕓',
            'failed' => '⚠️',
            'refunded' => '♻️',
            'canceled' => '❌',
            default => '•',
        };
    }
}
