<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Panels\PanelType;
use App\Support\AdminNav;
use App\Support\FixedTerms;
use App\Support\Num;
use App\Support\TrialPolicy;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The free sample: how much, for how long, and on which server.
 *
 * A trial is the cheapest thing a shop can offer and the easiest to get wrong in both directions. Too
 * small and it proves nothing; too generous and it becomes the product, because a customer who can
 * get a working connection for free every week never buys one.
 *
 * ── Hours, not just days ────────────────────────────────────────────────────────────────────
 *
 * The duration is days AND hours because the useful trial lengths are below a day — six hours, twelve
 * — and a days-only field forces a shop to choose between «one day» and «none». The labels fold them
 * back into one readable phrase so the customer never sees «0 روز و 6 ساعت».
 *
 * ── A test is of a SERVER, and the seller says which ones ───────────────────────────────────
 *
 * The customer picks a panel from the ones ticked here, and the test is built on that panel. Which
 * servers may carry a free account is not a preference but a constraint the seller lives with: a panel
 * bought on a per-user licence cannot hand out free accounts at all, so a shop adds a cheap panel and
 * points tests at that one. Nothing about a plan or an inbound expresses that.
 *
 * The two rules that decide how often, both here: how many tests one person gets, and whether that
 * allowance comes back on its own. TrialPolicy owns the arithmetic; this screen only sets the numbers.
 */
class TrialScreen extends BotScreen
{
    /** The largest free test a typed value may set — a test, not a plan. */
    public const MAX_GB = 1000;

    /** Typed hours on the shop default: a month of hours, past which «روز» is the right field. */
    public const MAX_HOURS = 720;

    /**
     * The hub: what a test IS, who may take one, and where it is built — four questions, four
     * destinations, and no wall of buttons.
     *
     * It used to be one screen carrying nine rows and thirty-odd buttons: four volumes, four day
     * counts, four hour counts, three «دلخواه» prompts, four caps, an unlimited toggle, four reset
     * periods, a server picker and a bulk reset — all of it live, all of it one mis-tap from
     * changing what the shop gives away. Nothing said which of the thirty was the one you wanted,
     * and «ریست تست همهٔ کاربران» sat two rows above «بازگشت».
     *
     * Now each question is its own screen, the hub states the current answers in the order a seller
     * reads them, and the destructive one is the only thing on its row.
     */
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $source = $this->source($context);
        $settings = TrialPolicy::settings($context->tenant);
        $on = $context->tenant->switch('trial', true);
        $panels = $source->panels()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get();
        $open = $panels->filter(fn (Panel $p) => TrialPolicy::allowsPanel($context->tenant, (int) $p->id));
        $tailored = $open->filter(fn (Panel $p) => TrialPolicy::panelDiffers($p))->count();

        $servers = match (true) {
            $panels->isEmpty() => 'هیچ سرور فعالی ثبت نشده',
            $open->isEmpty() => 'هیچ سروری برای تست باز نیست',
            default => Num::persian((string) $open->count()).' سرور باز'
                .($tailored > 0 ? ' — '.Num::persian((string) $tailored).' سرور سهمیهٔ اختصاصی دارد' : ''),
        };

        $text = "🎁 تست رایگان\n━━━━━━━━━━━━━━\n"
            .'وضعیت: '.($on ? '🟢 روشن' : '🔴 خاموش')."\n"
            ."\n"
            .'📦 حجم هر تست: '.Ui::gb($settings['gb'])." گیگ\n"
            .'⏱ مدت هر تست: '.Ui::duration($settings['days'], $settings['hours'])."\n"
            .'🎟 سهمیهٔ هر کاربر: '.($settings['max'] === TrialPolicy::UNLIMITED
                ? 'از هر سرور یک تست'
                : Num::persian((string) $settings['max']).' تست')."\n"
            .'♻️ بازنشانی سهمیه: '.($settings['window'] > 0 ? 'هر '.Num::persian((string) $settings['window']).' روز' : 'خاموش')."\n"
            ."🖥 سرورهای تست: {$servers}\n"
            .'📍 لوکیشن تست: '.TrialPolicy::LOCATION_MODES[$settings['locations']]."\n\n"
            .'کاربر با زدن «تست رایگان» یکی از سرورهای باز را انتخاب می‌کند و تست روی همان ساخته می‌شود.';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($on ? '🟢 تست رایگان: روشن' : '🔴 تست رایگان: خاموش', callback_data: 'admin:toggle:trial'))
            ->addRow(
                InlineKeyboardButton::make('📦 حجم تست', callback_data: 'attvol'),
                InlineKeyboardButton::make('⏱ مدت تست', callback_data: 'atttime'),
            )
            ->addRow(InlineKeyboardButton::make('🎟 سهمیهٔ هر کاربر', callback_data: 'attquota'))
            ->addRow(InlineKeyboardButton::make('🖥 سرورهای تست و سهمیهٔ هرکدام', callback_data: 'attrialsrv'))
            ->addRow(InlineKeyboardButton::make('📍 لوکیشن تست', callback_data: 'attlocs'))
            ->addRow(InlineKeyboardButton::make('♻️ ریست سابقهٔ تست کاربران', callback_data: 'admin:trialreset'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** How much traffic one test carries, for every server that has no figure of its own. */
    public function volume(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $gb = TrialPolicy::settings($context->tenant)['gb'];
        $tick = fn (float $v) => abs($gb - $v) < 0.0001 ? '✅ ' : '';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($tick(0.1).'۰.۱ گیگ', callback_data: 'atgb:0.1'),
                InlineKeyboardButton::make($tick(0.2).'۰.۲ گیگ', callback_data: 'atgb:0.2'),
                InlineKeyboardButton::make($tick(0.5).'۰.۵ گیگ', callback_data: 'atgb:0.5'),
                InlineKeyboardButton::make($tick(1).'۱ گیگ', callback_data: 'atgb:1'),
            )
            ->addRow(
                InlineKeyboardButton::make($tick(2).'۲ گیگ', callback_data: 'atgb:2'),
                InlineKeyboardButton::make($tick(5).'۵ گیگ', callback_data: 'atgb:5'),
                InlineKeyboardButton::make($tick(10).'۱۰ گیگ', callback_data: 'atgb:10'),
            )
            ->addRow(InlineKeyboardButton::make('✏️ حجم دلخواه', callback_data: 'atgbcustom'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'));

        $context->bot->editMessageText(
            text: "📦 حجم هر تست\n━━━━━━━━━━━━━━\n"
                .'حجم فعلی: '.Ui::gb($gb)." گیگ\n\n"
                .'این حجم برای همهٔ سرورها اعمال می‌شود، مگر سروری سهمیهٔ اختصاصی داشته باشد '
                .'(🖥 سرورهای تست).',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** How long one test lasts. Days and hours together, because that is how a trial is thought of. */
    public function duration(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $settings = TrialPolicy::settings($context->tenant);
        // The STORED pair, not the effective one, so the tick sits on the button that was pressed.
        // They differ in exactly one place — zero days AND zero hours, which the floor reads as one
        // day — and a tick on «۱ روز» there would claim a setting nobody chose.
        $raw = TrialPolicy::raw($context->tenant);
        $rawDays = max(0, (int) ($raw['days'] ?? 1));
        $rawHours = max(0, (int) ($raw['hours'] ?? 0));
        $floored = $rawDays === 0 && $rawHours === 0;
        $tick = fn (int $d, int $h) => $rawDays === $d && $rawHours === $h ? '✅ ' : '';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($tick(0, 1).'۱ ساعت', callback_data: 'attdur:0:1'),
                InlineKeyboardButton::make($tick(0, 6).'۶ ساعت', callback_data: 'attdur:0:6'),
                InlineKeyboardButton::make($tick(0, 12).'۱۲ ساعت', callback_data: 'attdur:0:12'),
            )
            ->addRow(
                InlineKeyboardButton::make($tick(1, 0).'۱ روز', callback_data: 'attdur:1:0'),
                InlineKeyboardButton::make($tick(3, 0).'۳ روز', callback_data: 'attdur:3:0'),
                InlineKeyboardButton::make($tick(7, 0).'۷ روز', callback_data: 'attdur:7:0'),
            )
            ->addRow(
                InlineKeyboardButton::make('✏️ روز دلخواه', callback_data: 'atdayscustom'),
                InlineKeyboardButton::make('✏️ ساعت دلخواه', callback_data: 'athourscustom'),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'));

        $context->bot->editMessageText(
            text: "⏱ مدت هر تست\n━━━━━━━━━━━━━━\n"
                .'مدت فعلی: '.Ui::duration($settings['days'], $settings['hours'])."\n"
                .($floored ? "(۰ روز و ۰ ساعت ممکن نیست، پس ۱ روز در نظر گرفته می‌شود)\n" : '')
                ."\nروز و ساعت با هم مدت تست را می‌سازند؛ «۶ ساعت» یعنی ۰ روز و ۶ ساعت.",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** How many tests one person gets, and whether that allowance comes back on its own. */
    public function quota(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $settings = TrialPolicy::settings($context->tenant);
        $max = $settings['max'];
        $window = $settings['window'];
        $tick = fn (bool $on) => $on ? '✅ ' : '';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($tick($max === 1).'۱ تست', callback_data: 'attmax:1'),
                InlineKeyboardButton::make($tick($max === 2).'۲ تست', callback_data: 'attmax:2'),
                InlineKeyboardButton::make($tick($max === 3).'۳ تست', callback_data: 'attmax:3'),
                InlineKeyboardButton::make($tick($max === 5).'۵ تست', callback_data: 'attmax:5'),
            )
            ->addRow(
                InlineKeyboardButton::make($tick($max === TrialPolicy::UNLIMITED).'♾ هر سرور یک تست', callback_data: 'attmax:0'),
                InlineKeyboardButton::make('✏️ سقف دلخواه', callback_data: 'attmaxcustom'),
            )
            ->addRow(
                InlineKeyboardButton::make($tick($window === 0).'🚫 خاموش', callback_data: 'attwindow:0'),
                InlineKeyboardButton::make($tick($window === 7).'هر ۷ روز', callback_data: 'attwindow:7'),
                InlineKeyboardButton::make($tick($window === 30).'هر ۳۰ روز', callback_data: 'attwindow:30'),
            )
            ->addRow(InlineKeyboardButton::make('✏️ دورهٔ بازنشانی دلخواه', callback_data: 'attwindowcustom'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'));

        $context->bot->editMessageText(
            text: "🎟 سهمیهٔ هر کاربر\n━━━━━━━━━━━━━━\n"
                .'سقف: '.($max === TrialPolicy::UNLIMITED ? 'بدون سقف — از هر سرور یک تست' : Num::persian((string) $max).' تست')."\n"
                .'بازنشانی: '.($window > 0 ? 'هر '.Num::persian((string) $window).' روز' : 'خاموش')."\n\n"
                ."با سقف عددی، مشتری همان تعداد تست می‌گیرد — از هر سروری که بخواهد، حتی یک سرور. «هر سرور یک تست» گزینهٔ بدون سقف است.\n"
                .'بازنشانی یعنی تست‌های قدیمی‌تر از این تعداد روز دیگر شمرده نمی‌شوند، پس سهمیهٔ هر کاربر خودش برمی‌گردد.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Confirm step before wiping every user's trial history (bulk, per project UX rules). */
    public function confirmReset(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $source = $this->source($context);
        $familyIds = TrialPolicy::familyIds($source);
        // Count with the SAME PHP-truthy logic the trial BLOCK uses (a JSON `where` can miss
        // values stored as true/1/"1"), so the number always matches reality.
        // Counted in pages. A JSON `where` can miss values stored as true/1/"1", so the PHP
        // truthiness test has to stay — but hydrating every user of the tenant family to reach one
        // number put a 100k-row table through memory inside a webhook. chunkById keeps it flat.
        $count = 0;
        BotUser::acrossTenants()->whereIn('tenant_id', $familyIds)
            ->select(['id', 'meta'])
            ->orderBy('id')
            ->chunkById(1000, function ($users) use (&$count) {
                foreach ($users as $u) {
                    // TrialPolicy reads BOTH marks — the log a plan-picked test writes and the legacy
                    // boolean older installs carry — so the number cannot disagree with the block.
                    $count += TrialPolicy::hasAny($u) ? 1 : 0;
                }
            });

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، ریست کن', callback_data: 'admin:trialresetok'))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:trial'));

        $context->bot->editMessageText(
            text: "♻️ ریست تست همهٔ کاربران\n━━━━━━━━━━━━━━\n"
                ."سابقهٔ استفاده از تست برای همهٔ کاربران پاک می‌شود و می‌توانند دوباره تست رایگان بگیرند.\n\n"
                ."👥 کاربرانی که تاکنون تست گرفته‌اند: {$count}\n\nادامه می‌دهید؟",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Clear the trial_used flag across the whole tenant family, so everyone can take a trial again. */
    public function reset(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $source = $this->source($context);
        $familyIds = TrialPolicy::familyIds($source);
        // Clear with the SAME PHP-truthy logic the trial BLOCK uses — a JSON `where` can miss
        // values stored as true/1/"1", which left users blocked while reset reported 0.
        $affected = 0;
        BotUser::acrossTenants()->whereIn('tenant_id', $familyIds)->chunkById(500, function ($users) use (&$affected) {
            foreach ($users as $u) {
                if (TrialPolicy::hasAny($u)) {
                    $u->forceFill(['meta' => TrialPolicy::forget($u)])->save();
                    $affected++;
                }
            }
        });

        $context->bot->editMessageText(
            text: "✅ تست همهٔ کاربران ریست شد.\n{$affected} کاربر اکنون می‌توانند دوباره تست رایگان دریافت کنند.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'),
            ),
        );
        $context->bot->answerCallbackQuery(text: 'ریست شد ✅');
    }

    public function setVolume(BotContext $context, float $gb): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $value = max(0.01, round($gb, 3));
        TrialPolicy::save($context->tenant, 'gb', $value);
        $context->bot->answerCallbackQuery(text: 'حجم تست: '.Ui::gb($value).' گیگ ✅');
        $this->volume($context);
    }

    /**
     * A duration preset — days AND hours in one write.
     *
     * The old screen had a row of days and a row of hours, each of which reads like a complete
     * answer. Pressing «۳ روز» and then «۱۲ ساعت» gave three days and twelve hours, which is not
     * what either tap said, and the only clue was a summary line the admin had stopped reading.
     */
    public function setDuration(BotContext $context, int $days, int $hours): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        TrialPolicy::save($context->tenant, 'days', max(0, $days));
        TrialPolicy::save($context->tenant, 'hours', max(0, $hours));
        $context->bot->answerCallbackQuery(text: 'مدت تست: '.$this->effectiveDuration($context).' ✅');
        $this->duration($context);
    }

    /** What the shop's trial duration actually is after the one-day floor — what the admin should be told. */
    private function effectiveDuration(BotContext $context): string
    {
        $settings = TrialPolicy::settings($context->tenant);

        return Ui::duration($settings['days'], $settings['hours']);
    }

    /**
     * How many tests one person gets. 0 = no cap, which means «one test per server»: they may try
     * every server once, and no server twice. A number is a number, on any servers.
     */
    public function setMax(BotContext $context, int $max): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $max = max(TrialPolicy::UNLIMITED, min(TrialPolicy::MAX_CAP, $max));
        TrialPolicy::save($context->tenant, 'max', $max);
        $context->bot->answerCallbackQuery(text: $max === TrialPolicy::UNLIMITED ? 'سقف: از هر سرور یک تست ✅' : "سقف تست: {$max} ✅");
        $this->quota($context);
    }

    /**
     * The periodic reset, as a WINDOW rather than a scheduled wipe.
     *
     * «تست‌ها هر ۳۰ روز صفر شود» is what a seller asks for, and a cron that clears everybody at
     * midnight is the wrong way to give it to them: it resets a customer who tested yesterday
     * alongside one who tested a month ago, and it needs a job that can fail. Counting only the tests
     * taken inside the last N days is the same promise, per person, with nothing to run.
     */
    public function setWindow(BotContext $context, int $days): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $days = max(0, min(3650, $days));
        TrialPolicy::save($context->tenant, 'window', $days);
        $context->bot->answerCallbackQuery(text: $days === 0 ? 'بازنشانی دوره‌ای خاموش شد' : "بازنشانی: هر {$days} روز ✅");
        $this->quota($context);
    }

    public function askField(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "trial{$field}"])]);
        $label = match ($field) {
            'gb' => 'حجم (گیگ) — اعشاری مجاز است، مثل 0.1',
            'hours' => 'مدت (ساعت)',
            'max' => 'سقف تعداد تست هر کاربر (۰ = از هر سرور یک تست)',
            'window' => 'دورهٔ بازنشانی به روز (۰ = خاموش)',
            default => 'مدت (روز)',
        };
        $context->bot->editMessageText(text: "✏️ مقدار دلخواه {$label} را ارسال کنید:", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $field, string $raw): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'marketing')->allowed) {
            return;
        }
        $norm = Num::normalize($raw);
        if ($field === 'gb') {
            // Refused rather than floored: «abc» or «0» was saved as 0.01 GB — ten megabytes for every
            // test in the shop — under a «✅ تنظیم شد». The per-server field has always re-asked.
            $value = self::typedGb($raw) ?? 0.0;
            if ($value <= 0 || $value > self::MAX_GB) {
                $this->wizard->arm($admin, 'trialgb');
                $context->bot->sendMessage(
                    text: '❌ حجم معتبر نیست. عددی بزرگ‌تر از صفر و حداکثر '.Num::persian((string) self::MAX_GB).' گیگ بفرستید، مثل 0.5:',
                    reply_markup: $this->stepKeyboard($admin),
                );

                return;
            }
            $shown = Ui::gb($value).' گیگ';
        } else {
            // A non-number became 0, and a trial of 0 days/hours expires the moment it is issued —
            // the customer gets a broken service and the seller a support ticket.
            $val = Num::intOrNull($raw);
            if ($val === null) {
                $this->wizard->arm($admin, "trial{$field}");
                $context->bot->sendMessage(text: '❌ این یک عدد نیست. فقط رقم بفرستید:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            $val = match ($field) {
                'max' => max(TrialPolicy::UNLIMITED, min(TrialPolicy::MAX_CAP, $val)),
                'window' => max(0, min(3650, $val)),
                // The same ceilings the per-server duration has; an unbounded day count is an expiry
                // date no panel can store.
                'hours' => max(0, min(self::MAX_HOURS, $val)),
                default => max(0, min(3650, $val)),
            };
            $value = $val;
            $shown = match ($field) {
                'hours' => $val.' ساعت',
                'max' => $val === TrialPolicy::UNLIMITED ? 'سقف «هر سرور یک تست»' : "سقف {$val} تست",
                'window' => $val === 0 ? 'بازنشانی دوره‌ای خاموش' : "بازنشانی هر {$val} روز",
                default => $val.' روز',
            };
        }
        TrialPolicy::save($context->tenant, $field, $value);
        // Same reason as the preset buttons: a typed «۰» for days is a day once the floor has had it,
        // so the confirmation reads back the duration the customer will actually get.
        if ($field === 'days' || $field === 'hours') {
            $shown = 'مدت '.$this->effectiveDuration($context);
        }
        $back = match ($field) {
            'gb' => ['📦 حجم تست', 'attvol'],
            'days', 'hours' => ['⏱ مدت تست', 'atttime'],
            default => ['🎟 سهمیهٔ هر کاربر', 'attquota'],
        };
        $context->bot->sendMessage(text: "✅ تست روی {$shown} تنظیم شد.", reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make($back[0], callback_data: $back[1])));
    }

    /**
     * WHICH SERVERS a test may be opened on — the list the customer is then shown.
     *
     * Per panel, not per location and not per plan, because that is the unit the decision belongs to.
     * A seller who bought one panel on a per-user licence cannot hand out free accounts on it at all,
     * and adds a cheap panel for tests instead; nothing about a plan or an inbound expresses that.
     *
     * Every panel ticked is stored as «no restriction», so a panel added next month joins the test
     * menu on its own instead of being silently left out.
     */
    public function servers(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $panels = $this->source($context)->panels()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get();
        $pinned = TrialPolicy::settings($context->tenant)['panels'];
        $shop = TrialPolicy::settings($context->tenant);

        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $panel) {
            $on = $pinned === [] || in_array((int) $panel->id, $pinned, true);
            $own = TrialPolicy::forPanel($context->tenant, $panel);
            // The figure on the row is what a customer picking this server actually gets, so the
            // list answers «کدام سرور چقدر می‌دهد» without opening anything.
            $quota = TrialPolicy::panelDiffers($panel)
                ? Ui::gb($own['gb']).' گیگ'
                : 'پیش‌فرض';
            $kb->addRow(
                InlineKeyboardButton::make(
                    ($on ? '✅ ' : '⬜️ ').Ui::label((string) $panel->name, 18),
                    callback_data: "attpanel:{$panel->id}",
                ),
                InlineKeyboardButton::make("📦 {$quota}", callback_data: "attpq:{$panel->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make(
            ($pinned === [] ? '✅ ' : '').'🔀 همهٔ سرورها باز باشند',
            callback_data: 'attpanelall',
        ));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'));

        $hint = $panels->filter(fn (Panel $p) => TrialPolicy::allowsPanel($context->tenant, (int) $p->id))
            ->map(fn (Panel $p) => FixedTerms::trialHint($p))->filter()->first();
        $serverHint = $hint !== null ? "\n\n{$hint}" : '';
        $body = $panels->isEmpty()
            ? 'هیچ سرور فعالی ثبت نشده است.'
            : "تیک سمت راست هر سرور یعنی تست روی آن ساخته می‌شود؛ همین‌ها به کاربر نشان داده می‌شوند.\n"
                .'دکمهٔ 📦 برای دادن حجم و مدت اختصاصی به همان سرور است — مثلاً سرور تانل ۱ گیگ و سرور مولتی‌لوکیشن ۰.۲ گیگ.'
                ."\n\nپیش‌فرض فروشگاه: ".Ui::gb($shop['gb']).' گیگ · '.Ui::duration($shop['days'], $shop['hours'])
                .$serverHint;
        $context->bot->editMessageText(text: "🖥 سرورهای تست\n━━━━━━━━━━━━━━\n{$body}", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * One server's own trial allowance — «امکان سقف تست برای هر پنل مشخص بشه».
     *
     * The reason this is per SERVER and not per plan: what a test costs the seller is a property of
     * the machine it runs on. A tunnel panel bought by the terabyte can afford a gigabyte; a
     * multi-location panel licensed per user cannot afford anything but a taste of it. Before this,
     * a shop with both had to set the trial low enough for the expensive server and give away a
     * pointless test on the cheap one — or open only one of them for testing, which is what most
     * did, and then the free test proved nothing about the server the customer wanted.
     *
     * The cap and the reset window stay shop-wide: they describe the PERSON's allowance, and a
     * per-server cap would make «چند تست دارم» depend on which server you were looking at.
     */
    public function panelQuota(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $panel = $this->panel($context, $id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $own = TrialPolicy::panelOverride($panel);
        $eff = TrialPolicy::forPanel($context->tenant, $panel);
        $shop = TrialPolicy::settings($context->tenant);
        $open = TrialPolicy::allowsPanel($context->tenant, (int) $panel->id);
        $tick = fn (bool $on) => $on ? '✅ ' : '';
        $isGb = fn (float $v) => $own['gb'] !== null && abs($own['gb'] - $v) < 0.0001;
        $isDur = fn (int $d, int $h) => $own['has_duration'] && (int) $own['days'] === $d && (int) $own['hours'] === $h;

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $open ? '🟢 تست از این سرور: باز' : '🔴 تست از این سرور: بسته',
                callback_data: "attpt:{$panel->id}",
            ))
            ->addRow(
                InlineKeyboardButton::make($tick($isGb(0.1)).'۰.۱ گیگ', callback_data: "attpgb:{$panel->id}:0.1"),
                InlineKeyboardButton::make($tick($isGb(0.2)).'۰.۲ گیگ', callback_data: "attpgb:{$panel->id}:0.2"),
                InlineKeyboardButton::make($tick($isGb(0.5)).'۰.۵ گیگ', callback_data: "attpgb:{$panel->id}:0.5"),
                InlineKeyboardButton::make($tick($isGb(1)).'۱ گیگ', callback_data: "attpgb:{$panel->id}:1"),
            )
            ->addRow(
                InlineKeyboardButton::make('✏️ حجم دلخواه', callback_data: "attpgbcustom:{$panel->id}"),
                InlineKeyboardButton::make($tick($own['gb'] === null).'🔄 حجم پیش‌فرض', callback_data: "attpgbclear:{$panel->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make($tick($isDur(0, 6)).'۶ ساعت', callback_data: "attpdur:{$panel->id}:0:6"),
                InlineKeyboardButton::make($tick($isDur(0, 12)).'۱۲ ساعت', callback_data: "attpdur:{$panel->id}:0:12"),
                InlineKeyboardButton::make($tick($isDur(1, 0)).'۱ روز', callback_data: "attpdur:{$panel->id}:1:0"),
                InlineKeyboardButton::make($tick($isDur(3, 0)).'۳ روز', callback_data: "attpdur:{$panel->id}:3:0"),
            )
            ->addRow(
                InlineKeyboardButton::make('✏️ مدت دلخواه', callback_data: "attpdurcustom:{$panel->id}"),
                InlineKeyboardButton::make($tick(! $own['has_duration']).'🔄 مدت پیش‌فرض', callback_data: "attpdurclear:{$panel->id}"),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'attrialsrv'));

        $context->bot->editMessageText(
            text: '🖥 سهمیهٔ تست — '.Ui::label((string) $panel->name, 32)."\n━━━━━━━━━━━━━━\n"
                .'وضعیت: '.($open ? '🟢 تست از این سرور باز است' : '🔴 تست از این سرور بسته است')."\n"
                .'📦 حجم: '.Ui::gb($eff['gb']).' گیگ '.($own['gb'] !== null ? '(اختصاصی این سرور)' : '(پیش‌فرض فروشگاه)')."\n"
                .'⏱ مدت: '.Ui::duration($eff['days'], $eff['hours']).' '.($own['has_duration'] ? '(اختصاصی این سرور)' : '(پیش‌فرض فروشگاه)')."\n\n"
                .'پیش‌فرض فروشگاه: '.Ui::gb($shop['gb']).' گیگ · '.Ui::duration($shop['days'], $shop['hours'])."\n"
                .'سرورهای گران‌تر یا لایسنس‌یوزری را کم‌تر بگذارید؛ «🔄 پیش‌فرض» سهمیهٔ اختصاصی را برمی‌دارد.'
                .(($hint = FixedTerms::trialHint($panel)) !== null ? "\n\n{$hint}" : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Open or close testing on this server, staying on the server's own screen. */
    public function togglePanelHere(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $panels = $this->activePanelIds($context);
        if (! in_array($id, $panels, true)) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        TrialPolicy::togglePanel($context->tenant, $id, $panels);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->panelQuota($context, $id);
    }

    public function setPanelVolume(BotContext $context, int $id, float $gb): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $panel = $this->panel($context, $id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $value = max(0.01, round($gb, 3));
        TrialPolicy::savePanel($panel, 'gb', $value);
        $context->bot->answerCallbackQuery(text: 'حجم این سرور: '.Ui::gb($value).' گیگ ✅');
        $this->panelQuota($context, $id);
    }

    public function setPanelDuration(BotContext $context, int $id, int $days, int $hours): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $panel = $this->panel($context, $id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Callback data is client-supplied: the same caps the typed path (savePanelField) applies.
        TrialPolicy::savePanel($panel, 'days', max(0, min(3650, $days)));
        TrialPolicy::savePanel($panel, 'hours', max(0, min(23, $hours)));
        $context->bot->answerCallbackQuery(text: 'مدت این سرور: '.Ui::duration(...$this->panelDurationOf($context, $panel)).' ✅');
        $this->panelQuota($context, $id);
    }

    /** Back to «follow the shop» for one half of a server's allowance. */
    public function clearPanelValue(BotContext $context, int $id, string $what): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $panel = $this->panel($context, $id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($what === 'gb') {
            TrialPolicy::savePanel($panel, 'gb', null);
        } else {
            TrialPolicy::clearPanelDuration($panel);
        }
        $context->bot->answerCallbackQuery(text: 'پیش‌فرض فروشگاه ✅');
        $this->panelQuota($context, $id);
    }

    /** Step 1 of «✏️ حجم دلخواه» / «✏️ مدت دلخواه» for one server. */
    public function askPanelField(BotContext $context, string $field, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $panel = $this->panel($context, $id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "atpq:{$field}:{$id}");
        $prompt = match ($field) {
            'gb' => 'حجم تست این سرور به گیگ (اعشاری مجاز است، مثل 0.2)',
            'hours' => 'ساعت مدت تست این سرور (۲ از ۲ — اگر ساعت اضافه نمی‌خواهید ۰ بفرستید)',
            default => 'روز مدت تست این سرور (۱ از ۲)',
        };
        $context->bot->editMessageText(
            text: '✏️ '.Ui::label((string) $panel->name, 24)."\n━━━━━━━━━━━━━━\n{$prompt} را بفرستید:",
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The typed value for one server. `payload` is «field:id» — the same shape the panel edit
     * wizard uses, so the cancel router can find the server from the last segment.
     */
    public function savePanelField(BotContext $context, BotUser $admin, string $payload, string $raw): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'marketing')->allowed) {
            return;
        }
        [$field, $idPart] = array_pad(explode(':', $payload, 2), 2, null);
        $panel = $this->panel($context, (int) $idPart);
        if (! $panel) {
            $context->bot->sendMessage(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('attrialsrv', '🔙 بازگشت'));

            return;
        }

        if ($field === 'gb') {
            $value = self::typedGb($raw) ?? 0.0;
            if ($value <= 0 || $value > self::MAX_GB) {
                $this->wizard->arm($admin, "atpq:gb:{$panel->id}");
                $context->bot->sendMessage(text: '❌ این یک حجم معتبر نیست. عددی بزرگ‌تر از صفر بفرستید، مثل 0.2:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            TrialPolicy::savePanel($panel, 'gb', $value);
            $context->bot->sendMessage(
                text: '✅ حجم تست این سرور روی '.Ui::gb($value).' گیگ تنظیم شد.',
                reply_markup: $this->backTo("attpq:{$panel->id}", '🔙 بازگشت'),
            );

            return;
        }

        $number = Num::intOrNull($raw);
        if ($number === null || $number < 0) {
            $this->wizard->arm($admin, "atpq:{$field}:{$panel->id}");
            $context->bot->sendMessage(text: '❌ این یک عدد نیست. فقط رقم بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        // Days first, then hours — two prompts rather than one «روز و ساعت» field, because a
        // duration typed as two numbers in one message is exactly the separator input this project
        // does not accept.
        if ($field === 'days') {
            TrialPolicy::savePanel($panel, 'days', min(3650, $number));
            $this->wizard->arm($admin, "atpq:hours:{$panel->id}");
            $context->bot->sendMessage(
                text: '⏱ حالا ساعت را بفرستید (۲ از ۲). اگر ساعت اضافه نمی‌خواهید ۰ بفرستید:',
                reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
            );

            return;
        }

        TrialPolicy::savePanel($panel, 'hours', min(23, $number));
        $context->bot->sendMessage(
            text: '✅ مدت تست این سرور روی '.Ui::duration(...$this->panelDurationOf($context, $panel)).' تنظیم شد.',
            reply_markup: $this->backTo("attpq:{$panel->id}", '🔙 بازگشت'),
        );
    }

    /**
     * A typed gigabyte figure, or null when it is not one.
     *
     * The decimal point arrives as «٫» from a Persian keyboard (and as «/» or «,» from some), and
     * the old `[^0-9.]` strip deleted it: «۰٫۵» became «05» — five gigabytes, ten times what the
     * seller typed, confirmed with a ✅.
     */
    public static function typedGb(string $raw): ?float
    {
        $typed = str_replace(['٫', '/', ',', '،'], '.', trim(Num::normalize($raw)));

        return preg_match('/^\d+(\.\d+)?$/', $typed) ? round((float) $typed, 3) : null;
    }

    /** The panel, scoped to the shop that owns the catalog — never straight from callback data. */
    private function panel(BotContext $context, int $id): ?Panel
    {
        return $this->source($context)->panels()->find($id);
    }

    /** A server's effective duration as [days, hours], for a confirmation that reads back the truth. */
    private function panelDurationOf(BotContext $context, Panel $panel): array
    {
        $eff = TrialPolicy::forPanel($context->tenant, $panel->fresh() ?? $panel);

        return [$eff['days'], $eff['hours']];
    }

    /** Add or remove one panel from the trial set. Emptying it means «all of them» again. */
    public function togglePanel(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $panels = $this->activePanelIds($context);
        if (! in_array($id, $panels, true)) {
            $context->bot->answerCallbackQuery(text: 'این سرور پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // The same decision is editable from the panel's own advanced settings, so the arithmetic
        // lives in TrialPolicy rather than in either screen.
        $pinned = TrialPolicy::togglePanel($context->tenant, $id, $panels);
        $context->bot->answerCallbackQuery(text: $pinned === [] && count($panels) > 1 ? 'همهٔ سرورها ✅' : 'ذخیره شد ✅');
        $this->servers($context);
    }

    /** «همهٔ پنل‌ها» — clear the restriction. */
    public function allPanels(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        TrialPolicy::save($context->tenant, 'panels', []);
        $context->bot->answerCallbackQuery(text: 'همهٔ سرورها ✅');
        $this->servers($context);
    }

    /**
     * «📍 لوکیشن تست» — WHERE on the chosen server a test is built, and what each server does today.
     *
     * The complaint this answers: «برای مشتری فقط یدونه لوکیشن میره برای تست رایگان، هرچی هم تنظیم
     * کردم اوکی نشد». The test was always built on the server's FIRST sellable location, and nothing
     * on any screen said so — so the seller changed every setting that looked related and none of
     * them was the one. Now it is a choice, and the per-server list underneath says, in the seller's
     * own location names, exactly where a test on each server lands and why a location is missing.
     */
    public function locations(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $mode = TrialPolicy::settings($context->tenant)['locations'];
        $kb = InlineKeyboardMarkup::make();
        foreach (TrialPolicy::LOCATION_MODES as $key => $label) {
            $kb->addRow(InlineKeyboardButton::make(($key === $mode ? '✅ ' : '').$label, callback_data: "attlocmode:{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:trial'));

        $help = match ($mode) {
            TrialPolicy::LOC_FIRST => 'تست فقط روی اولین لوکیشن فعال هر سرور (به ترتیب لوکیشن‌ها) ساخته می‌شود.',
            TrialPolicy::LOC_CHOOSE => 'مشتری بعد از انتخاب سرور، یکی از لوکیشن‌های فعال آن را انتخاب می‌کند. سروری که یک لوکیشن دارد مرحلهٔ اضافه ندارد.',
            default => 'یک اکانت تست روی همهٔ لوکیشن‌های فعال سرور ساخته می‌شود. اگر سرویس ساب پنل روشن باشد مشتری یک لینک اشتراک می‌گیرد که همه را دارد؛ اگر خاموش باشد کانفیگ هر لوکیشن جدا ارسال می‌شود.',
        };

        $lines = [];
        $open = $this->source($context)->panels()->where('status', 'active')->with('locations')->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (Panel $p) => TrialPolicy::allowsPanel($context->tenant, (int) $p->id));
        foreach ($open as $panel) {
            $lines[] = '• '.Ui::label((string) $panel->name, 24).': '.$this->whereTestLands($context, $panel);
        }

        $context->bot->editMessageText(
            text: "📍 لوکیشن تست\n━━━━━━━━━━━━━━\n"
                .'حالت فعلی: '.TrialPolicy::LOCATION_MODES[$mode]."\n"
                ."{$help}\n"
                ."حجم و مدت تست برای کل تست است، نه برای هر لوکیشن.\n\n"
                .'🖥 تست هر سرور الان کجا ساخته می‌شود:'."\n"
                .($lines === [] ? 'هیچ سروری برای تست باز نیست.' : implode("\n", $lines))
                ."\n\nفقط لوکیشن‌هایی که «فروش» آن‌ها روشن است و شناسهٔ اینباند/گروه دارند در تست می‌آیند.",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One server's line on «📍 لوکیشن تست»: the locations a test there uses, and why any are missing. */
    private function whereTestLands(BotContext $context, Panel $panel): string
    {
        $eligible = TrialPolicy::trialLocations($panel);
        if ($eligible->isEmpty()) {
            return '⚠️ هیچ لوکیشن فعالی با شناسهٔ اینباند ندارد؛ تست از این سرور ساخته نمی‌شود.';
        }

        $used = TrialPolicy::locationsFor($context->tenant, $panel);
        $names = $used->take(6)->map(fn ($l) => Ui::label((string) $l->name, 20))->implode('، ')
            .($used->count() > 6 ? ' و '.Num::persian((string) ($used->count() - 6)).' مورد دیگر' : '');
        $left = $panel->locations->count() - $eligible->count();
        $tail = $left > 0 ? ' ('.Num::persian((string) $left).' لوکیشن دیگر فروش خاموش یا شناسهٔ خالی دارد)' : '';
        $mode = TrialPolicy::settings($context->tenant)['locations'];
        $hint = FixedTerms::trialHint($panel, $used);
        $tail .= $hint !== null ? "\n   {$hint}" : '';

        return match (true) {
            $mode === TrialPolicy::LOC_ALL && ! TrialPolicy::spansLocations($panel) && $eligible->count() > 1 => "فقط {$names} — پنل "
                .PanelType::label((string) $panel->type).' یک اکانت را روی چند لوکیشن نمی‌سازد، پس تست روی اولین لوکیشن ساخته می‌شود'.$tail,
            $mode === TrialPolicy::LOC_CHOOSE && $used->count() > 1 => "مشتری یکی را انتخاب می‌کند: {$names}".$tail,
            $used->count() > 1 => "{$names} (یک اکانت روی هر ".Num::persian((string) $used->count()).' لوکیشن)'.$tail,
            default => $names.$tail,
        };
    }

    /** Pick «همه / انتخاب مشتری / اولین» for where a test is built. */
    public function setLocationMode(BotContext $context, string $mode): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! isset(TrialPolicy::LOCATION_MODES[$mode])) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر وجود ندارد.', show_alert: true);

            return;
        }
        TrialPolicy::save($context->tenant, 'locations', $mode);
        $context->bot->answerCallbackQuery(text: 'لوکیشن تست: '.TrialPolicy::LOCATION_MODES[$mode].' ✅');
        $this->locations($context);
    }

    /** @return list<int> */
    private function activePanelIds(BotContext $context): array
    {
        // The owner's arrangement (PanelOrder): the free-test server list is drawn in this order.
        return $this->source($context)->panels()->where('status', 'active')->orderBy('sort_order')->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
