<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\Concerns\TenantScope;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Services\ExemptCheckout;
use App\Support\CustomServiceName;
use App\Support\Exemptions;
use App\Support\Jalali;
use App\Support\JsonFlag;
use App\Support\Num;
use App\Support\OrderPromise;
use App\Support\Pager;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🆓 معافیت» — the per-person panel, the free checkout it unlocks, and the list that audits it.
 *
 * ── A draft, then 💾 ──────────────────────────────────────────────────────────────────────────
 *
 * Five toggles that each moved money the instant they were tapped would make a mis-tap a permission
 * change. So a tap edits a DRAFT kept on the editing admin (`meta.exempt_draft`, naming whose panel
 * it belongs to), the screen says when the draft differs from what is saved, and only «💾 ذخیره
 * تغییرات» writes. Opening the panel always starts the draft from what is saved, which is what makes
 * «leave without saving» a discard: there is nothing to clean up, the next visit simply starts over.
 *
 * ── Who may edit ────────────────────────────────────────────────────────────────────────────
 *
 * An admin's exemptions: a FULL admin only — the guard scope editing already lives behind, for the
 * same reason. A scoped admin who could edit exemptions could exempt themselves, which is paying
 * themselves out of the shop. A reseller's: the parent shop's owner side with the `users` scope,
 * the scope everything else on a reseller's page asks. A reseller's own bot never edits either — its
 * exemptions are the parent's decision (see Support\Exemptions).
 */
class ExemptionScreen extends BotScreen
{
    private const DRAFT = 'exempt_draft';

    // ── the checkout ────────────────────────────────────────────────────

    /** «✅ دریافت رایگان (معاف)» on an invoice. */
    public function claim(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->find($orderId);

        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر است.', show_alert: true);

            return;
        }

        $result = app(ExemptCheckout::class)->settle($context->tenant, $user, $order);
        if (is_string($result)) {
            $context->bot->answerCallbackQuery(text: $result, show_alert: true);

            return;
        }

        // A card receipt the customer was about to upload belongs to an invoice that no longer exists.
        $pending = (int) ($user->fresh()?->meta['awaiting_payment'] ?? 0);
        if ($pending > 0 && Payment::whereKey($pending)->where('order_id', $result->id)->exists()) {
            $fresh = $user->fresh();
            $fresh?->update(['meta' => array_merge($fresh->meta ?? [], ['awaiting_payment' => null])]);
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '✅ دریافت رایگان ثبت شد',
                Ui::field('🆓', 'قیمت', Ui::toman((int) ($result->meta['exempt']['list_price'] ?? 0)).' — به‌دلیل معافیت، چیزی پرداخت نشد'),
                Ui::field('🏷', 'کد پیگیری', (string) $result->tracking_number),
                '',
                OrderPromise::afterPayment($result),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📦 سرویس‌های من', callback_data: 'menu:services', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main')),
        );
        $context->bot->answerCallbackQuery();
    }

    // ── admins ──────────────────────────────────────────────────────────

    public function adminPanel(BotContext $context, string $rawId): void
    {
        if (! $this->mayEditAdmins($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);

            return;
        }

        $this->startDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id));
        $this->drawAdmin($context, $id);
    }

    public function adminToggle(BotContext $context, string $rawId, string $kind): void
    {
        if (! $this->mayEditAdmins($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! isset(Exemptions::KINDS[$kind]) || ! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست، یا این گزینه وجود ندارد.', show_alert: true);

            return;
        }

        $this->toggleDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id), $kind);
        $this->drawAdmin($context, $id);
    }

    public function adminSave(BotContext $context, string $rawId): void
    {
        if (! $this->mayEditAdmins($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);

            return;
        }

        $flags = $this->draftFor($context, "a:{$id}");
        if (! $this->worthSaving($context, $flags, Exemptions::forAdmin($context->tenant, $id))) {
            $this->startDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id));
            $this->drawAdmin($context, $id);

            return;
        }
        Exemptions::saveAdmin($context->tenant, $id, $flags);
        $this->clearDraft($context);
        AuditLog::record($context->tenant->id, 'admins.exemptions', $context->telegramId(), $context->tenant, ['admin' => $id, 'exemptions' => Exemptions::normalise($flags)]);

        $context->bot->answerCallbackQuery(text: 'تغییرات ذخیره شد ✅');
        $this->startDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id));
        $this->drawAdmin($context, $id);
    }

    /** «↩️ پیش‌فرض» — forget the saved entry, so the admin is exempt from everything again. */
    public function adminReset(BotContext $context, string $rawId): void
    {
        if (! $this->mayEditAdmins($context)) {
            return;
        }
        $id = (int) $rawId;
        if (! $this->guards->isAdmin($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این شخص دیگر ادمین نیست.', show_alert: true);

            return;
        }

        // Already on the default (a doubled tap, or the button on an older copy): nothing to forget,
        // and no second audit row for a change that did not happen.
        if (! Exemptions::adminCustomised($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'همین حالا روی حالت پیش‌فرض است.');
            $this->startDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id));
            $this->drawAdmin($context, $id);

            return;
        }
        Exemptions::resetAdmin($context->tenant, $id);
        AuditLog::record($context->tenant->id, 'admins.exemptions', $context->telegramId(), $context->tenant, ['admin' => $id, 'exemptions' => 'default']);

        $context->bot->answerCallbackQuery(text: 'به حالت پیش‌فرض برگشت ✅');
        $this->startDraft($context, "a:{$id}", Exemptions::forAdmin($context->tenant, $id));
        $this->drawAdmin($context, $id);
    }

    private function drawAdmin(BotContext $context, int $id): void
    {
        $saved = Exemptions::forAdmin($context->tenant, $id);
        $draft = $this->draftFor($context, "a:{$id}") ?? $saved;

        $kb = $this->toggles($draft, fn (string $kind) => "admexmt:{$id}:{$kind}");
        $kb->addRow(InlineKeyboardButton::make('💾 ذخیره تغییرات', callback_data: "admexms:{$id}", style: Ui::CONFIRM));
        if (Exemptions::adminCustomised($context->tenant, $id)) {
            $kb->addRow(InlineKeyboardButton::make('↩️ بازگشت به پیش‌فرض (معاف از همه)', callback_data: "admexmd:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "admscopes:{$id}"));

        $lines = [
            'این معافیت‌ها فقط برای خریدهای خودِ این ادمین در همین ربات است؛ خرید مشتری‌ها تغییری نمی‌کند.',
            'در صفحهٔ پرداخت یک گزینهٔ «✅ دریافت رایگان (معاف)» کنار روش‌های پرداخت می‌بیند.',
            '',
            '✅ معاف · ❌ باید پرداخت کند',
        ];
        if (! Exemptions::adminCustomised($context->tenant, $id)) {
            $lines[] = '📌 حالت پیش‌فرض: ادمین‌ها از همه‌چیز معاف‌اند.';
        }
        if ($id === $context->telegramId()) {
            $lines[] = '👤 این حساب خودتان است.';
        }
        $this->unsavedHint($lines, $draft, $saved);

        $context->bot->editMessageText(text: Ui::screen("🆓 معافیت‌های ادمین {$id}", ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The same guard scope editing stands behind — and never in a reseller's own bot, whose
     * exemptions the parent shop sets on the reseller.
     */
    private function mayEditAdmins(BotContext $context): bool
    {
        if (! $this->requireFullAdmin($context)) {
            return false;
        }
        if ($context->tenant->type === 'reseller') {
            $context->bot->answerCallbackQuery(
                text: 'در ربات نمایندگی، معافیت را فروشندهٔ اصلی روی نمایندگی شما تعیین می‌کند.',
                show_alert: true,
            );

            return false;
        }

        return true;
    }

    // ── resellers ───────────────────────────────────────────────────────

    public function resellerPanel(BotContext $context, int $resellerId): void
    {
        if (! ($reseller = $this->reseller($context, $resellerId))) {
            return;
        }

        $this->startDraft($context, "r:{$reseller->id}", Exemptions::forReseller($reseller));
        $this->drawReseller($context, $reseller);
    }

    public function resellerToggle(BotContext $context, int $resellerId, string $kind): void
    {
        if (! ($reseller = $this->reseller($context, $resellerId))) {
            return;
        }
        if (! isset(Exemptions::KINDS[$kind])) {
            $context->bot->answerCallbackQuery(text: 'این گزینه وجود ندارد.', show_alert: true);

            return;
        }

        $this->toggleDraft($context, "r:{$reseller->id}", Exemptions::forReseller($reseller), $kind);
        $this->drawReseller($context, $reseller);
    }

    public function resellerSave(BotContext $context, int $resellerId): void
    {
        if (! ($reseller = $this->reseller($context, $resellerId))) {
            return;
        }

        $flags = $this->draftFor($context, "r:{$reseller->id}");
        if (! $this->worthSaving($context, $flags, Exemptions::forReseller($reseller))) {
            $this->startDraft($context, "r:{$reseller->id}", Exemptions::forReseller($reseller));
            $this->drawReseller($context, $reseller);

            return;
        }
        Exemptions::saveReseller($reseller, $flags);
        $this->clearDraft($context);
        AuditLog::record($context->tenant->id, 'reseller.exemptions', $context->telegramId(), $reseller, ['exemptions' => Exemptions::normalise($flags)]);

        $context->bot->answerCallbackQuery(text: 'تغییرات ذخیره شد ✅');
        $reseller->refresh();
        $this->startDraft($context, "r:{$reseller->id}", Exemptions::forReseller($reseller));
        $this->drawReseller($context, $reseller);
    }

    private function drawReseller(BotContext $context, Reseller $reseller): void
    {
        $saved = Exemptions::forReseller($reseller);
        $draft = $this->draftFor($context, "r:{$reseller->id}") ?? $saved;

        $kb = $this->toggles($draft, fn (string $kind) => "resexmt:{$reseller->id}:{$kind}");
        $kb->addRow(InlineKeyboardButton::make('💾 ذخیره تغییرات', callback_data: "resexms:{$reseller->id}", style: Ui::CONFIRM));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$reseller->id}"));

        $name = trim((string) ($reseller->botUser?->first_name ?? '')) ?: (string) ($reseller->botUser?->telegram_id ?? '#'.$reseller->id);
        $lines = [
            'برای خریدهای خودِ این نماینده — در همین ربات و در ربات نمایندگی خودش. با معافیت، از اعتبار نمایندگی چیزی کم نمی‌شود.',
            'خرید مشتری‌های نماینده مثل همیشه حساب می‌شود.',
            '',
            '✅ معاف · ❌ باید پرداخت کند',
            '📌 پیش‌فرض نماینده‌ها: بدون معافیت.',
        ];
        $this->unsavedHint($lines, $draft, $saved);

        $context->bot->editMessageText(text: Ui::screen('🆓 معافیت‌های نماینده «'.Ui::label($name, 30).'»', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    private function reseller(BotContext $context, int $resellerId): ?Reseller
    {
        if (! $this->requireOwner($context, 'users')) {
            return null;
        }
        $reseller = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($resellerId);
        if (! $reseller) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $reseller;
    }

    // ── the audit list ──────────────────────────────────────────────────

    /** «🆓 خریدهای معاف» — every order settled by an exemption, newest first. */
    public function log(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        // The shop and its resellers' bots: a reseller's free stock is drawn in their own bot, and
        // that is precisely the draw the parent shop needs to see.
        $tenantIds = array_merge([$context->tenant->id], $context->tenant->resellerBots()->pluck('id')->all());
        $query = JsonFlag::isTrue(Order::acrossTenants()->whereIn('tenant_id', $tenantIds), 'meta->exempt_free');

        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        // The customer loaded WITHOUT the tenant scope: a reseller's row belongs to the sub-bot, and
        // inside the parent's webhook a scoped eager load drops its buyer — the row read «کاربر (—)».
        $orders = (clone $query)->with([
            'botUser' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            'plan',
        ])->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $sum = 0;
        foreach ((clone $query)->get(['id', 'meta']) as $row) {
            $sum += (int) ($row->meta['exempt']['list_price'] ?? 0);
        }

        $lines = [
            Ui::field('🧾', 'تعداد', Num::persian((string) $total)),
            Ui::field('💰', 'جمع قیمت فهرست', Ui::toman($sum)),
            '📌 این سفارش‌ها در فروش و درآمد حساب نمی‌شوند.',
            '',
        ];
        if ($orders->isEmpty()) {
            $lines[] = 'هنوز خرید معافی ثبت نشده است.';
        }
        foreach ($orders as $order) {
            $exempt = $order->meta['exempt'] ?? [];
            $who = trim((string) ($order->botUser?->first_name ?? '')) ?: 'کاربر';
            $what = $order->plan?->name
                ?? (($order->meta['custom'] ?? false) ? CustomServiceName::of($context->tenant) : Exemptions::kindLabel((string) ($exempt['kind'] ?? '')));
            $lines[] = '• '.Exemptions::roleLabel((string) ($exempt['role'] ?? ''))
                .' '.Ui::label($who, 20).' ('.($order->botUser?->telegram_id ?? '—').')';
            $lines[] = '   '.Exemptions::kindLabel((string) ($exempt['kind'] ?? '')).' · '.Ui::label((string) $what, 30)
                .' · '.Ui::toman((int) ($exempt['list_price'] ?? 0))
                .' · '.Jalali::date($order->created_at)
                .' · '.$order->tracking_number;
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $pg) => "exmlog:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:admins'));

        $context->bot->editMessageText(
            text: Ui::screen('🆓 خریدهای معاف', ...[...$lines, '', '📄 '.Pager::label($total, $page)]),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── the draft ───────────────────────────────────────────────────────

    /** @param list<string> $flags */
    private function startDraft(BotContext $context, string $target, array $flags): void
    {
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::DRAFT => ['target' => $target, 'flags' => Exemptions::normalise($flags)]])]);
    }

    /** @param list<string> $saved */
    private function toggleDraft(BotContext $context, string $target, array $saved, string $kind): void
    {
        $flags = $this->draftFor($context, $target) ?? $saved;
        $flags = in_array($kind, $flags, true)
            ? array_values(array_diff($flags, [$kind]))
            : [...$flags, $kind];
        $this->startDraft($context, $target, $flags);
    }

    /** @return list<string>|null the draft for this panel, or null when the draft is someone else's */
    private function draftFor(BotContext $context, string $target): ?array
    {
        $draft = $context->user()->fresh()?->meta[self::DRAFT] ?? null;

        return is_array($draft) && ($draft['target'] ?? null) === $target
            ? Exemptions::normalise($draft['flags'] ?? [])
            : null;
    }

    private function clearDraft(BotContext $context): void
    {
        $user = $context->user()->fresh() ?? $context->user();
        $meta = $user->meta ?? [];
        unset($meta[self::DRAFT]);
        $user->update(['meta' => $meta]);
    }

    /**
     * Is there anything for 💾 to write? Says why not when there is not — and the caller redraws.
     *
     * No draft for THIS panel means the 💾 came from an older copy of it: the editing admin has
     * opened another person's panel since, which started a draft of its own. Saving what is stored
     * and answering «ذخیره شد ✅» told them the ❌ they could still see had been kept. A draft equal to
     * what is saved writes nothing either — an unchanged 💾 used to turn an admin on the default
     * into a «customised» one (and audit a change nobody made).
     *
     * @param  list<string>|null  $draft
     * @param  list<string>  $saved
     */
    private function worthSaving(BotContext $context, ?array $draft, array $saved): bool
    {
        if ($draft === null) {
            $context->bot->answerCallbackQuery(
                text: 'این صفحه قدیمی بود و تغییراتش دیگر نگه داشته نشده است؛ چیزی ذخیره نشد. صفحه به‌روز شد.',
                show_alert: true,
            );

            return false;
        }
        if (Exemptions::normalise($draft) === Exemptions::normalise($saved)) {
            $context->bot->answerCallbackQuery(text: 'تغییری برای ذخیره نبود.');

            return false;
        }

        return true;
    }

    /** @param list<string> $flags */
    private function toggles(array $flags, callable $callback): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (Exemptions::KINDS as $kind => $label) {
            $kb->addRow(InlineKeyboardButton::make(
                (in_array($kind, $flags, true) ? '✅ ' : '❌ ').$label,
                callback_data: $callback($kind),
            ));
        }

        return $kb;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $draft
     * @param  list<string>  $saved
     */
    private function unsavedHint(array &$lines, array $draft, array $saved): void
    {
        if (Exemptions::normalise($draft) !== Exemptions::normalise($saved)) {
            $lines[] = '';
            $lines[] = '✏️ تغییرات ذخیره‌نشده دارید — تا «💾 ذخیره تغییرات» را نزنید اعمال نمی‌شوند و با خروج از این صفحه از بین می‌روند.';
        }
    }
}
