<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Plan;
use App\Support\AdminNav;
use App\Support\FairLottery;
use App\Support\LotteryWheel;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PromoCode;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The prize wheel's admin side — the first domain to move to Stage 2's shape.
 *
 * Chosen as the reference slice because it is small and exercises all three of the new pieces at
 * once: an authority check, a wizard step with re-arming on bad input, and a delete behind a
 * confirmation.
 *
 * Owner-only: a reseller's sub-bot spins the PARENT's wheel (LotteryScreen reads OfferCode::source),
 * so a wheel configured on the sub-bot was saved and never read. A reseller is sent to their own menu
 * instead, as every other setting the parent owns answers them — typed steps included.
 *
 * ── Two modes ───────────────────────────────────────────────────────────────────────────────
 *
 * By default every prize has the same chance, exactly as the wheel always worked. «🎲 حالت شانسی»
 * gives each prize a percentage of its own (one wizard step per prize, and a ✏️ per row after), plus
 * an optional «پوچ» share. Percentages that do not add up to 100 are not refused — an admin moving
 * share from one prize to another passes through 120 on the way — they are read in proportion, and
 * both prize screens say so until the total is 100 again.
 *
 * ── A prize row is named by the prize, not its position ─────────────────────────────────────
 *
 * The ✏️ and 🗑 carry FairLottery::id(), a digest of the prize's shape. A position named a different
 * prize the moment one above it was deleted; an id names the prize it was drawn for, or nothing.
 */
class LotteryAdminScreen extends BotScreen
{
    private const SCOPE = 'marketing';

    private const PLANS_PAGE = 8;

    /** The wheel's status page. */
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $config = $this->config($context);
        $enabled = (bool) ($config['enabled'] ?? false);
        $weighted = FairLottery::isWeighted($config);
        $prizes = FairLottery::normalize($config['prizes'] ?? []);
        $chance = $prizes === [] ? 0 : FairLottery::probability($prizes) * 100;
        $minOrder = LotteryScreen::codeMinOrder($context->tenant);
        $cooldown = self::cooldownHours($config);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $enabled ? '🟢 فعال (خاموش کن)' : '🔴 غیرفعال (روشن کن)',
                callback_data: 'lotterytoggle',
            ))
            ->addRow(InlineKeyboardButton::make('🎁 تنظیم جوایز', callback_data: 'lotteryprizes'))
            ->addRow(InlineKeyboardButton::make(
                ($config['animate'] ?? true) ? '🎞 انیمیشن چرخش: روشن (خاموش کن)' : '🎞 انیمیشن چرخش: خاموش (روشن کن)',
                callback_data: 'lotteryanim',
            ))
            ->addRow(InlineKeyboardButton::make(
                $weighted ? '🎲 حالت شانسی: روشن (برابر کن)' : '🎲 حالت شانسی: خاموش (روشن کن)',
                callback_data: 'lotterymode',
            ))
            ->addRow(InlineKeyboardButton::make(
                '💵 حداقل سفارش برای کد جایزه: '.($minOrder !== null ? number_format($minOrder).' ت' : 'ندارد'),
                callback_data: 'lotterymin',
            ))
            ->addRow(InlineKeyboardButton::make(
                '⏱ فاصلهٔ چرخش: '.self::cooldownLabel($cooldown),
                callback_data: 'lotterycd',
            ))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $odds = $weighted ? $this->oddsLines($context, $config) : '';

        $context->bot->editMessageText(
            text: "🎰 تنظیم گردونه شانس\n━━━━━━━━━━━━━━\nوضعیت: ".($enabled ? 'فعال' : 'غیرفعال')
                ."\nحالت: ".($weighted ? '🎲 شانسی (درصد هر جایزه را خودتان تعیین می‌کنید)' : '⚖️ شانس برابر')
                ."\nجوایز: ".($prizes === [] ? 'تنظیم نشده' : implode('، ', array_map(FairLottery::label(...), $prizes)))
                .(! $weighted && $prizes !== [] ? "\nشانس هر جایزه: ".number_format($chance, 2).'٪ (کاملاً برابر)' : '')
                .($odds !== '' ? "\n\n".$odds : '')
                ."\nکد جایزه: فقط برای خود برنده"
                .($minOrder !== null ? '، روی سفارش‌های '.number_format($minOrder).' تومان به بالا' : '، بدون حداقل سفارش')
                ."\nهر کاربر ".self::cooldownLabel($cooldown, true).' یک‌بار می‌چرخاند. مشتری فهرست جایزه‌ها و شانس‌ها را نمی‌بیند؛ فقط نتیجهٔ چرخش خودش را.',
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $on = ! (bool) ($this->config($context)['enabled'] ?? false);
        LotteryWheel::setEnabled($context->tenant, $on);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: $on ? 'فعال شد ✅ — دکمهٔ گردونه در منوی مشتری نمایش داده می‌شود.' : 'غیرفعال شد');
        $this->index($context);
    }

    /**
     * «🎞 انیمیشن چرخش» — the reel that turns and stops on the prize (LotterySpinRevealJob). On by
     * default; a seller who wants the result at once switches it off.
     */
    public function toggleAnimation(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $config = $this->config($context);
        $config['animate'] = ! ($config['animate'] ?? true);
        $this->save($context, $config);

        $context->bot->answerCallbackQuery(text: $config['animate'] ? '🎞 گردونه برای مشتری می‌چرخد.' : 'نتیجه بدون انیمیشن نشان داده می‌شود.');
        $this->index($context);
    }

    /**
     * «🎲 حالت شانسی» on or off.
     *
     * Turned on for the first time, every prize starts at its CURRENT equal share, so flipping the
     * switch changes no chance by itself — the seller then moves the percentages they meant to move.
     * Turned off, the percentages are kept (not used), so turning it back on restores them.
     */
    public function toggleMode(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        if (FairLottery::isWeighted($this->config($context))) {
            LotteryWheel::setWeighted($context->tenant, false);
            $context->bot->answerCallbackQuery(text: '⚖️ همهٔ جایزه‌ها دوباره شانس برابر دارند.');
            $this->index($context);

            return;
        }

        LotteryWheel::setWeighted($context->tenant, true);

        $context->bot->answerCallbackQuery(text: '🎲 حالت شانسی روشن شد — درصد هر جایزه را در «تنظیم جوایز» عوض کنید.', show_alert: true);
        $this->prizes($context);
    }

    /**
     * «💵 حداقل سفارش برای کد جایزه» — ask for the smallest order a won code may go on.
     *
     * One figure for the whole wheel rather than a step in each prize's wizard: it is one decision
     * («a prize is money off a real purchase, not the purchase itself»), and a prize's shape is what
     * names its row and its percentage — a per-prize minimum would rename every prize it was set on.
     */
    public function askCodeMinimum(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, 'lotterymin');
        $current = LotteryScreen::codeMinOrder($context->tenant);

        $context->bot->editMessageText(
            text: Ui::screen('💵 حداقل سفارش برای کد جایزه',
                'کد تخفیفی که از گردونه برده می‌شود فقط روی سفارش‌هایی اعمال شود که مبلغشان (پیش از تخفیف) دست‌کم این‌قدر است.',
                '',
                'بدون حداقل، کدی به اندازهٔ ارزان‌ترین سفارش فروشگاه همان سفارش را رایگان می‌کند.',
                '',
                'الان: '.($current !== null ? number_format($current).' تومان' : 'ندارد'),
                '',
                'مبلغ را به تومان بفرستید — عدد ۰ برای «بدون حداقل»:',
            ),
            reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The wheel's interval in hours, as the spin reads it: the same default (24) and floor (0) as
     * LotteryScreen::status(), so what this screen says is what a customer actually waits.
     *
     * @param  array<string, mixed>  $config
     */
    public static function cooldownHours(array $config): int
    {
        return max(0, (int) ($config['cooldown_hours'] ?? 24));
    }

    /** «۲۴ ساعت», «۳ روز» — whole days from two up read as days; `$every` gives «هر ۳ روز». */
    public static function cooldownLabel(int $hours, bool $every = false): string
    {
        if ($hours === 0) {
            return 'بدون محدودیت';
        }
        $text = $hours >= 48 && $hours % 24 === 0
            ? Num::persian($hours / 24).' روز'
            : Num::persian($hours).' ساعت';

        return ($every ? 'هر ' : '').$text;
    }

    /** «⏱ فاصلهٔ چرخش» — how long a customer waits between two spins. */
    public function askCooldown(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, 'lotterycd');

        $context->bot->editMessageText(
            text: Ui::screen('⏱ فاصلهٔ چرخش',
                'هر کاربر بعد از هر چرخش باید این‌قدر صبر کند تا دوباره بچرخاند.',
                '',
                'الان: '.self::cooldownLabel(self::cooldownHours($this->config($context)), true),
                '',
                'فاصله را به ساعت بفرستید (مثلاً ۲۴ یا ۷۲). عدد ۰ یعنی بدون محدودیت:',
            ),
            reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The hours they typed — read by every spin from now on, so a wait already running follows it. */
    public function saveCooldown(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }

        $hours = Num::whole($text);
        if ($hours === null || $hours > 24 * 365) {
            $this->wizard->arm($admin, 'lotterycd');
            $context->bot->sendMessage(
                text: 'یک عدد معتبر به ساعت بفرستید (۰ تا ۸۷۶۰؛ ۰ = بدون محدودیت):',
                reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
            );

            return;
        }

        $config = $this->config($context);
        $config['cooldown_hours'] = $hours;
        $this->save($context, $config);

        $context->bot->sendMessage(
            text: '✅ حالا هر کاربر '.self::cooldownLabel($hours, true).' می‌تواند یک‌بار بچرخاند.',
            reply_markup: $this->backTo('admin:lottery', '🔙 بازگشت'),
        );
    }

    /**
     * The figure they typed. Kept on the wheel's own config, and read by the spin under its lock —
     * so it reaches codes won from now on; a code already in a winner's hands keeps its terms.
     */
    public function saveCodeMinimum(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }

        $amount = Num::whole($text);
        if ($amount === null || $amount > PromoCode::MAX_TOMAN) {
            $this->wizard->arm($admin, 'lotterymin');
            $context->bot->sendMessage(
                text: 'یک مبلغ معتبر به تومان بفرستید (۰ = بدون حداقل):',
                reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
            );

            return;
        }

        LotteryWheel::setCodeMinOrder($context->tenant, $amount);

        $context->bot->sendMessage(
            text: $amount > 0
                ? '✅ کدهای جایزه از این پس فقط روی سفارش‌های '.number_format($amount).' تومان به بالا اعمال می‌شوند. کدهایی که قبلاً برده شده‌اند تغییری نمی‌کنند.'
                : '✅ حداقل سفارش برداشته شد. کدهایی که قبلاً برده شده‌اند تغییری نمی‌کنند.',
            reply_markup: $this->backTo('admin:lottery', '🔙 بازگشت'),
        );
    }

    /** The prize table: one row per prize, each its own delete — and, when weighted, its own ✏️ ٪. */
    public function prizes(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $config = $this->config($context);
        $weighted = FairLottery::isWeighted($config);
        $prizes = FairLottery::normalize($config['prizes'] ?? []);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن جایزه', callback_data: 'lprizeadd'));

        foreach ($prizes as $prize) {
            $id = FairLottery::id($prize);
            $flag = LotteryScreen::available($context->tenant, $prize) ? '' : '⚠️ ';
            if (! $weighted) {
                $keyboard->addRow(InlineKeyboardButton::make(
                    '🗑 '.$flag.FairLottery::label($prize),
                    callback_data: "lprizedelask:{$id}",
                ));

                continue;
            }
            // On a weighted wheel «پوچ» is the blank share row below, not a prize of its own.
            if (FairLottery::isBlank($prize)) {
                continue;
            }
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    '🎯 '.Num::persian((string) FairLottery::weightOf($config, $prize)).'٪ · '.$flag.Ui::label(FairLottery::label($prize), 30),
                    callback_data: "lprizewt:{$id}",
                ),
                InlineKeyboardButton::make('🗑', callback_data: "lprizedelask:{$id}"),
            );
        }
        if ($weighted) {
            $keyboard->addRow(InlineKeyboardButton::make(
                '⚪️ پوچ (بدون جایزه) · '.Num::persian((string) FairLottery::blankWeight($config)).'٪',
                callback_data: 'lprizewt:'.FairLottery::id(FairLottery::cash(0)),
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:lottery'));

        $body = $weighted
            ? "حالت شانسی: هر جایزه درصد خودش را دارد — روی ردیف بزنید تا عوضش کنید.\n"
                ."«پوچ» سهمی است که گردونه روی آن می‌ایستد و چیزی نمی‌دهد.\n\n".$this->oddsLines($context, $config)
            : "هر جایزه فقط یک‌بار ثبت می‌شود و همه گزینه‌ها دقیقاً شانس برابر دارند.\n"
                .'💰 «مبلغ» به کیف پول اضافه می‌شود · 🎟 «کد تخفیف» یک کد یک‌بارمصرف و تاریخ‌دار برای برنده ساخته می‌شود · 🎁 «کانفیگ» یک سرویس رایگان از پلن انتخابی ساخته می‌شود.'
                .($prizes === [] ? '' : "\nشانس هر گزینه: ".number_format(FairLottery::probability($prizes) * 100, 2).'٪');

        $context->bot->editMessageText(
            text: '🎁 جوایز گردونه ('.count($prizes).") گزینه\n━━━━━━━━━━━━━━\n".$body,
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Step 1 of adding a prize: WHICH KIND, because there are four of them now.
     *
     * Cash was the only prize the wheel could pay, and cash is the most expensive reward a shop has:
     * it is spendable on anything and worth its face value whether or not the winner ever buys again.
     * A discount code costs nothing unless it produces a sale — and it produces one because it
     * expires. «چرا نمیتونم گردونه شانس رو با کد تخفیف بذارم» was asking for the cheaper prize. A
     * config is the prize customers actually want: the product itself, built free from a plan.
     *
     * A picker rather than a typed «type» field: named buttons cannot be mistyped, and the wizard
     * that follows differs per kind (a percentage needs a validity period; a config needs a plan).
     */
    public function addPrize(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'lprize_wizard' => []])]);

        $context->bot->editMessageText(
            text: Ui::screen('➕ افزودن جایزه',
                'این گزینه از گردونه چه چیزی به برنده می‌دهد؟',
                '',
                Ui::field('💰', 'مبلغ نقدی', 'به کیف پول برنده اضافه می‌شود'),
                Ui::field('🎟', 'کد تخفیف درصدی', 'مثلاً ۲۰٪ — یک‌بارمصرف و تاریخ‌دار'),
                Ui::field('🎟', 'کد تخفیف مبلغی', 'مثلاً ۳۰٬۰۰۰ تومان — یک‌بارمصرف و تاریخ‌دار'),
                Ui::field('🎁', 'کانفیگ', 'یک سرویس رایگان از پلنی که انتخاب می‌کنید'),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💰 مبلغ نقدی (کیف پول)', callback_data: 'lprizekind:cash'))
                ->addRow(InlineKeyboardButton::make('🎟 کد تخفیف درصدی', callback_data: 'lprizekind:percent'))
                ->addRow(InlineKeyboardButton::make('🎟 کد تخفیف مبلغی', callback_data: 'lprizekind:fixed'))
                ->addRow(InlineKeyboardButton::make('🎁 کانفیگ (سرویس رایگان)', callback_data: 'lprizekind:config'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'lotteryprizes')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 2: the kind is chosen, so ask for the one thing it needs. */
    public function pickKind(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! in_array($kind, ['cash', 'percent', 'fixed', 'config'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['lprize_wizard' => ['kind' => $kind]])]);

        // A config's «one thing» is a plan, and a plan is picked, not typed.
        if ($kind === 'config') {
            $this->planPicker($context, 0);

            return;
        }

        $this->wizard->arm($admin->fresh() ?? $admin, 'lprizeamt');

        $prompt = match ($kind) {
            'percent' => 'درصد تخفیف را بفرستید (۱ تا ۱۰۰):',
            'fixed' => 'مبلغ تخفیف کد (تومان) را بفرستید:',
            default => 'مبلغ جایزه (تومان) را بفرستید — عدد ۰ برای «پوچ»:',
        };

        $context->bot->editMessageText(text: $prompt, reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin));
        $context->bot->answerCallbackQuery();
    }

    /** Step 2 of a config prize: the shop's active plans, a page at a time. */
    public function planPicker(BotContext $context, int $page): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $plans = Plan::where('tenant_id', $context->tenant->id)->where('is_active', true)
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('id')->get();

        if ($plans->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'هیچ پلن فعالی ندارید. اول یک پلن بسازید.', show_alert: true);

            return;
        }

        $total = $plans->count();
        $page = Pager::clamp($page, $total, self::PLANS_PAGE);
        $kb = InlineKeyboardMarkup::make();
        foreach ($plans->slice(Pager::offset($page, self::PLANS_PAGE), self::PLANS_PAGE) as $plan) {
            $kb->addRow(InlineKeyboardButton::make(
                '📦 '.Ui::label((string) $plan->name, 40).($plan->hasExpiry() ? ' · '.$plan->durationLabel() : ''),
                callback_data: "lprizeplan:{$plan->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "lprizeplp:{$p}", self::PLANS_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'lprizeadd'));

        $context->bot->editMessageText(
            text: Ui::screen('🎁 جایزهٔ کانفیگ',
                'کدام پلن؟ برای برنده یک سرویس رایگان از همین پلن ساخته می‌شود — یا اگر محصول آماده باشد، یکی از انبارش تحویل داده می‌شود.',
                'این سرویس فروش حساب نمی‌شود: نه از اعتبار نماینده کم می‌شود، نه پورسانت معرفی و نه کش‌بک می‌گیرد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickPlan(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $plan = Plan::where('tenant_id', $context->tenant->id)->where('is_active', true)->find($planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد یا غیرفعال است.', show_alert: true);

            return;
        }

        $prize = FairLottery::config($plan->id, (string) $plan->name);
        if ($this->isDuplicate($context, $prize)) {
            $context->bot->answerCallbackQuery(text: 'این پلن قبلاً روی گردونه است. پلن دیگری انتخاب کنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery();
        $this->store($context, $context->user(), $prize);
    }

    /**
     * Step 2: the amount they typed.
     *
     * Re-arms on a rejected value, because handleFallback clears `awaiting` before dispatching — a
     * step that asks again without re-arming leaves a prompt whose keyboard is lying about the state.
     */
    public function savePrize(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }

        $digits = trim(Num::normalize($text));

        if (! preg_match('/^\d+$/', $digits)) {
            $this->retry($context, $admin, 'یک عدد معتبر بفرستید (۰ = پوچ):');

            return;
        }

        $kind = (string) ($admin->meta['lprize_wizard']['kind'] ?? 'cash');
        $number = max(0, (int) $digits);

        if ($kind === 'percent' && ($number < 1 || $number > 100)) {
            $this->retry($context, $admin, 'درصد باید بین ۱ و ۱۰۰ باشد. دوباره بفرستید:');

            return;
        }
        if ($kind === 'fixed' && $number < 1) {
            $this->retry($context, $admin, 'مبلغ تخفیف باید بیشتر از صفر باشد. دوباره بفرستید:');

            return;
        }

        // A coupon needs one more thing than cash does: how long the winner has to use it. It is the
        // whole reason a code is the cheaper prize, so it is asked rather than assumed.
        if ($kind !== 'cash') {
            $wizard = array_merge($admin->meta['lprize_wizard'] ?? [], ['value' => $number]);
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['lprize_wizard' => $wizard])]);
            $this->wizard->arm($admin->fresh() ?? $admin, 'lprizedays');
            $context->bot->sendMessage(
                text: 'کد چند روز اعتبار داشته باشد؟ (عدد روز — خالی/۰ برای '.Num::persian((string) FairLottery::DEFAULT_DAYS).' روز):',
                reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
            );

            return;
        }

        $this->storeTyped($context, $admin, FairLottery::cash($number));
    }

    /** The last step of a coupon prize: how long the winner's code lives. */
    public function savePrizeDays(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }

        $wizard = $admin->meta['lprize_wizard'] ?? [];
        $kind = (string) ($wizard['kind'] ?? '');
        $value = (int) ($wizard['value'] ?? 0);

        if (! in_array($kind, ['percent', 'fixed'], true) || $value < 1) {
            $context->bot->sendMessage(
                text: 'اطلاعات جایزه ناقص است؛ لطفاً از ابتدا اضافه کنید.',
                reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'),
            );

            return;
        }

        $digits = trim(Num::normalize($text));
        // Blank is a real answer here — it means «the default» — so only a non-empty non-number is
        // refused. A wizard that rejects «enter» is a wizard people fight with.
        if ($digits !== '' && ! preg_match('/^\d+$/', $digits)) {
            $this->wizard->arm($admin, 'lprizedays');
            $context->bot->sendMessage(
                text: 'تعداد روز را با رقم بفرستید (یا خالی بفرستید برای پیش‌فرض):',
                reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
            );

            return;
        }

        $days = $digits === '' || (int) $digits < 1 ? FairLottery::DEFAULT_DAYS : (int) $digits;

        $this->storeTyped($context, $admin, FairLottery::discount($kind, $value, $days));
    }

    /** ✏️ on a weighted row: ask for that prize's (or the blank's) percentage. */
    public function editWeight(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $config = $this->config($context);
        if (! FairLottery::isWeighted($config)) {
            $context->bot->answerCallbackQuery(text: 'حالت شانسی خاموش است؛ همهٔ جایزه‌ها شانس برابر دارند.', show_alert: true);
            $this->prizes($context);

            return;
        }
        $prize = $this->weightTarget($config, $ref);
        if ($prize === null) {
            $context->bot->answerCallbackQuery(text: 'این جایزه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->prizes($context);

            return;
        }

        $others = FairLottery::configuredTotal($config) - FairLottery::weightOf($config, $prize);
        $this->ask(
            $context,
            $context->user(),
            'lprizepct:'.FairLottery::id($prize),
            '🎯 شانس «'.(FairLottery::isBlank($prize) ? 'پوچ (بدون جایزه)' : FairLottery::label($prize)).'»'
                ."\nالان: ".Num::persian((string) FairLottery::weightOf($config, $prize)).'٪'
                ."\n\nدرصد تازه را بفرستید (۰ تا ۱۰۰):\n".self::remainderHint($others),
            edit: true,
        );
    }

    /**
     * The percentage step — for the prize the add-wizard just built (no payload), or for an
     * existing row's ✏️ (payload = that prize's id).
     */
    public function saveWeight(BotContext $context, BotUser $admin, string $ref, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }

        $state = $ref === '' ? 'lprizepct' : "lprizepct:{$ref}";
        $percent = Num::intOrNull($text);
        if ($percent === null || $percent < 0 || $percent > 100) {
            $this->reask($context, $admin, $state, 'یک عدد بین ۰ تا ۱۰۰ بفرستید:');

            return;
        }

        $config = $this->config($context);

        // A new prize: the wizard holds it, and it is stored together with its share.
        if ($ref === '') {
            // Stored compact, so a cash prize waits here as a bare integer.
            $pending = $admin->meta['lprize_wizard']['pending'] ?? null;
            $prize = $pending !== null ? (FairLottery::normalize([$pending])[0] ?? null) : null;
            if ($prize === null) {
                $context->bot->sendMessage(
                    text: 'اطلاعات جایزه ناقص است؛ لطفاً از ابتدا اضافه کنید.',
                    reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'),
                );

                return;
            }
            if ($this->isDuplicate($context, $prize)) {
                $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
                $context->bot->sendMessage(text: 'این جایزه در این فاصله ثبت شده بود.', reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'));

                return;
            }
            LotteryWheel::addPrize($context->tenant, $prize, $percent);
            $config = $this->config($context);
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

            $context->bot->sendMessage(
                text: '✅ جایزه اضافه شد: '.FairLottery::label($prize).' — '.Num::persian((string) $percent)."٪\n".self::totalNote(FairLottery::configuredTotal($config)),
                reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'),
            );

            return;
        }

        $prize = $this->weightTarget($config, $ref);
        if ($prize === null) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: 'این جایزه پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'));

            return;
        }

        LotteryWheel::setWeight($context->tenant, $ref, $percent);
        $config = $this->config($context);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: '✅ شانس «'.(FairLottery::isBlank($prize) ? 'پوچ' : FairLottery::label($prize)).'» شد '.Num::persian((string) $percent)."٪\n"
                .self::totalNote(FairLottery::configuredTotal($config)),
            reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'),
        );
    }

    /**
     * Confirm before removing a prize.
     *
     * A list row's 🗑 is a mis-tap away from the row above it, and the prize table is the shape of the
     * whole game — deleting the wrong line changes what every future spin can pay out.
     */
    public function confirmDelete(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $prize = FairLottery::find($this->config($context)['prizes'] ?? [], $ref);

        if ($prize === null) {
            $context->bot->answerCallbackQuery(text: 'این جایزه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->prizes($context);

            return;
        }

        $context->bot->editMessageText(
            text: '⚠️ حذف جایزهٔ «'.FairLottery::label($prize)."»\n\n"
                .'این جایزه از گردونه برداشته می‌شود و شانس بقیهٔ جایزه‌ها بازتوزیع می‌شود. مطمئنید؟',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: 'lprizedel:'.FairLottery::id($prize)))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'lotteryprizes')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The confirmed 🗑 — by id, so it removes exactly the prize that was on screen, or nothing. */
    public function delete(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        if (! LotteryWheel::removePrize($context->tenant, $ref)) {
            $context->bot->answerCallbackQuery(text: 'این جایزه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->prizes($context);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->prizes($context);
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * The prize a percentage is for: a listed prize by its id, or the blank share — which has an id
     * of its own whether or not a «۰ تومان» row is on the list.
     */
    private function weightTarget(array $config, string $ref): ?array
    {
        return LotteryWheel::weightTarget($config, $ref);
    }

    /** A prize from a TYPED step: a duplicate is refused with the amount step re-armed. */
    private function storeTyped(BotContext $context, BotUser $admin, array $prize): void
    {
        if ($this->isDuplicate($context, $prize)) {
            $this->retry($context, $admin, 'این جایزه قبلاً ثبت شده است. برای حفظ شانس برابر، جایزهٔ دیگری بفرستید:');

            return;
        }

        $this->store($context, $admin, $prize);
    }

    /**
     * Two identical prizes would double that outcome's chance while the screen still says every
     * option is equally likely. The identity is the whole SHAPE: a 20% coupon for seven days and a
     * 20% coupon for thirty are two different prizes; a config is its plan.
     */
    private function isDuplicate(BotContext $context, array $prize): bool
    {
        $keys = array_map(FairLottery::key(...), FairLottery::normalize($this->config($context)['prizes'] ?? []));

        return in_array(FairLottery::key($prize), $keys, true);
    }

    /**
     * Put one canonical prize on the wheel — or, on a weighted wheel, ask its percentage first.
     *
     * @param  array{kind:string, amount:int, type:string, value:int, days:int}  $prize
     */
    private function store(BotContext $context, BotUser $admin, array $prize): void
    {
        $config = $this->config($context);

        // A weighted wheel needs one more answer: this prize's share. «پوچ» is the blank share row,
        // so a «۰ تومان» prize on a weighted wheel is stored as-is and its share edited there.
        if (FairLottery::isWeighted($config) && ! FairLottery::isBlank($prize)) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], [
                'lprize_wizard' => ['pending' => FairLottery::compact($prize)],
            ])]);
            $this->ask(
                $context,
                $admin->fresh() ?? $admin,
                'lprizepct',
                '🎯 شانس «'.FairLottery::label($prize)."» چند درصد باشد؟ (۰ تا ۱۰۰)\n".self::remainderHint(FairLottery::configuredTotal($config)),
            );

            return;
        }

        // Stored compactly: a cash prize goes back to a bare integer, so a shop that never uses a
        // coupon keeps exactly the configuration it had before prizes had kinds.
        LotteryWheel::addPrize($context->tenant, $prize);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['lprize_wizard' => null, 'awaiting' => null])]);

        $context->bot->sendMessage(
            text: '✅ جایزه اضافه شد: '.FairLottery::label($prize),
            reply_markup: $this->backTo('lotteryprizes', '🔙 بازگشت'),
        );
    }

    /** The odds table as the admin reads it — set share, real chance, and whether the total is 100. */
    private function oddsLines(BotContext $context, array $config): string
    {
        $odds = FairLottery::odds($config);
        if ($odds === []) {
            return 'هنوز جایزه‌ای ندارید.';
        }

        $chances = FairLottery::chances($odds);
        $lines = ['🎯 شانس‌ها:'];
        foreach ($odds as $i => $outcome) {
            $prize = $outcome['prize'];
            $lines[] = '• '.(FairLottery::isBlank($prize) ? 'پوچ' : FairLottery::label($prize))
                .' — '.FairLottery::percentLabel($chances[$i])
                .(LotteryScreen::available($context->tenant, $prize) ? '' : ' ⚠️ پلنش غیرفعال/ناموجود است و فعلاً از گردونه کنار گذاشته می‌شود');
        }
        $lines[] = self::totalNote(FairLottery::total($odds));

        return implode("\n", $lines);
    }

    /** «✅ مجموع ۱۰۰٪», or what happens while it is not. */
    public static function totalNote(int $total): string
    {
        if ($total === 100) {
            return '✅ مجموع شانس‌ها: ۱۰۰٪';
        }
        if ($total === 0) {
            return '⚠️ مجموع شانس‌ها صفر است — تا درصدی تعیین نکنید، گردونه فقط «پوچ» می‌دهد.';
        }

        return '⚠️ مجموع شانس‌ها '.Num::persian((string) $total).'٪ است، نه ۱۰۰٪. تا درستش کنید، شانس‌ها به نسبت حساب می‌شوند'
            .' (هر درصد تقسیم بر '.Num::persian((string) $total).') و مشتری همان شانس واقعی را می‌بیند.';
    }

    /** What is left of 100 for the prize being set. */
    private static function remainderHint(int $others): string
    {
        return $others >= 100
            ? 'بقیهٔ گزینه‌ها الان '.Num::persian((string) $others).'٪ دارند.'
            : 'بقیهٔ گزینه‌ها '.Num::persian((string) $others).'٪ دارند — برای رسیدن به ۱۰۰٪: '.Num::persian((string) (100 - $others)).'٪';
    }

    private function retry(BotContext $context, BotUser $admin, string $message): void
    {
        $this->wizard->arm($admin, 'lprizeamt');
        $context->bot->sendMessage(text: $message, reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin));
    }

    private function config(BotContext $context): array
    {
        return LotteryWheel::config($context->tenant);
    }

    private function save(BotContext $context, array $config): void
    {
        LotteryWheel::save($context->tenant, $config);
    }
}
