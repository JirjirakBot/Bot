<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\UserGroup;
use App\Support\AdminNav;
use App\Support\BankCards;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The bank cards a shop collects card-to-card payments on.
 *
 * A collection, so it is a list with an add button and a screen per card, not a settings form — cards
 * get lost, frozen, and rotated, and a shop that can only hold one has an outage every time its bank
 * has a bad day. Several active cards also spread the incoming volume, which is what keeps a personal
 * account from looking like a business to the bank.
 *
 * A card can also be PAUSED («⏸ غیرفعال کردن») instead of deleted — the everyday case is a card the
 * bank blocked for a day. It keeps its holder, group and history and is simply not offered to
 * customers (BankCards::active) until it is switched back on; invoices already issued against it
 * carry the number in their own payload and are reviewed as before.
 *
 * ── Two validations, for two different mistakes ─────────────────────────────────────────────
 *
 * The number must be sixteen digits AND pass the Luhn check digit those sixteen digits carry — see
 * isValidNumber(). Length alone let a single transposed pair through, and the shop then printed that
 * number on every card-to-card invoice: customers pay a stranger, the deposits never appear in the
 * statement, and the first evidence is an angry message days later. The holder name is required for
 * the neighbouring reason — Iranian banks show the payee to the sender, and a mismatch between the
 * name shown and the name the shop advertises reads as fraud to the customer.
 *
 * `card_exact_amount` lives here too. It makes each invoice a slightly odd figure so two customers
 * paying the same plan in the same minute are still tellable apart in the bank statement — the only
 * thing that makes automatic matching possible, and the reason it ships off: it changes what
 * customers are asked to pay.
 */
class PayCardScreen extends BotScreen
{
    /** Telegram's ceiling on a message's text, counted after entities are parsed. */
    private const MESSAGE_LIMIT = 4096;

    /**
     * The length Telegram measures: UTF-16 code units of the text with its HTML markup parsed away.
     * An emoji is two units, so mb_strlen() under-counts exactly the characters this screen uses.
     */
    private static function telegramLength(string $html): int
    {
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return intdiv(strlen((string) mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')), 2);
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $cards = BankCards::of($context->tenant);

        $on = $context->tenant->switch('payment_card', true);
        $exact = $context->tenant->switch('card_exact_amount', false);
        $protect = $context->tenant->switch('card_protect', false);

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(
                $on ? '🟢 کارت‌به‌کارت: فعال' : '🔴 کارت‌به‌کارت: غیرفعال',
                callback_data: 'admin:cardstatus',
            ))
            ->addRow(new InlineKeyboardButton(
                $exact ? '🎯 مبلغ دقیق (شناسه پرداخت): روشن' : '⭕️ مبلغ دقیق (شناسه پرداخت): خاموش',
                callback_data: 'admin:cardexact',
            ))
            ->addRow(new InlineKeyboardButton(
                $protect ? '🛡 جلوگیری از اسکرین‌شات و فوروارد: روشن' : '⭕️ جلوگیری از اسکرین‌شات و فوروارد: خاموش',
                callback_data: 'admin:cardprotect',
            ));

        // The cards are listed in the TEXT, and each gets ONE wide button that opens it. They used to
        // be three buttons side by side — number, audience, 🗑 — and a third of a phone's width cut
        // the number down to «50…», so the seller could not tell which row was which card: «شماره
        // کارت مشخص نیست». The text has room for the whole number in its printed four-digit groups,
        // and every per-card action now lives on the card's own screen (detail()).
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->pluck('name', 'id');
        $panels = $context->tenant->panels()->pluck('name', 'id');
        $list = [];
        $compact = [];
        foreach ($cards as $i => $c) {
            $active = BankCards::isActive($c);
            $panelIds = BankCards::panelIds($c);
            $line = Jalali::digits((string) ($i + 1)).') '.($active ? '🟢' : '⚪️').' '.BankCards::format((string) $c['number'])
                .($active ? '' : ' <i>(غیرفعال)</i>');
            $compact[] = $line;
            $list[] = $line;
            $list[] = '      👤 '.e(Ui::clip((string) ($c['holder'] ?? '—'), 40)).' · '.e(Ui::clip($this->audience($c, $groups), 40))
                // Said only for a card that is kept for one section: «همه بخش‌ها» on every row of a
                // shop that never uses sections is noise on a list whose job is telling cards apart.
                .(BankCards::sections($c) !== [] ? ' · 🏪 '.BankCards::sectionLabel($c) : '')
                .($panelIds !== [] ? ' · 🖥 '.e(Ui::clip($this->panelNames($panelIds, $panels), 30)) : '');

            $kb->addRow(new InlineKeyboardButton(
                $this->rowLabel($i, $c),
                callback_data: 'cardview:'.BankCards::ref($i, $c),
            ));
        }
        $kb->addRow(new InlineKeyboardButton('➕ افزودن کارت', callback_data: 'cardadd', style: Ui::PRIMARY));
        $kb->addRow(SettingsScreen::railBack($context->tenant, 'card'));

        $activeCount = count(BankCards::active($context->tenant));
        $head = "💳 کارت‌های بانکی\n━━━━━━━━━━━━━━\n"
            .'وضعیت درگاه: '.($on ? '🟢 فعال' : '🔴 غیرفعال')."\n"
            .'مبلغ دقیق: '.($exact ? '🎯 روشن' : '⭕️ خاموش')."\n"
            .'محافظت از پیام کارت: '.($protect ? '🛡 روشن' : '⭕️ خاموش')."\n\n"
            .$this->noActiveCardWarning($context, $cards)
            .$this->noOpenCardWarning($context);
        $listing = fn (array $lines, bool $help) => empty($cards)
            ? "کارتی ثبت نشده است؛ تا کارتی اضافه نکنید، کارت‌به‌کارت به مشتریان نمایش داده نمی‌شود. با «➕ افزودن کارت» اولین کارت را اضافه کنید.\n\n"
            : '📋 کارت‌ها ('.Jalali::digits((string) count($cards)).' کارت، '.Jalali::digits((string) $activeCount)." فعال):\n"
                .implode("\n", $lines)."\n\n"
                .($help
                    ? "هنگام خرید، یکی از کارت‌های 🟢 فعال به‌صورت تصادفی به مشتری نمایش داده می‌شود؛ کارت ⚪️ غیرفعال نمایش داده نمی‌شود ولی با همهٔ تنظیماتش می‌ماند.\n"
                        ."برای غیرفعال/فعال کردن، تعیین گروه، ویرایش یا حذف، روی دکمهٔ همان کارت بزنید.\n\n"
                        .'👥 اگر کارتی به یک گروه کاربری اختصاص داده شود، اعضای آن گروه فقط همان کارت(ها) را می‌بینند؛ '
                        ."بقیه مشتریان کارت‌های «🌐 همه» را می‌بینند.\n"
                        .'🏪 هر کارت را می‌توانید برای یک یا چند بخش (VPN، سرویس‌های آماده) بگذارید؛ آن کارت برای بخش‌های دیگر نمایش داده نمی‌شود. '
                        ."بخشی که کارت خودش را ندارد، کارت‌های «همه بخش‌ها» را می‌بیند.\n\n"
                    : "برای جزئیات، غیرفعال/فعال کردن، گروه یا حذف، روی دکمهٔ همان کارت بزنید.\n\n");
        $help = "🎯 «مبلغ دقیق» چیست؟\nبه مبلغ هر فاکتور چند تومان یکتا اضافه می‌شود (مثلاً ۲۵۰,۰۰۰ → ۲۵۰,۳۴۷).\n"
            ."چون واریز بانکی شمارهٔ سفارش ندارد، همین «مبلغ» است که مشخص می‌کند پول برای کدام سفارش است.\n"
            .'✅ بررسی رسیدها را سریع‌تر می‌کند.'
            ."\n\n🛡 «جلوگیری از اسکرین‌شات و فوروارد»: پیام شماره کارت به‌صورت پیام محافظت‌شده فرستاده می‌شود؛ "
            .'تلگرام اجازهٔ فوروارد، ذخیره و (در اپ‌های رسمی) اسکرین‌شات از آن را نمی‌دهد. دکمهٔ کپی شماره کارت کار می‌کند.';

        // Telegram refuses a message over 4096 characters, and a refused edit leaves the seller on a
        // screen that never opens — with no way to reach a card to delete it. Holder lines and the
        // explanations are what grow, so a long list sheds them, in that order; every card keeps its
        // full number in the text and its own button (whose screen has the holder) either way.
        $text = $head.$listing($list, true).$help;
        if (self::telegramLength($text) > self::MESSAGE_LIMIT) {
            $text = $head.$listing($list, false);
        }
        if (self::telegramLength($text) > self::MESSAGE_LIMIT) {
            $text = $head.$listing($compact, false);
        }
        $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /**
     * One card's own screen: the whole number, its holder and audience, and every action on it.
     *
     * Reached from the card's single row on the list. Pausing lives here and not on the list because
     * it is the action a seller reaches for on a bad day — «این کارت امروز مسدود شده» — and it has to
     * be unmistakably about THIS card, number in full, before it changes what customers are shown.
     */
    public function detail(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $ref = BankCards::ref($index, $card);
        $active = BankCards::isActive($card);
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->pluck('name', 'id');
        $panelIds = BankCards::panelIds($card);
        $panels = $context->tenant->panels()->whereKey($panelIds)->pluck('name', 'id');
        $panelNames = $this->panelNames($panelIds, $panels);

        $kb = new InlineKeyboardMarkup()
            ->addRow($active
                ? new InlineKeyboardButton('⏸ غیرفعال کردن', callback_data: "cardoff:{$ref}")
                : new InlineKeyboardButton('▶️ فعال کردن', callback_data: "cardon:{$ref}", style: Ui::CONFIRM))
            ->addRow(new InlineKeyboardButton('👥 نمایش به: '.Ui::label($this->audience($card, $groups), 40), callback_data: "cardgrp:{$ref}"))
            ->addRow(new InlineKeyboardButton('🏪 بخش: '.Ui::label(BankCards::sectionLabel($card), 40), callback_data: "cardsec:{$ref}"))
            ->addRow(new InlineKeyboardButton('🖥 پنل‌ها: '.Ui::label($panelNames, 40), callback_data: "cardpnl:{$ref}"))
            ->addRow(new InlineKeyboardButton('✏️ ویرایش نام صاحب کارت', callback_data: "cardhold:{$ref}"))
            ->addRow(new InlineKeyboardButton('🗑 حذف کارت', callback_data: "carddelask:{$ref}"))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:paycard'));

        $warning = trim($this->noActiveCardWarning($context).$this->noOpenCardWarning($context));

        $context->bot->editMessageText(
            text: Ui::screen(
                '💳 کارت '.Jalali::digits((string) ($index + 1)),
                Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
                Ui::field('📋', 'برای کپی', '<code>'.e((string) $card['number']).'</code>'),
                Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
                Ui::field('👥', 'نمایش به', e($this->audience($card, $groups))),
                Ui::field('🏪', 'بخش', BankCards::sectionLabel($card)),
                Ui::field('🖥', 'پنل‌ها', e(Ui::clip($panelNames, 1500))),
                Ui::field('📍', 'وضعیت', $active
                    ? '🟢 فعال — به مشتریان نمایش داده می‌شود'
                    : '⚪️ غیرفعال — به مشتریان نمایش داده نمی‌شود'),
                '',
                $active
                    ? 'اگر این کارت موقتاً مسدود شده، «⏸ غیرفعال کردن» را بزنید؛ کارت با نام صاحب و گروهش می‌ماند و هر وقت خواستید دوباره فعالش می‌کنید.'
                    : 'رسیدهای پرداخت‌هایی که پیش از غیرفعال شدن به این کارت صادر شده‌اند همچنان بررسی و تأیید می‌شوند.',
                ...($warning !== '' ? ['', $warning] : []),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⏸ غیرفعال کردن» — take a card out of rotation without losing it.
     *
     * The flag is the whole change: the card keeps its number, holder and group, and every payment
     * already issued against it keeps the number in its own payload, so a receipt on its way is
     * still reviewed and approved as before. What changes is only what the NEXT customer is shown.
     *
     * Pausing the shop's LAST active card while card-to-card is on would leave customers with no card
     * — the rail then disappears from checkout — so that one case asks first instead of silently
     * doing it. `$confirmed` is the second tap.
     */
    public function disable(BotContext $context, string $ref, bool $confirmed = false): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        // Decided on the locked, fresh list (BankCards::change): two admins pausing the shop's last
        // two active cards at the same moment must not both skip the warning because each still saw
        // the other's card as active.
        $paymentCard = $context->tenant->switch('payment_card', true);
        $outcome = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref, $confirmed, $paymentCard) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index, $card] = $found;
            if (! BankCards::isActive($card)) {
                return ['already', $index, $card];
            }
            $othersActive = count(array_filter($cards, fn (array $c) => BankCards::isActive($c))) > 1;
            if (! $confirmed && ! $othersActive && $paymentCard) {
                return ['confirm', $index, $card];
            }
            $cards[$index]['active'] = false;

            return ['done', $index, $card];
        });

        if ($outcome === null) {
            $this->stale($context);

            return;
        }
        [$what, $index, $card] = $outcome;

        if ($what === 'already') {
            $context->bot->answerCallbackQuery(text: 'این کارت از قبل غیرفعال است.');
            $this->detail($context, (string) $index);

            return;
        }

        if ($what === 'confirm') {
            $ref = BankCards::ref($index, $card);
            $kb = new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('⏸ بله، غیرفعال کن', callback_data: "cardoffok:{$ref}", style: Ui::DESTRUCTIVE))
                ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "cardview:{$ref}"));
            $context->bot->editMessageText(
                text: Ui::screen(
                    '⚠️ آخرین کارت فعال',
                    Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
                    Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
                    '',
                    'این تنها کارت فعال شماست. با غیرفعال کردنش هیچ کارتی برای نمایش نمی‌ماند و '
                        .'<b>گزینهٔ کارت‌به‌کارت از صفحهٔ پرداخت مشتریان حذف می‌شود</b> تا وقتی کارتی را فعال یا اضافه کنید.',
                    '',
                    'مطمئنید؟',
                ),
                reply_markup: $kb,
                parse_mode: 'HTML',
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->audit($context, 'card.disabled', $card);
        $context->bot->answerCallbackQuery(text: 'کارت غیرفعال شد ⏸');
        $this->detail($context, (string) $index);
    }

    /** «▶️ فعال کردن» — put a paused card back into rotation. Absent key = active, so enabling removes it. */
    public function enable(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $outcome = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index, $card] = $found;
            if (BankCards::isActive($card)) {
                return [$index, $card, false];
            }
            unset($cards[$index]['active']);

            return [$index, $card, true];
        });

        if ($outcome === null) {
            $this->stale($context);

            return;
        }
        [$index, $card, $changed] = $outcome;
        if ($changed) {
            $this->audit($context, 'card.enabled', $card);
        }
        $context->bot->answerCallbackQuery(text: 'کارت فعال شد ▶️');
        $this->detail($context, (string) $index);
    }

    /**
     * «✏️ ویرایش نام صاحب کارت» — one text step, cancelable back to the card.
     *
     * The holder is the only free-text field on a card. The number is deliberately not editable: a
     * different number is a different account, so it is added as a new card (passing Luhn there) and
     * the old one deleted, rather than silently re-pointing a card customers already pay into.
     */
    public function askHolder(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $this->ask(
            $context,
            $context->user(),
            'cardholdedit:'.BankCards::ref($index, $card),
            "✏️ ویرایش نام صاحب کارت\nکارت: ".BankCards::format((string) $card['number'])
                ."\nنام فعلی: ".($card['holder'] ?? '—')
                ."\n\nنام و نام خانوادگی جدید صاحب کارت را ارسال کنید:",
            edit: true,
        );
    }

    /**
     * TextRouter `cardholdedit:{ref}` (KEYED) — save the new holder name.
     *
     * The step sits armed while the admin types, so the card it names is looked up again, under the
     * lock, when the answer arrives: deleted, renamed by another admin, or shifted by a delete above
     * it, it no longer matches the reference and nothing is written.
     */
    public function saveHolderEdit(BotContext $context, BotUser $admin, string $ref, string $input): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $holder = mb_substr(Ui::clean($input), 0, 64);
        if ($holder === '' && BankCards::resolve($context->tenant, $ref) !== null) {
            $this->reask($context, $admin, "cardholdedit:{$ref}", 'نام خالی است. نام و نام خانوادگی صاحب کارت را ارسال کنید:');

            return;
        }

        $outcome = $holder === '' ? null : BankCards::change($context->tenant, function (array &$cards) use ($context, $ref, $holder) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index] = $found;
            $cards[$index]['holder'] = $holder;

            return [$index, $cards[$index]];
        });

        $this->wizard->clear($admin);
        if ($outcome === null) {
            $context->bot->sendMessage(
                text: 'این کارت تغییر کرده یا حذف شده است. فهرست کارت‌ها را دوباره باز کنید.',
                reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('💳 کارت‌ها', callback_data: 'admin:paycard')),
            );

            return;
        }
        [$index, $card] = $outcome;
        AuditLog::record($context->tenant->id, 'card.holder_set', (int) $admin->telegram_id, $context->tenant, [
            'card' => $card['number'] ?? null,
        ]);

        $context->bot->sendMessage(
            text: "✅ نام صاحب کارت ذخیره شد:\n💳 ".BankCards::format((string) $card['number'])."\n👤 {$holder}",
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('💳 بازگشت به کارت', callback_data: 'cardview:'.BankCards::ref($index, $card)))
                ->addRow(new InlineKeyboardButton('📋 همهٔ کارت‌ها', callback_data: 'admin:paycard')),
        );
    }

    /** One audit row per card change, naming the card by its number. */
    private function audit(BotContext $context, string $action, array $card, array $extra = []): void
    {
        AuditLog::record($context->tenant->id, $action, (int) $context->bot->userId(), $context->tenant, [
            'card' => $card['number'] ?? null,
        ] + $extra);
    }

    /**
     * The card a button names — or an alert and the list.
     *
     * Every per-card button carries a reference that fingerprints the card (BankCards::resolve), so
     * a button drawn before another card was deleted resolves to nothing instead of to whichever
     * card slid into its position. A forged reference fares the same. `$bareIndex` lets the screens
     * that only SHOW a card read the bare index older buttons carry; actions never do.
     *
     * @return array{0:int,1:array<string,mixed>}|null
     */
    private function found(BotContext $context, string $ref, bool $bareIndex = false): ?array
    {
        $found = BankCards::resolve($context->tenant, $ref, $bareIndex);
        if ($found === null) {
            $this->stale($context);
        }

        return $found;
    }

    /** The answer to a button whose card is gone or has moved: say so, and show the list as it is now. */
    private function stale(BotContext $context): void
    {
        $context->bot->answerCallbackQuery(text: 'این کارت یافت نشد یا فهرست کارت‌ها تغییر کرده است.', show_alert: true);
        $this->index($context);
    }

    /**
     * «🌐 همه» or «👥 <group>» — who a card is shown to.
     *
     * @param  Collection<int,string>  $groups
     */
    private function audience(array $card, $groups): string
    {
        if (empty($card['group_id'])) {
            return '🌐 همه';
        }

        return '👥 '.($groups[(int) $card['group_id']] ?? 'گروه حذف‌شده');
    }

    /**
     * «💳 ۱) 6037 … 4455 · علی رضایی · 🟢» — one card, one wide row.
     *
     * The first and last four digits are what a seller recognises a card by (and what bank apps
     * print); the full number is right above, in the text. No bidi isolates here: Ui::clean() strips
     * them from labels, and a button is a single short run anyway.
     */
    private function rowLabel(int $index, array $card): string
    {
        $digits = preg_replace('/\D+/', '', (string) $card['number']);
        $holder = trim((string) ($card['holder'] ?? ''));

        return '💳 '.Jalali::digits((string) ($index + 1)).') '.substr($digits, 0, 4).' … '.substr($digits, -4)
            .($holder !== '' ? ' · '.Ui::label($holder, 16) : '')
            .' · '.(BankCards::isActive($card) ? '🟢' : '⚪️');
    }

    /**
     * The banner a shop sees when card-to-card is on but no card can be shown.
     *
     * Card-to-card switched on with every card paused used to look healthy here while checkout would
     * have printed «0000-0000-0000-0000». The rail is now withheld from customers in that state, and
     * this says so in plain words wherever the cards are managed.
     *
     * @param  list<array<string,mixed>>|null  $cards
     */
    private function noActiveCardWarning(BotContext $context, ?array $cards = null): string
    {
        if (! $context->tenant->switch('payment_card', true) || BankCards::active($context->tenant) !== []) {
            return '';
        }

        return ($cards ?? BankCards::of($context->tenant)) === []
            ? ''
            : "⚠️ <b>هیچ کارت فعالی ندارید.</b> تا یک کارت را فعال یا اضافه نکنید، گزینهٔ کارت‌به‌کارت به مشتریان نمایش داده نمی‌شود.\n\n";
    }

    /**
     * Flip the exact-payable-amount fingerprint on/off.
     *
     * Separate from the rail toggle because it is a customer-visible pricing change, not a
     * capability: with it on, buyers are asked for 250,347 instead of 250,000. A shop that reviews
     * receipts by hand may not want that; a shop that wants automatic approval needs it.
     */
    public function toggleExactAmount(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $switches = $context->tenant->switches ?? [];
        $switches['card_exact_amount'] = ! ($switches['card_exact_amount'] ?? Switches::defaultFor('card_exact_amount'));
        $context->tenant->update(['switches' => $switches]);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'switch.toggled', (int) $context->bot->userId(), $context->tenant, ['card_exact_amount' => $switches['card_exact_amount']]);
        $context->bot->answerCallbackQuery(text: $switches['card_exact_amount'] ? 'مبلغ دقیق روشن شد 🎯' : 'مبلغ دقیق خاموش شد');
        $this->index($context);
    }

    /**
     * «🛡 جلوگیری از اسکرین‌شات و فوروارد» on the card invoice: sent with Telegram's
     * `protect_content`, so it cannot be forwarded or saved and the official apps refuse a screenshot.
     * A card number passed around in screenshots is how a shop's card ends up on fake receipts.
     */
    public function toggleProtect(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $switches = $context->tenant->switches ?? [];
        $switches['card_protect'] = ! ($switches['card_protect'] ?? Switches::defaultFor('card_protect'));
        $context->tenant->update(['switches' => $switches]);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'switch.toggled', (int) $context->bot->userId(), $context->tenant, ['card_protect' => $switches['card_protect']]);
        $context->bot->answerCallbackQuery(text: $switches['card_protect'] ? 'محافظت از پیام کارت روشن شد 🛡' : 'محافظت از پیام کارت خاموش شد');
        $this->index($context);
    }

    /**
     * Flip the card-to-card rail on/off and stay on the card screen (reachable by resellers).
     */
    public function toggleEnabled(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $switches = $context->tenant->switches ?? [];
        $switches['payment_card'] = ! ($switches['payment_card'] ?? Switches::defaultFor('payment_card'));
        $context->tenant->update(['switches' => $switches]);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'switch.toggled', (int) $context->bot->userId(), $context->tenant, ['payment_card' => $switches['payment_card']]);
        $context->bot->answerCallbackQuery(text: $switches['payment_card'] ? 'کارت‌به‌کارت فعال شد ✅' : 'کارت‌به‌کارت غیرفعال شد');
        $this->index($context);
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (count(BankCards::of($context->tenant)) >= BankCards::MAX) {
            $context->bot->answerCallbackQuery(
                text: 'حداکثر '.Jalali::digits((string) BankCards::MAX).' کارت می‌توانید ثبت کنید. برای افزودن کارت تازه، یکی از کارت‌های قدیمی را حذف کنید.',
                show_alert: true,
            );

            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['card_wizard' => []])]);
        $this->ask(
            $context, $user->fresh() ?? $user, 'cardnumber', "💳 افزودن کارت\nشماره کارت ۱۶ رقمی را ارسال کنید:", 1, 2, edit: true);
    }

    /**
     * Which user-group this card collects for — «🌐 همه» or one group.
     *
     * A picker rather than a wizard step on the add flow, because it is a property a shop changes
     * long after adding the card: groups are created and renamed over time, and re-adding a card to
     * move it between them would be absurd. Opened from the card's own screen, and returns there.
     */
    public function groupPicker(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $ref = BankCards::ref($index, $card);

        $current = (int) ($card['group_id'] ?? 0);
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->get();

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            ($current === 0 ? '✅ ' : '').'🌐 همه کاربران',
            callback_data: "cardgrpset:{$ref}:0",
            style: $current === 0 ? Ui::CONFIRM : null,
        ));
        foreach ($groups as $g) {
            $kb->addRow(new InlineKeyboardButton(
                ($current === (int) $g->id ? '✅ ' : '').'👥 '.$g->name,
                callback_data: "cardgrpset:{$ref}:{$g->id}",
                style: $current === (int) $g->id ? Ui::CONFIRM : null,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "cardview:{$ref}"));

        $lines = [
            Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
            Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
            '',
            'این کارت به کدام مشتریان نمایش داده شود؟',
        ];
        if ($groups->isEmpty()) {
            $lines[] = '';
            $lines[] = 'ℹ️ هنوز گروه کاربری نساخته‌اید؛ از «👥 مشتریان و پشتیبانی ← 🏷 گروه‌های مشتری» می‌توانید بسازید.';
        }

        $context->bot->editMessageText(
            text: Ui::screen('👥 گروه کاربری کارت', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Assign the card to a group (0 = every customer), then back to the card. */
    public function setGroup(BotContext $context, string $ref, int $groupId): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        // A group id from callback data is never taken on trust: it addresses tenant data and would
        // otherwise let a crafted callback point a card at another shop's group.
        if ($groupId < 0 || ($groupId > 0 && ! UserGroup::where('tenant_id', $context->tenant->id)->whereKey($groupId)->exists())) {
            $context->bot->answerCallbackQuery(text: 'گروه یافت نشد.', show_alert: true);

            return;
        }

        $outcome = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref, $groupId) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index] = $found;
            if ($groupId > 0) {
                $cards[$index]['group_id'] = $groupId;
            } else {
                unset($cards[$index]['group_id']);
            }

            return [$index, $cards[$index]];
        });
        if ($outcome === null) {
            $this->stale($context);

            return;
        }
        [$index, $card] = $outcome;
        $this->audit($context, 'card.group_set', $card, ['group_id' => $groupId ?: null]);

        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->detail($context, (string) $index);
    }

    /**
     * What the shop's sections and panels leave uncovered: a section with no card at all, where a
     * wallet charge goes with no open card, and sales no card is kept for by panel. Nothing else would
     * ever tell the seller.
     */
    private function noOpenCardWarning(BotContext $context): string
    {
        $bare = $context->tenant->switch('payment_card', true) ? BankCards::sectionsWithoutCard($context->tenant) : [];

        return ($bare !== []
            ? '⚠️ برای «'.implode('» و «', array_map(fn (string $s) => BankCards::SECTIONS[$s], $bare)).'» کارتی ندارید؛ مشتری در این بخش گزینهٔ کارت‌به‌کارت را نمی‌بیند. اگر می‌خواهید ببیند، در «🏪 بخش» یک کارت، آن را هم تیک بزنید.'."\n\n"
            : '')
            .(BankCards::sectionsLeaveNoOpenCard($context->tenant)
                ? 'ℹ️ هیچ کارتی روی «همه بخش‌ها» نیست؛ شارژ کیف پول به کارت «'.BankCards::sectionLabel(BankCards::forBuyer($context->tenant, null)[0] ?? [])."» واریز می‌شود.\n\n"
                : '')
            .(BankCards::panelsLeaveNoOpenCard($context->tenant)
                ? "⚠️ هیچ کارت فعالی روی «همه پنل‌ها» نیست. پرداخت سرویس‌های آماده و شارژ کیف پولِ مشتری بدون سرویس به یکی از کارت‌های اختصاصی پنل‌ها می‌رود. برای این پرداخت‌ها می‌توانید یک کارت را روی «همه پنل‌ها» بگذارید.\n\n"
                : '');
    }

    /**
     * «🏪 بخش» — what this card collects for: everything, or one or more sides of the shop.
     *
     * A picker on the card's own screen, for the reason the group is one: it is changed long after
     * the card was added, and the answer is one of a known few. All three sections are always
     * offered — a shop that does not sell coins yet can still set the card aside for when it does,
     * and until then no payment asks for it.
     */
    public function sectionPicker(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $this->renderSectionPicker($context, $index, $card);
    }

    private function renderSectionPicker(BotContext $context, int $index, array $card, ?string $notice = null): void
    {
        $ref = BankCards::ref($index, $card);
        $current = BankCards::sections($card);

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            ($current === [] ? '✅ ' : '').'🏪 همه بخش‌ها',
            callback_data: "cardsecset:{$ref}:all",
            style: $current === [] ? Ui::CONFIRM : null,
        ));
        foreach (BankCards::SECTIONS as $key => $label) {
            $selected = in_array($key, $current, true);
            // The button says the state it wants, so a retry of the same tap cannot undo it.
            $kb->addRow(new InlineKeyboardButton(
                ($selected ? '✅ ' : '⬜️ ').$label,
                callback_data: "cardsecset:{$ref}:".($selected ? '-' : '').$key,
                style: $selected ? Ui::CONFIRM : null,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "cardview:{$ref}"));

        $context->bot->editMessageText(
            text: Ui::screen('🏪 بخش کارت',
                Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
                Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
                '',
                'پرداخت‌های کدام بخش‌ها به این کارت واریز شود؟ می‌توانید چند بخش را تیک بزنید؛ هر لمس ذخیره می‌شود و لمس دوباره تیک را برمی‌دارد.',
                '',
                'این کارت برای بخشی که تیک ندارد نمایش داده نمی‌شود. بخشی که کارت خودش را ندارد و شارژ عادی کیف پول، به کارت‌های «همه بخش‌ها» می‌رود.',
                ...(($warning = trim($this->noOpenCardWarning($context))) !== '' ? ['', $warning] : []),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery(text: $notice);
    }

    public function panelPicker(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $this->renderPanelPicker($context, $index, $card);
    }

    private function renderPanelPicker(BotContext $context, int $index, array $card, ?string $notice = null): void
    {
        $ref = BankCards::ref($index, $card);
        $current = BankCards::panelIds($card);
        $panels = $context->tenant->panels()->orderBy('name')->pluck('name', 'id');
        foreach ($current as $id) {
            if (! $panels->has($id)) {
                $panels->put($id, 'پنل حذف‌شده '.Num::persian((string) $id));
            }
        }

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            ($current === [] ? '✅ ' : '').'🖥 همه پنل‌ها',
            callback_data: "cardpnlset:{$ref}:0",
            style: $current === [] ? Ui::CONFIRM : null,
        ));
        foreach ($panels as $id => $name) {
            $selected = in_array($id, $current, true);
            // Encode the intended state so a retry of the same button cannot undo the selection.
            $selection = $selected ? -$id : $id;
            $kb->addRow(new InlineKeyboardButton(
                ($selected ? '✅ ' : '⬜️ ').Ui::label((string) $name, 40),
                callback_data: "cardpnlset:{$ref}:{$selection}",
                style: $selected ? Ui::CONFIRM : null,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "cardview:{$ref}"));

        $context->bot->editMessageText(
            text: Ui::screen('🖥 پنل‌های کارت',
                Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
                Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
                '',
                'پنل‌های موردنظر را تیک بزنید. تغییرات با هر لمس ذخیره می‌شوند و با لمس دوباره می‌توانید تیک را بردارید. با برداشتن آخرین تیک، «همه پنل‌ها» فعال می‌شود.',
                '',
                'اگر پنلی کارت اختصاصی داشته باشد، خرید و تمدید سرویس‌هایش به کارت‌های اختصاص‌یافته به همان پنل واریز می‌شود.',
                'شارژ کیف پول به کارت پنلِ آخرین سرویس مشتری می‌رود؛ مشتری‌ای که سرویسی ندارد به کارت‌های «همه پنل‌ها».',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery(text: $notice);
    }

    /** Positive IDs add a panel, negative IDs remove it, and `0` clears the selection. */
    public function setPanel(BotContext $context, string $ref, string $panelId): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $selection = filter_var($panelId, FILTER_VALIDATE_INT, ['options' => ['min_range' => -PHP_INT_MAX]]);
        // Only this shop's panels can be added. A deleted panel can still be removed from a card.
        if ($selection === false || ($selection > 0 && ! $context->tenant->panels()->whereKey($selection)->exists())) {
            $context->bot->answerCallbackQuery(text: 'پنل یافت نشد.', show_alert: true);

            return;
        }

        $outcome = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref, $selection) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index, $card] = $found;
            $current = BankCards::panelIds($card);
            $selected = match (true) {
                $selection === 0 => [],
                $selection < 0 => array_values(array_diff($current, [-$selection])),
                in_array($selection, $current, true) => $current,
                default => [...$current, $selection],
            };
            if ($selected === $current) {
                return [$index, $card, false];
            }

            unset($card['panel_id'], $card['panel_ids']);
            if ($selected !== []) {
                $card['panel_ids'] = $selected;
            }
            $cards[$index] = $card;

            return [$index, $card, true];
        });
        if ($outcome === null) {
            $this->stale($context);

            return;
        }
        [$index, $card, $changed] = $outcome;
        if ($changed) {
            $this->audit($context, 'card.panel_set', $card, ['panel_ids' => BankCards::panelIds($card)]);
        }
        $this->renderPanelPicker($context, $index, $card, $changed ? 'ذخیره شد ✅' : null);
    }

    /**
     * @param  list<int>  $ids
     * @param  Collection<int,string>  $panels
     */
    private function panelNames(array $ids, Collection $panels): string
    {
        return $ids === [] ? 'همه پنل‌ها' : implode('، ', array_map(
            fn (int $id) => PremiumEmoji::strip($panels->get($id, 'پنل حذف‌شده')),
            $ids,
        ));
    }

    /** Tick a section (`vpn`), untick it (`-vpn`), or clear them (`all` = every section). */
    public function setSection(BotContext $context, string $ref, string $section): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        // A key from callback data is never taken on trust: an unknown one stored on the card would
        // read back as «همه بخش‌ها» (BankCards::sections) while the seller believed it was fenced.
        $key = ltrim($section, '-');
        if ($section !== 'all' && ! isset(BankCards::SECTIONS[$key])) {
            $context->bot->answerCallbackQuery(text: 'بخش یافت نشد.', show_alert: true);

            return;
        }

        $outcome = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref, $section, $key) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index, $card] = $found;
            $current = BankCards::sections($card);
            $wanted = match (true) {
                $section === 'all' => [],
                $section !== $key => array_diff($current, [$key]),
                default => [...$current, $key],
            };
            $cards[$index] = BankCards::withSections($card, array_values($wanted));

            return [$index, $cards[$index]];
        });
        if ($outcome === null) {
            $this->stale($context);

            return;
        }
        [$index, $card] = $outcome;
        $this->audit($context, 'card.section_set', $card, ['sections' => BankCards::sections($card)]);
        $this->renderSectionPicker($context, $index, $card, 'ذخیره شد ✅');
    }

    public function confirmDelete(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! $found = $this->found($context, $ref, bareIndex: true)) {
            return;
        }
        [$index, $card] = $found;
        $ref = BankCards::ref($index, $card);

        // Confirmed rather than one-tap: deleting removes the account a shop is collecting money into,
        // with its holder and group, and there is no undo. Pausing is offered right here as the
        // gentler choice — a card that is only blocked for a day should be paused, not deleted.
        $kb = new InlineKeyboardMarkup()
            // «✅ بله، حذف کن», like every other confirmation in the bot: 🗑 is what OPENS a delete
            // flow, ✅ is what confirms one. Using 🗑 on both makes the two steps look interchangeable.
            ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "carddel:{$ref}", style: Ui::DESTRUCTIVE));
        if (BankCards::isActive($card)) {
            $kb->addRow(new InlineKeyboardButton('⏸ فقط غیرفعالش کن', callback_data: "cardoff:{$ref}"));
        }
        $kb->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "cardview:{$ref}"));

        $lastActive = BankCards::isActive($card)
            && count(BankCards::active($context->tenant)) === 1
            && $context->tenant->switch('payment_card', true);

        $lines = [
            Ui::field('💳', 'شماره کارت', BankCards::format((string) $card['number'])),
            Ui::field('👤', 'صاحب کارت', e((string) ($card['holder'] ?? '—'))),
            '',
            BankCards::isActive($card)
                ? 'این کارت برای همیشه حذف می‌شود و دیگر به مشتریان نمایش داده نمی‌شود. اگر فقط موقتاً مسدود است، «⏸ فقط غیرفعالش کن» را بزنید.'
                : 'این کارت (که اکنون غیرفعال است) برای همیشه حذف می‌شود و نام صاحب و گروهش هم از بین می‌رود.',
        ];
        if ($lastActive) {
            $lines[] = '';
            $lines[] = '⚠️ <b>این تنها کارت فعال شماست</b>؛ بعد از حذف، کارت‌به‌کارت به مشتریان نمایش داده نمی‌شود.';
        }
        $lines[] = '';
        $lines[] = 'مطمئنید؟';

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف کارت', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        // Read through BankCards::of() (inside change()) so the legacy key is gone before the write —
        // otherwise the next render migrates it back and the delete silently undoes itself. And under
        // the lock, so a double tap on «✅ بله، حذف کن» finds its card already gone rather than
        // deleting whichever card slid into the slot.
        $deleted = BankCards::change($context->tenant, function (array &$cards) use ($context, $ref) {
            $found = BankCards::resolve($context->tenant, $ref);
            if ($found === null) {
                return null;
            }
            [$index, $card] = $found;
            unset($cards[$index]);
            $cards = array_values($cards);

            return $card;
        });
        if ($deleted === null) {
            $context->bot->answerCallbackQuery(text: 'این کارت قبلاً حذف شده یا فهرست کارت‌ها تغییر کرده است.', show_alert: true);
            $this->index($context);

            return;
        }

        $this->audit($context, 'card.deleted', $deleted);
        $context->bot->answerCallbackQuery(text: 'کارت حذف شد 🗑');
        $this->index($context);
    }

    public function saveNumber(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        // Normalise Persian/Arabic digits and strip spaces/dashes.
        $number = preg_replace('/\D+/', '', Num::normalize($input));
        if (! $this->isValidNumber($number)) {
            $this->wizard->arm($admin, 'cardnumber');
            // Two different mistakes, two different messages. «۱۶ رقمی بفرست» to somebody who just
            // sent sixteen digits reads as a broken bot, and they send the same wrong number again —
            // so a number of the right LENGTH whose check digit disagrees is told exactly that.
            $context->bot->sendMessage(
                text: strlen((string) $number) === 16
                    ? "❌ این شماره کارت معتبر نیست — رقم کنترلی‌اش نمی‌خواند.\nیعنی یکی از رقم‌ها اشتباه تایپ شده یا دو رقم جابه‌جا شده است. از روی کارت یک بار دیگر بخوانید و بفرستید:"
                    : '❌ شماره کارت نامعتبر است. شماره کارت ۱۶ رقمی را دوباره ارسال کنید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        // The same account twice is not a second card: it doubles that account's share of the
        // rotation, and the two rows are told apart only by their position — so pausing «the» card
        // leaves its twin on customers' invoices. Said now, before the holder is asked for.
        if ($this->alreadyListed($context, $number)) {
            $this->wizard->arm($admin, 'cardnumber');
            $context->bot->sendMessage(
                text: "⚠️ این شماره کارت قبلاً ثبت شده است.\nاگر غیرفعالش کرده‌اید، از فهرست کارت‌ها «▶️ فعال کردن» را بزنید؛ یا شماره کارت دیگری بفرستید:",
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['card_wizard' => ['number' => $number]])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'cardholder', "💳 تنظیم کارت\nشماره کارت: {$number}\n\nنام و نام خانوادگی صاحب کارت را ارسال کنید:", 2, 2);
    }

    /**
     * Sixteen digits that agree with their own check digit.
     *
     * Length alone is not a validation, it is a shape: `6037991122334455` and `6037991122334554`
     * are both sixteen digits and only one of them is a card. Every Iranian bank card is issued
     * under ISO/IEC 7812 and therefore carries the Luhn check digit, so a single mistyped digit and
     * any transposed pair are both catchable right here — before the number is saved and printed on
     * the invoice of every customer who pays by card. The failure it prevents is the worst-shaped
     * one in the shop: money leaves the customer, arrives nowhere the seller can see, and the only
     * signal is a support message some days later.
     *
     * Kept private and asserted through reflection (BotUiIntegrityTest) because it is a pure
     * predicate — the interesting cases are numbers, not screens.
     */
    private function isValidNumber(string $number): bool
    {
        if (! ctype_digit($number) || strlen($number) !== 16) {
            return false;
        }

        // Luhn: double every second digit from the right, casting out nines, and the total must be
        // a multiple of ten. Written out rather than pulled in, because it is six lines and the
        // alternative is a dependency for one call.
        $sum = 0;
        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $digit = (int) $digit;
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }

    public function saveHolder(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $number = (string) ($admin->meta['card_wizard']['number'] ?? '');
        if ($number === '') {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره از «💳 تنظیم کارت» شروع کنید.', reply_markup: AdminNav::toRoot());

            return;
        }
        // Clamped like the edit step: it is drawn on every card invoice and in the card's list row.
        $holder = mb_substr(Ui::clean($input), 0, 64);
        $holder = $holder !== '' ? $holder : 'صاحب حساب';

        // Through BankCards (of() + save, under the lock), not straight into payment_config: a write
        // that bypassed of() on a shop still on the legacy single-card shape stored `cards: [new]`
        // beside `card.number`, and the next read dropped the legacy card for good. The cap and the
        // duplicate check are asked again here, on the locked list — the wizard may have sat open
        // while another admin added cards.
        $refused = BankCards::change($context->tenant, function (array &$cards) use ($number, $holder) {
            if (count($cards) >= BankCards::MAX) {
                return 'حداکثر '.Jalali::digits((string) BankCards::MAX).' کارت می‌توانید ثبت کنید؛ کارت اضافه نشد.';
            }
            foreach ($cards as $c) {
                if (preg_replace('/\D+/', '', Num::normalize((string) $c['number'])) === $number) {
                    return 'این شماره کارت در این فاصله ثبت شده است؛ کارت تکراری اضافه نشد.';
                }
            }
            $cards[] = ['number' => $number, 'holder' => $holder];

            return null;
        });

        $meta = $admin->meta ?? [];
        unset($meta['card_wizard']);
        $admin->update(['meta' => $meta]);

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('💳 کارت‌ها', callback_data: 'admin:paycard'));
        if ($refused !== null) {
            $context->bot->sendMessage(text: '⚠️ '.$refused, reply_markup: $kb);

            return;
        }
        AuditLog::record($context->tenant->id, 'card.added', (int) $admin->telegram_id, $context->tenant, ['card' => $number]);

        // The new card is already in rotation for everything the shop sells, so a card meant for one
        // side of it is one tap away from being kept there.
        $index = array_find_key(BankCards::of($context->tenant), fn (array $c) => preg_replace('/\D+/', '', Num::normalize((string) $c['number'])) === $number);
        $done = new InlineKeyboardMarkup;
        if ($index !== null) {
            $ref = BankCards::ref($index, BankCards::of($context->tenant)[$index]);
            $done->addRow(new InlineKeyboardButton('🏪 انتخاب بخش‌های این کارت', callback_data: "cardsec:{$ref}"))
                ->addRow(new InlineKeyboardButton('💳 تنظیمات کارت', callback_data: "cardview:{$ref}"));
        }
        $done->addRow(new InlineKeyboardButton('🔙 کارت‌ها', callback_data: 'admin:paycard'));

        $context->bot->sendMessage(
            text: "✅ کارت اضافه شد:\n💳 {$number}\n👤 {$holder}\n\n⚠️ این کارت از همین حالا برای همهٔ بخش‌ها و همهٔ مشتریان نمایش داده می‌شود. اگر فقط برای بخش خاصی است، همین حالا بخش‌هایش را انتخاب کنید.",
            reply_markup: $done,
        );
    }

    /** Is this number (bare digits) already one of the shop's cards, paused ones included? */
    private function alreadyListed(BotContext $context, string $number): bool
    {
        foreach (BankCards::of($context->tenant) as $c) {
            if (preg_replace('/\D+/', '', Num::normalize((string) $c['number'])) === $number) {
                return true;
            }
        }

        return false;
    }
}
