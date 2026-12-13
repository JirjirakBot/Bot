<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\Guards;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\AdminPanelScope;
use App\Support\Exemptions;
use App\Support\Num;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Who else may run this shop, and how much of it each of them may touch.
 *
 * Scopes: catalog, panels, finance, users, marketing, settings. A support agent gets `users` and
 * cannot reach the panel credentials; a marketer gets `marketing` and cannot move money.
 *
 * ── Full admin only, and it cannot orphan itself ────────────────────────────────────────────
 *
 * These screens are behind requireFullAdmin rather than a scope, because a scoped admin who could
 * edit scopes would simply grant themselves the rest — the permission to change permissions is the
 * only one that has to be unscoped.
 *
 * wouldOrphanAdminManagement() refuses the last change that would leave nobody able to manage
 * admins. Without it, an owner removing their own settings scope locks the entire team out of the
 * screen that could put it back, and the only repair is a database edit.
 *
 * ── The owner's own id is locked ────────────────────────────────────────────────────────────
 *
 * «At least one admin must remain» was never enough on its own: add one more id, remove your own,
 * and the shop has an admin — just not one anybody holds, if that id was mistyped or belongs to an
 * account that never starts the bot. Nothing in here can tell those apart from a real colleague, and
 * the mistake is unrecoverable from inside the bot by construction.
 *
 * So for a shop whose owner account is recorded (`owner_admin_id`), that account cannot be removed
 * here — the same rule the installer's own ids live under.
 */
class AdminTeamScreen extends BotScreen
{
    private const OWNER_LOCKED = '🔒 این حساب، حساب صاحب ربات است و از داخل ربات حذف نمی‌شود. برای عوض کردن مدیر، از پنل مدیریت وب استفاده کنید.';

    public function index(BotContext $context): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $admins = $context->tenant->branding['admin_ids'] ?? [];
        $owner = $this->lockedOwnerId($context->tenant);
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('➕ افزودن ادمین', callback_data: 'admadd'));
        foreach ($admins as $id) {
            $scopes = $this->guards->scopesFor($context->tenant, (int) $id);
            $badge = count($scopes) === count(Guards::SCOPES)
                ? 'دسترسی کامل'
                : Num::persian((string) count($scopes)).' از '.Num::persian((string) count(Guards::SCOPES)).' بخش';
            $isOwner = $owner !== null && (int) $id === $owner;
            $row = [InlineKeyboardButton::make(($isOwner ? '🔒 ' : '🔑 ')."{$id} · {$badge}", callback_data: "admscopes:{$id}")];
            // No 🗑 for the owner: the tap would be refused anyway, and a button that always says no
            // reads as a bug rather than as a rule.
            if (! $isOwner) {
                $row[] = InlineKeyboardButton::make('🗑', callback_data: "admdelask:{$id}");
            }
            $kb->addRow(...$row);
        }
        // The audit trail of what the team took for free (see ExemptionScreen).
        $kb->addRow(InlineKeyboardButton::make('🆓 خریدهای معاف', callback_data: 'exmlog:0'));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));
        $context->bot->editMessageText(
            text: "🛡 ادمین‌ها و دسترسی‌ها\n━━━━━━━━━━━━━━\n"
                ."روی هر ادمین بزنید تا انتخاب کنید به کدام بخش‌ها دسترسی داشته باشد.\n\n"
                .'💡 ادمین تازه‌افزوده دسترسی کامل دارد؛ برای کسی که مثلاً فقط پشتیبانی می‌کند، بخش‌های دیگر را خاموش کنید.'
                .($owner !== null
                    ? "\n\n🔒 حساب صاحب ربات حذف نمی‌شود؛ اگر لازم است عوض شود، از ربات فروشنده (بخش «سرویس‌های من» ← «مدیر ربات») انجامش دهید."
                    : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** The per-admin scope list: one toggle per section, plus a shortcut back to full access. */
    public function scopes(BotContext $context, string $rawId): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);
            $this->index($context);

            return;
        }

        $held = $this->guards->scopesFor($context->tenant, $id);
        $kb = InlineKeyboardMarkup::make();
        foreach (Guards::SCOPES as $scope => $label) {
            $on = in_array($scope, $held, true);
            $kb->addRow(InlineKeyboardButton::make(
                ($on ? '🟢 ' : '🔴 ').$label,
                callback_data: "admscope:{$id}:{$scope}",
            ));
        }

        $isSelf = $id === (int) $context->bot->userId();
        if (count($held) !== count(Guards::SCOPES)) {
            $kb->addRow(InlineKeyboardButton::make('🔑 دسترسی کامل', callback_data: "admscopeall:{$id}"));
            // Which panels' sales they may see. Only for a limited admin: a full one can edit the
            // admins, their own entry included, so a limit on them would be decoration.
            $allowed = AdminPanelScope::panelsFor($context->tenant, $id);
            $shopPanels = AdminPanelScope::shopPanels($context->tenant)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $kb->addRow(InlineKeyboardButton::make(
                '🖥 پنل‌های قابل مشاهده: '.($allowed === null
                    ? 'همه'
                    : Num::persian((string) count(array_intersect($allowed, $shopPanels))).' از '.Num::persian((string) count($shopPanels))),
                callback_data: "admpnl:{$id}",
            ));
        }
        // «معافیت» sits beside the scopes because it is the same kind of decision about the same
        // person: what they may do, and here what they may take without paying. Not in a reseller's
        // own bot — there the parent shop decides, on the reseller.
        if ($context->tenant->type !== 'reseller') {
            $exempt = count(Exemptions::forAdmin($context->tenant, $id));
            $kb->addRow(InlineKeyboardButton::make(
                '🆓 معافیت از پرداخت ('.Num::persian((string) $exempt).' از '.Num::persian((string) count(Exemptions::KINDS)).')',
                callback_data: "admexm:{$id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:admins'));

        $note = $isSelf
            ? "\n\n⚠️ این حساب خودتان است. اگر «تنظیمات ربات» یا بخش‌های دیگر را خاموش کنید، خودتان هم دسترسی‌شان را از دست می‌دهید."
            : '';

        $context->bot->editMessageText(
            text: "🔑 دسترسی‌های ادمین {$id}\n━━━━━━━━━━━━━━\n"
                ."روی هر بخش بزنید تا روشن یا خاموش شود.\n"
                ."🟢 دسترسی دارد · 🔴 ندارد\n\n"
                .'📌 «مدیریت ادمین‌ها» همیشه فقط برای ادمین‌های دارای دسترسی کامل است.'.$note,
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Toggle one section for one admin. */
    public function toggleScope(BotContext $context, string $rawId, string $scope): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! isset(Guards::SCOPES[$scope]) || ! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(
                text: 'این شخص دیگر ادمین نیست، یا این بخش وجود ندارد. لیست ادمین‌ها را دوباره باز کنید.',
                show_alert: true,
            );

            return;
        }

        $held = $this->guards->scopesFor($context->tenant, $id);
        $held = in_array($scope, $held, true)
            ? array_values(array_diff($held, [$scope]))
            : array_values(array_unique([...$held, $scope]));

        // Someone has to be able to hand access back. If this were allowed to empty the last
        // unrestricted admin's scopes, the «ادمین‌ها» screen would lock everyone out of itself and the
        // only way back would be a database edit.
        if ($this->wouldOrphanAdminManagement($context->tenant, $id, $held)) {
            $context->bot->answerCallbackQuery(
                text: 'حداقل یک ادمین باید دسترسی کامل داشته باشد، وگرنه هیچ‌کس نمی‌تواند دسترسی‌ها را تغییر دهد.',
                show_alert: true,
            );

            return;
        }

        // Keyed assignment, never array_merge(): a Telegram id is a numeric string, PHP turns it into
        // an integer key, and array_merge RENUMBERS integer keys — the scopes landed under `0`, the
        // screen read the admin back as unrestricted, and every tap said «خاموش شد» while nothing
        // changed.
        $branding = $context->tenant->branding ?? [];
        $scopes = (array) ($branding['admin_scopes'] ?? []);
        $scopes[(string) $id] = $held;
        $branding['admin_scopes'] = $scopes;
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();

        AuditLog::record($context->tenant->id, 'admins.scopes', (int) $context->bot->userId(), $context->tenant, ['admin' => $id, 'scopes' => $held]);

        $context->bot->answerCallbackQuery(text: Guards::SCOPES[$scope].($in = in_array($scope, $held, true) ? ' روشن شد ✅' : ' خاموش شد 🔴'));
        $this->scopes($context, $rawId);
    }

    /** Restore an admin to unrestricted access by removing their scope entry entirely. */
    public function grantAll(BotContext $context, string $rawId): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);

            return;
        }

        $branding = $context->tenant->branding ?? [];
        unset($branding['admin_scopes'][(string) $id]);
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();

        AuditLog::record($context->tenant->id, 'admins.scopes', (int) $context->bot->userId(), $context->tenant, ['admin' => $id, 'scopes' => 'all']);

        $context->bot->answerCallbackQuery(text: 'دسترسی کامل داده شد ✅');
        $this->scopes($context, $rawId);
    }

    /**
     * «🖥 پنل‌های قابل مشاهده»: which panels' sales this admin sees in the stats and the sale notices.
     *
     * The owner's words: «من دلم نمیخواد ادمینم بدونه از فلان پنل چقدر فروش دارم، ولی میخوام آمار هم
     * بتونه ببینه». See AdminPanelScope for what the limit covers and what it does not; the screen says
     * both, because an owner who hides a panel here and then sees the admin approve its receipts in
     * the finance section would otherwise think the limit broken.
     */
    public function panels(BotContext $context, string $rawId): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);
            $this->index($context);

            return;
        }
        if ($this->guards->isFullAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(
                text: 'ادمینی که دسترسی کامل دارد همهٔ پنل‌ها را می‌بیند. اول یکی از بخش‌هایش را خاموش کنید.',
                show_alert: true,
            );

            return;
        }

        $allowed = AdminPanelScope::panelsFor($context->tenant, $id);
        $panels = AdminPanelScope::shopPanels($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $panel) {
            $on = $allowed === null || in_array((int) $panel->id, $allowed, true);
            $kb->addRow(InlineKeyboardButton::make(
                ($on ? '🟢 ' : '🔴 ').(string) $panel->name,
                callback_data: "admpnlt:{$id}:{$panel->id}",
            ));
        }
        if ($allowed !== null) {
            $kb->addRow(InlineKeyboardButton::make('👁 همهٔ پنل‌ها', callback_data: "admpnla:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 دسترسی‌ها', callback_data: "admscopes:{$id}"));

        $context->bot->editMessageText(
            text: "🖥 پنل‌های قابل مشاهدهٔ ادمین {$id}\n━━━━━━━━━━━━━━\n"
                ."روی هر پنل بزنید تا روشن یا خاموش شود.\n"
                ."🟢 فروشش را می‌بیند · 🔴 نمی‌بیند\n\n"
                ."این ادمین آمار فروش و نوتیف خرید و تمدید را فقط برای پنل‌های روشن می‌بیند. پنلی که بعداً اضافه کنید تا خودتان روشنش نکنید برایش خاموش است. فروشی که به هیچ پنلی وصل نیست (مثل مخزن آماده) را هم نمی‌بیند.\n\n"
                ."📌 تا وقتی پنلی برای یک ادمین خاموش است، نوتیف فروش آن پنل و گزارش شبانهٔ کل فروشگاه به کانال نمی‌رود و فقط به ادمین‌های مجاز خصوصی فرستاده می‌شود. آمار کل فروشگاه در پنل وب هم برایش بسته است و مینی‌اپ فقط آمار پنل‌های روشن را نشانش می‌دهد.\n"
                .'📌 اگر بخش «مالی» یا «کاربران» را به او داده‌اید، رسیدها، پروندهٔ مشتری و لیست سرویس‌ها را هنوز برای همهٔ پنل‌ها می‌بیند.'
                .($panels->isEmpty() ? "\n\nهنوز پنلی ثبت نشده است." : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Show or hide one panel for one admin. The first «off» turns «every panel» into a list. */
    public function togglePanel(BotContext $context, string $rawId, string $rawPanel): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        $panelId = (int) $rawPanel;
        $shopPanels = AdminPanelScope::shopPanels($context->tenant)->pluck('id')->map(fn ($v) => (int) $v)->all();
        // Replayable callback data: the admin may be gone, or promoted to full access, and the panel
        // may be deleted or another shop's.
        if (! $this->guards->isAdmin($context->tenant, $id) || $this->guards->isFullAdmin($context->tenant, $id)
            || ! in_array($panelId, $shopPanels, true)) {
            $context->bot->answerCallbackQuery(
                text: 'این ادمین یا این پنل دیگر قابل تنظیم نیست. صفحهٔ دسترسی‌ها را دوباره باز کنید.',
                show_alert: true,
            );

            return;
        }

        $allowed = AdminPanelScope::panelsFor($context->tenant, $id) ?? $shopPanels;
        $on = ! in_array($panelId, $allowed, true);
        $allowed = $on
            ? array_values(array_unique([...$allowed, $panelId]))
            : array_values(array_diff($allowed, [$panelId]));

        AdminPanelScope::set($context->tenant, $id, $allowed);
        AuditLog::record($context->tenant->id, 'admins.panels', (int) $context->bot->userId(), $context->tenant, ['admin' => $id, 'panels' => $allowed]);

        $context->bot->answerCallbackQuery(text: $on ? 'پنل برای این ادمین روشن شد ✅' : 'پنل برای این ادمین خاموش شد 🔴');
        $this->panels($context, $rawId);
    }

    /** Back to every panel, the panels added later included. */
    public function allPanels(BotContext $context, string $rawId): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);

            return;
        }

        AdminPanelScope::set($context->tenant, $id, null);
        AuditLog::record($context->tenant->id, 'admins.panels', (int) $context->bot->userId(), $context->tenant, ['admin' => $id, 'panels' => 'all']);

        $context->bot->answerCallbackQuery(text: 'همهٔ پنل‌ها برای این ادمین باز شد ✅');
        $this->panels($context, $rawId);
    }

    /**
     * Would applying these scopes leave nobody able to manage admins?
     *
     * Admin management needs an unrestricted admin. If narrowing this person removes the last one,
     * the section locks itself and the scopes it granted can never be changed again from the bot.
     *
     * Would this change leave nobody able to manage admins?
     *
     * Takes a Tenant rather than a BotContext because it is a pure predicate over the shop's admin
     * table — no bot, no message, nothing to draw. That is also what makes it testable without
     * standing up an update, which matters for a rule whose failure mode is «the only repair is a
     * database edit».
     */
    public function wouldOrphanAdminManagement(Tenant $tenant, int $changingId, array $newScopes): bool
    {
        $full = count($newScopes) === count(Guards::SCOPES);
        if ($full) {
            return false;
        }

        foreach ($tenant->branding['admin_ids'] ?? [] as $other) {
            if ((int) $other === $changingId) {
                continue;
            }
            if ($this->guards->isFullAdmin($tenant, (int) $other)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The account this shop was set up for, when one is recorded.
     *
     * Null for shops created without one. Nothing is inferred from the list itself: guessing wrong here would either
     * pin the wrong person in place or leave the lockout open, and «the first entry» stops being the
     * owner the moment the list is edited.
     */
    public function lockedOwnerId(Tenant $tenant): ?int
    {
        $id = (int) ($tenant->branding['owner_admin_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    public function isLockedOwner(Tenant $tenant, int $telegramId): bool
    {
        return $this->lockedOwnerId($tenant) === $telegramId;
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, 'addadmin');
        $context->bot->editMessageText(text: 'آیدی عددی تلگرام ادمین جدید را بفرستید:', reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function save(BotContext $context, BotUser $admin, string $id): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (! ctype_digit($id)) {
            $this->wizard->arm($admin, 'addadmin');
            $context->bot->sendMessage(
                text: "❌ این یک شناسهٔ عددی نیست.\nشناسهٔ عددی تلگرام فرد را بفرستید (مثال: 123456789) — نه نام کاربری:",
                reply_markup: $this->cancelRow(false),
            );

            return;
        }
        $branding = $context->tenant->branding ?? [];
        $admins = array_map('intval', $branding['admin_ids'] ?? []);
        if (! in_array((int) $id, $admins, true)) {
            $admins[] = (int) $id;
        }
        $branding['admin_ids'] = array_values($admins);
        $context->tenant->update(['branding' => $branding]);
        $context->bot->sendMessage(text: "✅ ادمین {$id} اضافه شد.", reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:admins')));
    }

    /**
     * Confirm before removing an admin.
     *
     * This sits one tap from the scopes button in the same list row, and taking someone's access away
     * by mis-tap is not something they find out about gracefully. It also never had a confirmation:
     * the guard that catches unconfirmed 🗑 buttons reads single-quoted labels, and this one was
     * written with double quotes for the interpolated id, so it was invisible to the guard.
     */
    public function confirmRemove(BotContext $context, string $id): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        if ($this->isLockedOwner($context->tenant, (int) $id)) {
            $context->bot->answerCallbackQuery(text: self::OWNER_LOCKED, show_alert: true);

            return;
        }
        if (count($context->tenant->branding['admin_ids'] ?? []) <= 1) {
            $context->bot->answerCallbackQuery(text: 'حداقل یک ادمین باید باقی بماند.', show_alert: true);

            return;
        }

        $self = (int) $id === (int) $context->bot->userId()
            ? "\n\n⚠️ این حساب خودتان است؛ با حذف آن، دسترسی ادمین خود را از دست می‌دهید."
            : '';

        $context->bot->editMessageText(
            text: "⚠️ حذف ادمین {$id}\n\nاین شخص دیگر به مدیریت ربات دسترسی نخواهد داشت. مطمئنید؟{$self}",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "admdel:{$id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:admins')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function remove(BotContext $context, string $id): void
    {
        if (! $this->requireFullAdmin($context)) {
            return;
        }
        // Checked again here, not only on the confirmation screen: callback data is replayable, and
        // this is the tap that actually writes.
        if ($this->isLockedOwner($context->tenant, (int) $id)) {
            $context->bot->answerCallbackQuery(text: self::OWNER_LOCKED, show_alert: true);

            return;
        }
        $branding = $context->tenant->branding ?? [];
        $admins = $branding['admin_ids'] ?? [];
        if (count($admins) <= 1) {
            $context->bot->answerCallbackQuery(text: 'حداقل یک ادمین باید باقی بماند.', show_alert: true);

            return;
        }
        $branding['admin_ids'] = array_values(array_filter($admins, fn ($a) => (string) $a !== (string) $id));
        // Drop their scope entry too, so re-adding them later starts from full access rather than
        // silently restoring limits set months ago for a different job.
        unset($branding['admin_scopes'][(string) $id]);
        // …and their exemptions, for the same reason: someone re-added later is a new decision.
        unset($branding['admin_exemptions'][(string) $id]);
        // …and the panels they were limited to (AdminPanelScope), likewise.
        unset($branding[AdminPanelScope::KEY][(string) $id]);
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }
}
