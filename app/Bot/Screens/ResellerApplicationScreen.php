<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\ResellerApplications;
use App\Support\ResellerAutoApproval;
use App\Support\ResellerProgram;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The owner's side of reseller applications: the waiting list, the decided ones, one application's
 * file, and the decision — approve, approve on trial, or turn down with a reason and a way back.
 *
 * ── The file ────────────────────────────────────────────────────────────────────────────────
 *
 * What they answered, who they already are in this shop (purchases, services, wallet, referrer), and
 * the conversation. «⚙️ تنظیم شرایط پیش از تأیید» is the reseller card the owner has always had for a
 * pending row: terms set there are kept by approval (ResellerProgram::markOwnerSet).
 *
 * ── Turning one down ────────────────────────────────────────────────────────────────────────
 *
 * Two questions, each one tap: why (one of the shop's «📋 دلیل‌های رد آماده», one typed for this case,
 * or none), then whether they may try again — any time, after 7 or 30 days, or never. The reason
 * waits in `meta.resreject_wizard` between the two.
 */
class ResellerApplicationScreen extends BotScreen
{
    private const REJECT = 'resreject_wizard';

    /** The cooldowns a refusal offers, in days. 0 = may apply again at once. */
    private const COOLDOWNS = [0, 7, 30];

    // ── the lists ───────────────────────────────────────────────────────────────────────────

    /** «📥 درخواست‌های در انتظار» — oldest first, because that is the order they should be answered in. */
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }

        ResellerApplications::adoptPending((int) $context->tenant->id);
        $query = $this->pendingQuery($context);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $apps = $query->with('botUser')->orderBy('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($apps as $app) {
            $kb->addRow(InlineKeyboardButton::make(
                '⏳ '.Ui::label((string) ($app->botUser?->first_name ?: $app->botUser?->telegram_id), 22).' · '.$this->age($app),
                callback_data: "rapp:{$app->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "rappspg:{$pg}");
        $kb->addRow(
            InlineKeyboardButton::make('📜 بررسی‌شده‌ها', callback_data: 'rappsh:0'),
            InlineKeyboardButton::make('⚙️ فرم و تنظیمات', callback_data: 'rappset'),
        );
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $context->bot->editMessageText(
            text: Ui::screen('📥 درخواست‌های نمایندگی',
                $total === 0
                    ? 'درخواستی در انتظار بررسی نیست.'
                    : Num::persian((string) $total).' درخواست منتظر تصمیم شماست — قدیمی‌ترین بالا.',
                ...($total > 0 ? ['📄 '.Pager::label($total, $page)] : []),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «📜 بررسی‌شده‌ها» — newest decision first. */
    public function history(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }

        $query = ResellerApplication::where('tenant_id', $context->tenant->id)->where('status', '!=', ResellerApplication::PENDING);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $apps = $query->with('botUser')->latest('decided_at')->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($apps as $app) {
            $kb->addRow(InlineKeyboardButton::make(
                mb_substr(ResellerApplications::statusLabel($app), 0, 2).' '.Ui::label((string) ($app->botUser?->first_name ?: $app->botUser?->telegram_id), 22)
                    .' · '.Jalali::date($app->decided_at ?? $app->updated_at),
                callback_data: "rapp:{$app->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "rappsh:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rapps'));

        $context->bot->editMessageText(
            text: Ui::screen('📜 درخواست‌های بررسی‌شده',
                $total === 0 ? 'هنوز درخواستی بررسی نشده است.' : '📄 '.Pager::label($total, $page),
                '',
                '✅ تأیید · 🧪 آزمایشی · ❌ رد · ⛔ رد قطعی · ↩️ پس‌گرفته',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── one application ─────────────────────────────────────────────────────────────────────

    public function show(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app) {
            return;
        }

        $user = $app->botUser;
        $lines = [
            ResellerApplications::whoLine($user),
            Ui::field('📌', 'وضعیت', ResellerApplications::statusLabel($app)),
            Ui::field('🗓', 'ثبت', Jalali::dateTime($app->created_at).' ('.$this->age($app).')'),
        ];
        if (! $app->isPending()) {
            $lines[] = Ui::field('⚖️', 'تصمیم', Jalali::dateTime($app->decided_at).($app->decided_by ? ' · '.$app->decided_by : ''));
            if ($app->reject_reason) {
                $lines[] = Ui::field('📝', 'دلیل', $app->reject_reason);
            }
            if ($app->status === ResellerApplication::REJECTED) {
                $lines[] = Ui::field('🔁', 'درخواست دوباره', match (true) {
                    $app->permanent => 'ممنوع',
                    $app->reapply_after?->isFuture() => 'از '.Jalali::date($app->reapply_after),
                    default => 'آزاد',
                });
            }
        }
        $lines[] = '';
        $lines[] = ResellerApplications::answersText($app);
        if ($user) {
            $lines[] = '';
            $lines[] = '📊 سابقه در فروشگاه:';
            array_push($lines, ...ResellerApplications::profileLines($context->tenant, $user));
        }
        if ($app->isPending() && ($auto = ResellerAutoApproval::cardLines($context->tenant, $app)) !== null) {
            array_push($lines, '', ...$auto);
        }

        $kb = InlineKeyboardMarkup::make();
        if ($app->isPending()) {
            $trial = ResellerProgram::forTenant($context->tenant)['trial_days'];
            $kb->addRow(
                InlineKeyboardButton::make('✅ تأیید', callback_data: "rappok:{$app->id}", style: Ui::CONFIRM),
                InlineKeyboardButton::make('❌ رد', callback_data: "rapprej:{$app->id}", style: Ui::DESTRUCTIVE),
            );
            $kb->addRow(InlineKeyboardButton::make('🧪 تأیید آزمایشی '.Num::persian((string) $trial).' روزه', callback_data: "rapptr:{$app->id}"));
            if ($app->reseller_id && $app->reseller && ! $app->reseller->trashed()) {
                $kb->addRow(InlineKeyboardButton::make('⚙️ تنظیم شرایط پیش از تأیید', callback_data: "adminres:{$app->reseller_id}"));
            }
        }
        $messages = $app->ticket_id ? (int) $app->ticket()->first()?->messages()->forCustomer()->count() : 0;
        if ($app->isPending() || $app->ticket_id) {
            $kb->addRow(InlineKeyboardButton::make('💬 گفتگو با متقاضی'.($messages > 0 ? ' ('.Num::persian((string) $messages).')' : ''), callback_data: "rapptalk:{$app->id}"));
        }
        if ($user) {
            $kb->addRow(InlineKeyboardButton::make('👤 پروندهٔ کاربر', callback_data: "auser:{$user->id}"));
        }
        if ($app->blocksReapply()) {
            $kb->addRow(InlineKeyboardButton::make('🔓 اجازهٔ درخواست دوباره', callback_data: "rapprel:{$app->id}"));
        }
        if (! $app->isPending()) {
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف از سابقه', callback_data: "rappdelask:{$app->id}", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $app->isPending() ? 'rapps' : 'rappsh:0'));

        $context->bot->editMessageText(text: Ui::clip(Ui::screen('🤝 درخواست نمایندگی #'.$app->id, ...$lines), 4000), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** «💬 گفتگو با متقاضی» — the application's ticket, opened on first need. */
    public function talk(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users') || ! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app) {
            return;
        }

        $ticket = ResellerApplications::ticketFor($app);
        app(TicketAdminScreen::class)->view($context, (int) $ticket->id);
    }

    // ── approving ───────────────────────────────────────────────────────────────────────────

    public function approve(BotContext $context, int $id): void
    {
        $this->decideApproval($context, $id, null);
    }

    public function approveTrial(BotContext $context, int $id): void
    {
        $this->decideApproval($context, $id, ResellerProgram::forTenant($context->tenant)['trial_days']);
    }

    private function decideApproval(BotContext $context, int $id, ?int $trialDays): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app) {
            return;
        }

        if ($refusal = ResellerApplications::approve($context->bot, $app, $context->telegramId(), $trialDays)) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: $trialDays !== null ? 'به‌صورت آزمایشی تأیید شد 🧪' : 'تأیید شد ✅');
        $this->show($context, $id);
    }

    // ── turning down ────────────────────────────────────────────────────────────────────────

    /** Step one: why. */
    public function askReason(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $app = $this->pendingOrAlert($context, $id);
        if (! $app) {
            return;
        }

        $reasons = ResellerProgram::forTenant($context->tenant)['reject_reasons'];
        $kb = InlineKeyboardMarkup::make();
        foreach ($reasons as $i => $reason) {
            $kb->addRow(InlineKeyboardButton::make('📋 '.Ui::label($reason, 40), callback_data: "rapprr:{$app->id}:{$i}"));
        }
        // A typed reason is a private-chat step: a channel post has no author to arm it on.
        if (! app(ChannelReplyScreen::class)->inChannelChat($context)) {
            $kb->addRow(InlineKeyboardButton::make('✍️ نوشتن دلیل', callback_data: "rapprt:{$app->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('➖ بدون دلیل', callback_data: "rapprn:{$app->id}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rapp:{$app->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('❌ رد درخواست #'.$app->id,
                ResellerApplications::whoLine($app->botUser),
                '',
                '۱ از ۲ — دلیل رد چیست؟ همین برای متقاضی فرستاده می‌شود.',
                ...($reasons === [] ? ['', '💡 دلیل‌هایی که زیاد تکرار می‌شوند را در «⚙️ فرم و تنظیمات ← 📋 دلیل‌های رد آماده» بگذارید تا اینجا یک‌دکمه‌ای شوند.'] : []),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `rapprr:{id}:{index}` — one of the shop's saved reasons. */
    public function pickReason(BotContext $context, int $id, int $index): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $reason = ResellerProgram::forTenant($context->tenant)['reject_reasons'][$index] ?? null;
        if ($reason === null) {
            $context->bot->answerCallbackQuery(text: 'این دلیل دیگر در فهرست نیست.', show_alert: true);
            $this->askReason($context, $id);

            return;
        }

        $this->holdReason($context, $context->user(), $id, $reason);
        $this->askCooldown($context, $id, edit: true);
    }

    /** `rapprn:{id}` — no reason given. */
    public function noReason(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $this->holdReason($context, $context->user(), $id, null);
        $this->askCooldown($context, $id, edit: true);
    }

    /** `rapprt:{id}` — a reason typed for this one. */
    public function askTypedReason(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if (! $this->pendingOrAlert($context, $id)) {
            return;
        }

        $this->ask($context, $context->user(), "rapprtxt:{$id}",
            '✍️ دلیل رد را بنویسید — همین متن برای متقاضی فرستاده می‌شود:', edit: true);
    }

    /** TextRouter `rapprtxt` (KEYED_INT). */
    public function saveReason(BotContext $context, BotUser $admin, int $id, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'users')) {
            return;
        }
        $reason = Ui::clean($text);
        if ($reason === '') {
            $this->reask($context, $admin, "rapprtxt:{$id}", '❌ دلیل خالی است. دوباره بنویسید:');

            return;
        }

        $this->wizard->disarm($admin);
        $this->holdReason($context, $admin->fresh() ?? $admin, $id, mb_substr($reason, 0, 500));
        $this->askCooldown($context, $id, edit: false);
    }

    /** Step two: may they try again, and when. */
    private function askCooldown(BotContext $context, int $id, bool $edit): void
    {
        $app = $this->find($context, $id, alert: $edit);
        if (! $app) {
            return;
        }

        $reason = $this->heldReason($context->user()->fresh() ?? $context->user(), $id);
        $kb = InlineKeyboardMarkup::make();
        foreach (self::COOLDOWNS as $days) {
            $kb->addRow(InlineKeyboardButton::make(
                $days === 0 ? '🔓 هر وقت خواست دوباره درخواست بدهد' : '⏳ درخواست دوباره بعد از '.Num::persian((string) $days).' روز',
                callback_data: "rapprd:{$app->id}:{$days}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('⛔ رد قطعی — دیگر نتواند درخواست بدهد', callback_data: "rapprp:{$app->id}", style: Ui::DESTRUCTIVE));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rapprej:{$app->id}"));

        $text = Ui::screen('❌ رد درخواست #'.$app->id,
            ResellerApplications::whoLine($app->botUser),
            Ui::field('📝', 'دلیل', $reason === false ? '—' : ($reason ?? 'بدون دلیل')),
            '',
            '۲ از ۲ — بعد از این، متقاضی می‌تواند دوباره درخواست بدهد؟',
        );
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        }
    }

    /** `rapprd:{id}:{days}` and `rapprp:{id}` — the refusal itself. */
    public function reject(BotContext $context, int $id, ?int $days, bool $permanent = false): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $app = $this->pendingOrAlert($context, $id);
        if (! $app) {
            return;
        }
        if ($days !== null && ! in_array($days, self::COOLDOWNS, true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. دوباره «❌ رد» را بزنید.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $reason = $this->heldReason($admin, $id);
        if ($reason === false) {
            $context->bot->answerCallbackQuery(text: 'دلیل رد پیدا نشد؛ دوباره انتخاب کنید.', show_alert: true);
            $this->askReason($context, $id);

            return;
        }

        if ($refusal = ResellerApplications::reject($context->bot, $app, $context->telegramId(), $reason, $permanent ? null : $days, $permanent)) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $meta = $admin->meta ?? [];
        unset($meta[self::REJECT]);
        $admin->update(['meta' => $meta]);

        $context->bot->answerCallbackQuery(text: 'رد شد ❌');
        $this->show($context, $id);
    }

    private function holdReason(BotContext $context, BotUser $admin, int $id, ?string $reason): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::REJECT => ['app' => $id, 'reason' => $reason]])]);
    }

    /** The reason held for THIS application; false when none was chosen (or it was for another). */
    private function heldReason(BotUser $admin, int $id): string|false|null
    {
        $held = $admin->meta[self::REJECT] ?? null;
        if (! is_array($held) || (int) ($held['app'] ?? 0) !== $id || ! array_key_exists('reason', $held)) {
            return false;
        }

        return is_string($held['reason']) && $held['reason'] !== '' ? $held['reason'] : null;
    }

    // ── after the decision ──────────────────────────────────────────────────────────────────

    public function release(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app) {
            return;
        }

        ResellerApplications::release($app);
        $context->bot->answerCallbackQuery(text: 'از این به بعد می‌تواند دوباره درخواست بدهد 🔓');
        $this->show($context, $id);
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app) {
            return;
        }
        if ($app->isPending()) {
            $context->bot->answerCallbackQuery(text: 'درخواست در انتظار را اول تأیید یا رد کنید.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف از سابقه',
                'پروندهٔ درخواست #'.$app->id.' ('.ResellerApplications::statusLabel($app).') از سابقه پاک شود؟',
                '',
                'گفتگوی آن در تیکت‌ها می‌ماند.'.($app->blocksReapply() ? ' این کار محدودیت درخواست دوبارهٔ او را هم برمی‌دارد.' : ''),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف شود', callback_data: "rappdelok:{$app->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rapp:{$app->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $app = $this->find($context, $id);
        if (! $app || $app->isPending()) {
            if ($app) {
                $context->bot->answerCallbackQuery(text: 'درخواست در انتظار را اول تأیید یا رد کنید.', show_alert: true);
            }

            return;
        }

        $app->delete();
        $context->bot->answerCallbackQuery(text: 'از سابقه حذف شد 🗑');
        $this->history($context);
    }

    // ── the old alert's buttons ─────────────────────────────────────────────────────────────

    /**
     * «❌ رد» on an alert sent before applications had a file (`rreject:{reseller}`): the same two
     * questions, on a file made for it now.
     */
    public function rejectReseller(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $reseller = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        $app = $reseller ? ResellerApplications::forPendingReseller($reseller) : null;
        if (! $app) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر یا قبلاً بررسی شده.', show_alert: true);

            return;
        }

        $this->askReason($context, (int) $app->id);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /** Pending applications whose row still stands — one deleted from the reseller list is not waiting. */
    private function pendingQuery(BotContext $context)
    {
        return ResellerApplication::where('tenant_id', $context->tenant->id)
            ->where('status', ResellerApplication::PENDING)
            ->whereHas('reseller', fn ($r) => $r->whereNull('deleted_at')->where('status', 'pending'));
    }

    /** How many applications are waiting — for the badges on the reseller screens. */
    public static function pendingCount(int $tenantId): int
    {
        ResellerApplications::adoptPending($tenantId);

        return ResellerApplication::where('tenant_id', $tenantId)
            ->where('status', ResellerApplication::PENDING)
            ->whereHas('reseller', fn ($r) => $r->whereNull('deleted_at')->where('status', 'pending'))
            ->count();
    }

    private function find(BotContext $context, int $id, bool $alert = true): ?ResellerApplication
    {
        $app = ResellerApplication::where('tenant_id', $context->tenant->id)->with('botUser')->find($id);
        if (! $app && $alert && $context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $app;
    }

    private function pendingOrAlert(BotContext $context, int $id): ?ResellerApplication
    {
        $app = $this->find($context, $id);
        if ($app && ! $app->isPending()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);
            $this->show($context, $id);

            return null;
        }

        return $app;
    }

    private function age(ResellerApplication $app): string
    {
        $hours = (int) floor(($app->created_at ?? now())->diffInHours(now(), true));

        return $hours < 1 ? 'همین الان' : ($hours < 48
            ? Num::persian((string) $hours).' ساعت پیش'
            : Num::persian((string) intdiv($hours, 24)).' روز پیش');
    }
}
