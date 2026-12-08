<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Type what you are looking for; get the button.
 *
 * ── Why a tree needs a search ───────────────────────────────────────────────────────────────
 *
 * «در خیلی قسمت‌های ادمین گیج می‌شوند و پیدا کردن آپشن‌ها سخت است.»
 *
 * Grouping helps only the operator who can guess the group. Roughly seventy destinations sit two or
 * three taps down, and the guess is genuinely hard for the ones that could plausibly live in two
 * places: «مهلت تمدید» is a catalogue number and reads like a setting, «تعمیرات» is an announcement
 * and lives with the alerts, «کش‌بک» is a promotion paid out of the payment rails. An operator who
 * guesses wrong pays for it in taps, and there was nothing to type.
 *
 * So: one word, and the destinations that match it as buttons. Every result is scope-filtered, so
 * the search never surfaces a door this admin cannot open — the same rule the hubs follow.
 *
 * ── It also answers a message nobody armed ──────────────────────────────────────────────────
 *
 * An admin who types «تخفیف» into the chat with no wizard running used to be told «برای شروع دستور
 * /start را بزنید», which is both unhelpful and untrue — they are already started. `handleFallback`
 * routes that message here instead. Only for admins, only in a private chat, and only when no step
 * is armed and the text is not a menu button: a wizard's answer belongs to the wizard.
 */
class AdminSearchScreen extends BotScreen
{
    /** Fewer than this and every second word matches everything. */
    private const MIN_LENGTH = 2;

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, 'adminfind');

        $context->bot->editMessageText(
            text: Ui::screen('🔎 جستجو در پنل مدیریت',
                'نام چیزی که دنبالش هستید را بفرستید و مستقیم به همان صفحه بروید.',
                '',
                'برای نمونه: «تخفیف»، «کارت به کارت»، «مهلت تمدید»، «کانال»، «تست رایگان».',
                '',
                '🆔 آیدی عددی مشتری یا شمارهٔ پیگیری سفارش را هم می‌توانید همین‌جا بچسبانید.',
                '',
                'ℹ️ همین کار را بدون این صفحه هم می‌توانید بکنید — هر وقت وسط پنل بودید، کافی است کلمه را تایپ کنید.',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The armed step: an admin who opened «جستجو» and then typed. */
    public function run(BotContext $context, BotUser $admin, string $query): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $context->bot->sendMessage(...$this->results($context, $query));
    }

    /**
     * The unarmed case: an admin simply typed something into the chat.
     *
     * Returns false when nothing matched, so the fallback can fall through to whatever it would have
     * said otherwise. A search that answers «چیزی پیدا نشد» to every stray «سلام» would turn the
     * shop's own chat into a broken search box.
     */
    public function fromLooseText(BotContext $context, string $query): bool
    {
        if (! $this->guards->isAdmin($context->tenant, $context->telegramId())) {
            return false;
        }

        $records = $this->recordHits($context, $query);
        $hits = $this->hits($context, $query);
        if ($records === [] && $hits === []) {
            return false;
        }

        $context->bot->sendMessage(...($records !== []
            ? $this->renderRecords($query, $records, $hits)
            : $this->render($query, $hits, hint: true, tenant: $context->tenant)));

        return true;
    }

    /** @return array{text:string, reply_markup:InlineKeyboardMarkup} */
    private function results(BotContext $context, string $query): array
    {
        // A record first, the menu second — see recordHits().
        $records = $this->recordHits($context, $query);
        if ($records !== []) {
            return $this->renderRecords($query, $records, $this->hits($context, $query));
        }

        return $this->render($query, $this->hits($context, $query), hint: false, tenant: $context->tenant);
    }

    /**
     * The thing the operator pasted, rather than the menu they might have meant.
     *
     * This box searched the ADMIN MENU and nothing else, so the commonest search in a support
     * conversation went nowhere: somebody sends «۵۵۵۱۲۳۴۵۶» or a tracking code, the operator pastes
     * it, and the bot answered «چیزی پیدا نشد» about a customer it knows perfectly well. There were
     * three separate searches in the shop — the menu here, customers under «🔍 جستجوی مشتری», and a
     * customer's own services — and the one you needed depended on what you had in your clipboard.
     *
     * The input decides: a long run of digits is a Telegram id, eight hex characters is a tracking
     * number, and anything else is a name — which is a customer search AND a menu search, because
     * «تخفیف» is a menu word and «علی» is a person and neither is ambiguous in practice.
     *
     * Every hit is scope-gated by the screen it links to, so this can only ever be a shortcut to a
     * door the admin could already open.
     *
     * @return list<array{label:string, cb:string, note:string}>
     */
    private function recordHits(BotContext $context, string $query): array
    {
        $query = trim(Num::normalize($query));
        if ($query === '') {
            return [];
        }

        $telegramId = $context->telegramId();
        $hits = [];

        // A Telegram id: six digits or more. Shorter runs are amounts and plan sizes, which people
        // also type into this box.
        if ($this->guards->hasScope($context->tenant, $telegramId, 'users')
            && preg_match('/^\d{6,}$/', $query) === 1) {
            $user = BotUser::where('tenant_id', $context->tenant->id)->where('telegram_id', (int) $query)->first();
            if ($user) {
                $hits[] = [
                    'label' => '👤 '.Ui::label(trim((string) ($user->first_name ?? '')) ?: (string) $user->telegram_id, 28),
                    'cb' => "auser:{$user->id}",
                    'note' => 'مشتری با آیدی '.$query,
                ];
            }
        }

        // A tracking number: eight hex characters, as HasTrackingNumber mints them.
        if ($this->guards->hasScope($context->tenant, $telegramId, 'users')
            && ($order = self::orderByTracking($context->tenant, $query))?->botUser) {
            $hits[] = [
                'label' => '🧾 سفارش '.strtoupper($query).' — '.Ui::label((string) ($order->botUser->first_name ?? '—'), 20),
                'cb' => "auser:{$order->botUser->id}",
                'note' => Ui::toman((int) $order->amount).' · '.Ui::orderStatus((string) $order->status),
            ];
        }

        return $hits;
    }

    /**
     * The order a pasted tracking number belongs to — eight hex characters, this shop's only — or null.
     *
     * Shared with the mini app's customer search, so «what counts as a tracking number» is one rule.
     */
    public static function orderByTracking(Tenant $tenant, string $query): ?Order
    {
        $query = trim(Num::normalize($query));
        if (preg_match('/^[0-9A-Fa-f]{8}$/', $query) !== 1) {
            return null;
        }

        return Order::where('tenant_id', $tenant->id)
            ->where('tracking_number', strtoupper($query))->with('botUser')->first();
    }

    /**
     * A record was found — lead with it, and keep the menu matches underneath.
     *
     * Both, because the two are not exclusive: an eight-character code is a tracking number and could
     * also be somebody's word, and dropping the menu results would make this box worse at the job it
     * already did.
     *
     * @param  list<array{label:string, cb:string, note:string}>  $records
     * @param  list<array<string,mixed>>  $menu
     * @return array{text:string, reply_markup:InlineKeyboardMarkup}
     */
    private function renderRecords(string $query, array $records, array $menu): array
    {
        $kb = InlineKeyboardMarkup::make();
        $lines = ['نتیجه‌های «'.Ui::clip($query, 40).'»:', ''];

        foreach ($records as $hit) {
            $kb->addRow(InlineKeyboardButton::make($hit['label'], callback_data: $hit['cb']));
            $lines[] = '• '.$hit['label'].' — '.$hit['note'];
        }

        if ($menu !== []) {
            $lines[] = '';
            $lines[] = '📂 در پنل مدیریت:';
            foreach ($menu as $item) {
                $kb->addRow(InlineKeyboardButton::make($item['label'], callback_data: $item['cb']));
                $lines[] = '• '.$item['label'].' — '.$item['blurb'];
            }
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        return ['text' => Ui::screen('🔎 جستجو', ...$lines), 'reply_markup' => $kb];
    }

    /** @return list<array<string,mixed>> */
    private function hits(BotContext $context, string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }

        // Every destination in the map is owner-only; inside a reseller's own bot they belong to the
        // parent shop, so there is nothing here to find (AdminMap::opener says no to all of them).
        return AdminMap::search($query, AdminMap::opener($context->tenant, $context->telegramId(), $this->guards));
    }

    /**
     * @param  list<array<string,mixed>>  $hits
     * @return array{text:string, reply_markup:InlineKeyboardMarkup}
     */
    private function render(string $query, array $hits, bool $hint, Tenant $tenant): array
    {
        $query = Ui::clip($query, 40);
        $kb = InlineKeyboardMarkup::make();

        if ($hits === []) {
            $kb->addRow(InlineKeyboardButton::make('🔎 جستجوی دوباره', callback_data: 'admin:find'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

            return [
                'text' => Ui::screen('🔎 جستجو',
                    'برای «'.$query.'» چیزی پیدا نشد.',
                    '',
                    'با یک کلمهٔ ساده‌تر امتحان کنید — «تخفیف» به‌جای «کد تخفیف درصدی»، «پنل» به‌جای نام پنل.',
                ),
                'reply_markup' => $kb,
            ];
        }

        $lines = ['نتیجه‌های «'.$query.'»:', ''];
        foreach ($hits as $item) {
            // Not a hub this shop hides («🏪 نوع فروشگاه»): «در بخش 🖥 سرورها و پلن‌ها» there names a door it has not.
            $where = $item['hub'] !== null && AdminMap::hubOffered($tenant, $item['hub']) ? AdminMap::HUBS[$item['hub']]['title'] : '';
            $kb->addRow(InlineKeyboardButton::make($item['label'], callback_data: $item['cb']));
            $lines[] = '• '.$item['label'].' — '.$item['blurb'];
            if ($where !== '') {
                $lines[] = '   ↳ در بخش '.$where;
            }
        }

        if ($hint) {
            $lines[] = '';
            $lines[] = 'ℹ️ هر وقت دنبال چیزی بودید، همین‌طور نامش را تایپ کنید.';
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        return ['text' => Ui::screen('🔎 جستجو', ...$lines), 'reply_markup' => $kb];
    }
}
