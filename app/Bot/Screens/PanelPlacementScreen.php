<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use App\Support\InboundMode;
use App\Support\Num;
use App\Support\ServiceTargets;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The two placements a SELLER decides for a whole panel — «📌 لوکیشن ثابت» and «👤 مثل کاربر الگو».
 *
 * Both reached from «📡 لوکیشن سرویس» (PanelScreen::inboundModes), and both answer one report: a shop
 * with five PasarGuard groups and twenty plans could only move «where services are built» by
 * re-ticking every plan, one at a time. See InboundMode::FIXED and ::TEMPLATE.
 *
 * Neither mode is stored until it has something to stand on — a pick, a template that the panel
 * answered for — so the panel never shows a mode that would build every service on the fallback.
 */
class PanelPlacementScreen extends BotScreen
{
    private const PER_PAGE = 20;

    // ── 📌 لوکیشن ثابت ──────────────────────────────────────────────────

    /** The panel's locations, the picks ticked, and the switch that makes them the panel's mode. */
    public function pinned(BotContext $context, int $panelId, int $page = 1): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }

        $all = Location::where('panel_id', $panel->id)
            ->where(fn ($q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', ServiceTargets::GONE))
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'sale_enabled']);
        $lastPage = max(1, (int) ceil($all->count() / self::PER_PAGE));
        $page = max(1, min($page, $lastPage));
        $picked = InboundMode::fixedIds($panel);
        $active = InboundMode::of($panel) === InboundMode::FIXED;

        $kb = InlineKeyboardMarkup::make();
        foreach ($all->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE) as $loc) {
            $kb->addRow(InlineKeyboardButton::make(
                (in_array((int) $loc->id, $picked, true) ? '✅ ' : '⬜️ ').Ui::label((string) $loc->name, 40)
                    .($loc->sale_enabled ? '' : ' 🔴'),
                callback_data: "panelpint:{$panel->id}:{$loc->id}:{$page}",
            ));
        }
        if ($lastPage > 1) {
            $nav = [];
            if ($page > 1) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: sprintf('panelpinp:%d:%d', $panel->id, $page - 1));
            }
            $nav[] = InlineKeyboardButton::make("{$page}/{$lastPage}", callback_data: "panelpinp:{$panel->id}:{$page}");
            if ($page < $lastPage) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: sprintf('panelpinp:%d:%d', $panel->id, $page + 1));
            }
            $kb->addRow(...$nav);
        }
        $names = InboundMode::fixedNames($panel);
        if (! $active && $names !== []) {
            $kb->addRow(InlineKeyboardButton::make('✅ فعال شود: همهٔ سرویس‌ها روی همین‌ها', callback_data: "panelpinon:{$panel->id}", style: Ui::PRIMARY));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "panelallib:{$panel->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                '📌 لوکیشن ثابت — پنل «'.Ui::label((string) $panel->name, 24).'»',
                'لوکیشن‌هایی که هر سرویس این پنل روی آن‌ها ساخته شود را تیک بزنید — از هر پلنی. '
                    .'هر لوکیشن یک کانفیگ.',
                'تیک پلن‌ها روی این پنل فقط یعنی «این پلن از این پنل فروخته شود»؛ لازم نیست تک‌تک عوضشان کنید.',
                '',
                $all->isEmpty()
                    ? '⚠️ این پنل هنوز لوکیشنی ندارد؛ ابتدا از «🧩 لوکیشن‌های سرور» همگام‌سازی کنید.'
                    : ($names === [] ? '⬜️ هنوز چیزی انتخاب نشده.' : '✅ انتخاب‌شده: '.implode('، ', $names)),
                $active
                    ? '🟢 این حالتِ فعلی پنل است؛ هر تغییری از سرویس بعدی اعمال می‌شود. سرویس‌های فروخته‌شده جابه‌جا نمی‌شوند.'
                    : '⚪️ هنوز فعال نیست؛ پس از انتخاب، «✅ فعال شود» را بزنید.',
                ...($all->contains(fn ($l) => ! $l->sale_enabled)
                    ? ['🔴 = فروشِ آن لوکیشن خاموش است؛ اگر انتخابش کنید، باز هم روی آن ساخته می‌شود.']
                    : []),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Tick or untick one location. While the mode is live, the last pick cannot be removed. */
    public function togglePin(BotContext $context, int $panelId, int $locId, int $page = 1): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }
        $loc = Location::where('panel_id', $panel->id)->find($locId);
        if (! $loc) {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $picked = InboundMode::fixedIds($panel);
        if (in_array($locId, $picked, true)) {
            $stillLive = InboundMode::fixedLocations($panel)->pluck('id')->map(fn ($id) => (int) $id)
                ->reject(fn (int $id) => $id === $locId);
            if (InboundMode::of($panel) === InboundMode::FIXED && $stillLive->isEmpty()) {
                $context->bot->answerCallbackQuery(
                    text: 'این آخرین لوکیشن انتخاب‌شده است و حالت «📌 لوکیشن ثابت» فعال است. اول لوکیشن دیگری را تیک بزنید، یا حالت پنل را عوض کنید.',
                    show_alert: true,
                );

                return;
            }
            InboundMode::setFixed($panel, array_values(array_diff($picked, [$locId])));
            $context->bot->answerCallbackQuery(text: 'برداشته شد.');
        } else {
            InboundMode::setFixed($panel, [...$picked, $locId]);
            $context->bot->answerCallbackQuery(text: 'انتخاب شد ✅');
        }

        $this->pinned($context, $panel->id, $page);
    }

    /** Make the picks the panel's mode. */
    public function pinOn(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }
        if (! InboundMode::save($panel, InboundMode::FIXED)) {
            $context->bot->answerCallbackQuery(text: 'اول دست‌کم یک لوکیشن را تیک بزنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'فعال شد ✅ سرویس‌های بعدی روی '.implode('، ', InboundMode::fixedNames($panel)).' ساخته می‌شوند.', show_alert: true);
        $this->pinned($context, $panel->id);
    }

    // ── 👤 مثل کاربر الگو ───────────────────────────────────────────────

    /** The template user, where the panel says it is right now, and what can be done with it. */
    public function template(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }

        $context->bot->editMessageText(text: $this->templateText($panel), reply_markup: $this->templateKeyboard($panel));
        $context->bot->answerCallbackQuery();
    }

    /** Ask for the template's username. */
    public function askTemplate(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }

        $this->ask(
            $context,
            $context->user(),
            "paneltplname:{$panel->id}",
            "👤 نام کاربریِ کاربر الگو را دقیقاً همان‌طور که در پنل «{$panel->name}» هست بفرستید.\n\n"
                .'این کاربر را خودتان در پنل بسازید و روی لوکیشن‌هایی (گروه/اینباند) بگذارید که سرویس‌های '
                .'جدید باید داشته باشند. ربات فقط لوکیشن‌هایش را می‌خواند؛ حجم و زمان هر سرویس از پلن خودش می‌آید.',
            edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The typed username: asked of the panel before it is stored, so a typo is caught here rather
     * than on the next customer's purchase.
     */
    public function saveTemplate(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find((int) $payload);
        if (! $panel) {
            $context->bot->sendMessage(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:panels'));

            return;
        }

        $username = ltrim(trim($value), '@');
        if ($username === '' || mb_strlen($username) > 64 || preg_match('/\s/u', $username) === 1) {
            $this->reask($context, $admin, "paneltplname:{$panel->id}", 'نام کاربری باید یک کلمه و حداکثر ۶۴ نویسه باشد. دوباره بفرستید:');

            return;
        }

        try {
            $refs = (array) (app(PanelAdapterFactory::class)->make($panel)->getAccount($username)->locationRefs ?? []);
        } catch (Throwable $e) {
            report($e);
            $this->reask($context, $admin, "paneltplname:{$panel->id}", "پنل کاربری به نام «{$username}» برنگرداند. نام را دقیقاً از پنل کپی کنید و دوباره بفرستید:");

            return;
        }
        if ($refs === []) {
            $this->reask($context, $admin, "paneltplname:{$panel->id}", "کاربر «{$username}» روی پنل هست، ولی روی هیچ لوکیشنی (گروه/اینباند) نیست. اول در پنل لوکیشن‌هایش را بدهید، یا کاربر دیگری بفرستید:");

            return;
        }

        InboundMode::setTemplate($panel, $username);
        $context->bot->sendMessage(text: $this->templateText($panel, $refs), reply_markup: $this->templateKeyboard($panel));
    }

    /** Make the template the panel's mode. */
    public function templateOn(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }
        if (! InboundMode::save($panel, InboundMode::TEMPLATE)) {
            $context->bot->answerCallbackQuery(text: 'اول کاربر الگو را تعیین کنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'فعال شد ✅ سرویس‌های بعدی مثل «'.InboundMode::template($panel).'» ساخته می‌شوند.', show_alert: true);
        $this->template($context, $panel->id);
    }

    /** Removing the template: asked first, because it also ends the mode if the mode is this one. */
    public function confirmTemplateClear(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }

        $live = InboundMode::of($panel) === InboundMode::TEMPLATE;
        $context->bot->editMessageText(
            text: Ui::screen(
                '🗑 حذف کاربر الگو',
                'کاربر الگوی «'.(InboundMode::template($panel) ?? '—').'» از تنظیمات ربات حذف شود؟ خودِ کاربر در پنل دست نمی‌خورد.',
                ...($live ? ['', '⚠️ این حالتِ فعلی پنل است؛ با حذفش، پنل به «'.InboundMode::label(InboundMode::ONE).'» برمی‌گردد.'] : []),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف شود', callback_data: "paneltplclear:{$panel->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "paneltpl:{$panel->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function clearTemplate(BotContext $context, int $panelId): void
    {
        if (! ($panel = $this->panel($context, $panelId))) {
            return;
        }

        InboundMode::setTemplate($panel, null);
        $context->bot->answerCallbackQuery(text: 'کاربر الگو حذف شد.');
        $this->template($context, $panel->id);
    }

    // ── shared ──────────────────────────────────────────────────────────

    /**
     * @param  list<string>|null  $refs  the template's locations when the caller just read them
     */
    private function templateText(Panel $panel, ?array $refs = null): string
    {
        $username = InboundMode::template($panel);
        $active = InboundMode::of($panel) === InboundMode::TEMPLATE;

        if ($username === null) {
            return Ui::screen(
                '👤 کاربر الگو — پنل «'.Ui::label((string) $panel->name, 24).'»',
                InboundMode::help(InboundMode::TEMPLATE),
                '',
                '⬜️ هنوز کاربر الگویی تعیین نشده.',
            );
        }

        if ($refs === null) {
            try {
                $refs = (array) (app(PanelAdapterFactory::class)->make($panel)->getAccount($username)->locationRefs ?? []);
            } catch (Throwable $e) {
                report($e);
                $refs = null;
            }
        }

        $where = match (true) {
            $refs === null => '⚠️ پنل الان این کاربر را برنگرداند (حذف یا تغییرنام شده، یا پنل در دسترس نیست). '
                .'تا درست نشود، هر سرویس روی لوکیشنِ خودِ سفارش ساخته می‌شود.',
            $refs === [] => '⚠️ این کاربر الان روی هیچ لوکیشنی نیست؛ سرویس‌ها روی لوکیشنِ خودِ سفارش ساخته می‌شوند.',
            default => '📡 لوکیشن‌هایش همین الان: '.implode('، ', $this->namesFor($panel, $refs)),
        };

        return Ui::screen(
            '👤 کاربر الگو — پنل «'.Ui::label((string) $panel->name, 24).'»',
            InboundMode::help(InboundMode::TEMPLATE),
            '',
            '👤 کاربر الگو: «'.$username.'»',
            $where,
            $active
                ? '🟢 این حالتِ فعلی پنل است؛ سرویس‌های فروخته‌شده جابه‌جا نمی‌شوند.'
                : '⚪️ هنوز فعال نیست؛ «✅ فعال شود» را بزنید.',
        );
    }

    private function templateKeyboard(Panel $panel): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        $set = InboundMode::template($panel) !== null;
        if ($set && InboundMode::of($panel) !== InboundMode::TEMPLATE) {
            $kb->addRow(InlineKeyboardButton::make('✅ فعال شود: سرویس‌ها مثل همین کاربر', callback_data: "paneltplon:{$panel->id}", style: Ui::PRIMARY));
        }
        $kb->addRow(InlineKeyboardButton::make($set ? '✏️ تغییر کاربر الگو' : '➕ تعیین کاربر الگو', callback_data: "paneltplset:{$panel->id}"));
        if ($set) {
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف کاربر الگو', callback_data: "paneltplclearask:{$panel->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "panelallib:{$panel->id}"));

        return $kb;
    }

    /**
     * The template's refs as this shop names them — a ref the bot has no Location for (a group made
     * in the panel since the last sync) is shown as the panel's own id.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    private function namesFor(Panel $panel, array $refs): array
    {
        $names = Location::where('panel_id', $panel->id)->pluck('name', 'external_ref')
            ->mapWithKeys(fn ($name, $ref) => [trim((string) $ref) => (string) $name])->all();

        return array_map(fn ($ref) => $names[trim((string) $ref)] ?? '#'.Num::persian((string) $ref), $refs);
    }

    /** This shop's panel, for an admin with the panels scope, on a panel that can fan out at all. */
    private function panel(BotContext $context, int $panelId): ?Panel
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return null;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return null;
        }
        if (! $panel->supportsAllNodes()) {
            $context->bot->answerCallbackQuery(text: 'این پنل ساخت یک کاربر روی چند لوکیشن را پشتیبانی نمی‌کند.', show_alert: true);

            return null;
        }

        return $panel;
    }
}
