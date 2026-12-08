<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Services\GiftedService;
use App\Support\AdminNav;
use App\Support\CustomerNotice;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PlanLabel;
use App\Support\ServiceTargets;
use App\Support\Ui;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🎈 هدیهٔ سرویس» — the owner GIVES one customer a whole VPN service, free of charge.
 *
 * Not to be confused with «🎊 افزایش گروهی حجم و زمان» (BulkGiftScreen), which tops up services a
 * customer already has. This builds a NEW service: a zero-Toman, already-paid `new` order that names
 * its node (GiftedService), handed to ProvisionAccountJob like every other giveaway, so it is built,
 * delivered, retried and alerted by the ordinary machinery.
 *
 * ── The wizard ──────────────────────────────────────────────────────────────────────────────
 *
 * مشتری (آیدی یا نام کاربری) ← پلن ← لوکیشن (اگر بیش از یکی بود) ← حجم ← مدت ← پیام ← تأیید.
 * Volume and duration default to the plan's own — one tap — and can each be overridden; the message
 * is optional. Every step has ❌ لغو. The answers live in `user.meta['sgift_wizard']` (the ids are
 * all re-read and re-checked at the end, because a keyboard is a string on somebody's phone).
 *
 * ── The list ────────────────────────────────────────────────────────────────────────────────
 *
 * Every gift is an order with `meta.admin_gift`; the list reads those, newest first, with a badge
 * that says whether the customer actually has the service. «🗑 لغو هدیه» takes a gift back: it deletes
 * the service from the panel (or, if it was never built, stops the build) and tells the customer.
 */
class ServiceGiftAdminScreen extends BotScreen
{
    private const SCOPE = 'marketing';

    private const PER_PAGE = 8;

    /** The longest personal line the owner may attach — it rides inside the delivery message. */
    private const NOTE_MAX = 300;

    /** The biggest volume / the longest duration one gift may carry — a typo ceiling, not a policy. */
    private const GB_MAX = 5000;

    private const DAYS_MAX = 3650;

    // ── the list ─────────────────────────────────────────────────────────

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        // Opening the list abandons a wizard half-walked from here.
        $this->forget($context->user());

        $query = $this->gifts($context)->with(['botUser', 'plan', 'account'])->latest('id');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total, self::PER_PAGE);
        $gifts = $query->offset(Pager::offset($page, self::PER_PAGE))->limit(self::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ هدیهٔ سرویس جدید', callback_data: 'sgnew', style: Ui::PRIMARY));
        foreach ($gifts as $order) {
            $kb->addRow(InlineKeyboardButton::make($this->rowLabel($order), callback_data: "sgift:{$order->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "sgifts:{$p}", self::PER_PAGE);
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: $total === 0
                ? Ui::screen('🎈 هدیهٔ سرویس',
                    'یک سرویس کامل را رایگان به یک مشتری هدیه بدهید؛ ساخته و برایش فرستاده می‌شود.',
                    '',
                    'هنوز هدیه‌ای نداده‌اید. با «➕ هدیهٔ سرویس جدید» شروع کنید.',
                    '',
                    'ℹ️ برای اضافه‌کردن حجم یا زمان به سرویس‌هایی که مشتری از قبل دارد، «🎊 افزایش گروهی حجم و زمان» را بزنید.',
                )
                : Ui::screen('🎈 هدیهٔ سرویس',
                    Ui::field('🎁', 'هدیه‌های داده‌شده', Pager::label($total, $page, self::PER_PAGE)),
                    '',
                    'برای دیدن جزئیات یا لغو یک هدیه، روی آن بزنید.',
                ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One scannable line: how it stands, whose it is, what plan. */
    private function rowLabel(Order $order): string
    {
        return $this->badge($order)['icon'].' '
            .Ui::label($this->personLabel($order->botUser), 16).' · '
            .Ui::label((string) ($order->plan?->name ?? 'سرویس'), 22);
    }

    /** @return array{icon: string, text: string} */
    private function badge(Order $order): array
    {
        return match (true) {
            (bool) ($order->meta['gift_voided'] ?? false) => ['icon' => '❌', 'text' => 'لغوشده'],
            $order->status === 'failed' => ['icon' => '⚠️', 'text' => 'ساخت ناموفق'],
            $order->status === 'active' && $order->account === null => ['icon' => '⚪️', 'text' => 'سرویس حذف شده'],
            $order->status === 'active' => ['icon' => '🟢', 'text' => 'تحویل‌شده'],
            default => ['icon' => '🟡', 'text' => 'در حال ساخت'],
        };
    }

    private function personLabel(?BotUser $user): string
    {
        if (! $user) {
            return '—';
        }
        $name = trim((string) ($user->first_name ?? ''));

        return $name !== '' ? $name : ($user->username ? '@'.$user->username : (string) $user->telegram_id);
    }

    /** The gifts of this shop — orders carrying the owner's own marker. */
    private function gifts(BotContext $context)
    {
        return Order::where('tenant_id', $context->tenant->id)->where('meta->admin_gift', true);
    }

    // ── one gift ─────────────────────────────────────────────────────────

    public function detail(BotContext $context, int $orderId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $order = $this->gifts($context)->with(['botUser', 'plan', 'account'])->find($orderId);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'این هدیه پیدا نشد.', show_alert: true);

            return;
        }

        $badge = $this->badge($order);
        $meta = $order->meta ?? [];
        $location = ! empty($meta['location_id']) ? Location::with('panel')->find((int) $meta['location_id']) : null;
        $customer = $order->botUser;
        $account = $order->account;

        $lines = [
            Ui::field('🎁', 'وضعیت', $badge['icon'].' '.$badge['text']),
            Ui::field('👤', 'مشتری', $this->personLabel($customer).($customer ? ' ('.$customer->telegram_id.')' : '')),
            Ui::field('📦', 'پلن', Ui::label((string) ($order->plan?->name ?? '—'))),
            Ui::field('📍', 'لوکیشن', $location ? trim(($location->flag ?? '').' '.$location->name).($location->panel ? ' · 🖥 '.Ui::label((string) $location->panel->name, 24) : '') : '—'),
            Ui::field('📊', 'حجم', isset($meta['gift_gb']) ? PlanLabel::volume((float) $meta['gift_gb']).' (هدیه)' : PlanLabel::volume($order->plan?->data_limit_gb).' (مثل پلن)'),
            Ui::field('📅', 'مدت', isset($meta['gift_days']) ? Num::persian((string) $meta['gift_days']).' روز (هدیه)' : ($order->plan?->durationLabel() ?? '—').' (مثل پلن)'),
        ];
        if (! empty($meta['gift_note'])) {
            $lines[] = Ui::field('💬', 'پیام', Ui::label((string) $meta['gift_note'], 200));
        }
        $lines[] = Ui::field('🗓', 'تاریخ', Jalali::dateTime($order->created_at));
        $lines[] = Ui::field('🏷', 'کد پیگیری', (string) ($order->tracking_number ?? '#'.$order->id));

        $kb = InlineKeyboardMarkup::make();
        if ($account) {
            $kb->addRow(InlineKeyboardButton::make('📦 کارت سرویس', callback_data: "asvc:{$account->id}"));
        }
        if ($order->status === 'failed' && ! ($meta['gift_voided'] ?? false)) {
            $kb->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد ساخت', callback_data: "provretry:{$order->id}"));
        }
        if ($customer) {
            $kb->addRow(InlineKeyboardButton::make('👤 پروندهٔ مشتری', callback_data: "auser:{$customer->id}"));
        }
        // A gift already taken back has nothing left to void.
        if (! ($meta['gift_voided'] ?? false)) {
            $kb->addRow(InlineKeyboardButton::make('🗑 لغو هدیه', callback_data: "sgiftvoidask:{$order->id}", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 فهرست هدیه‌ها', callback_data: 'admin:servicegifts'));

        $context->bot->editMessageText(text: Ui::screen("🎈 هدیهٔ سرویس #{$order->id}", ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function confirmVoid(BotContext $context, int $orderId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $order = $this->gifts($context)->with(['botUser', 'account'])->find($orderId);
        if (! $order || ($order->meta['gift_voided'] ?? false)) {
            $context->bot->answerCallbackQuery(text: 'این هدیه قابل لغو نیست.', show_alert: true);

            return;
        }

        $has = $order->account !== null;
        $context->bot->editMessageText(
            text: Ui::screen("🗑 لغو هدیهٔ #{$order->id}",
                $has
                    ? 'سرویس هدیه از پنل پاک می‌شود و مشتری دیگر به آن دسترسی ندارد.'
                    : 'این هدیه هنوز ساخته نشده؛ ساخت آن متوقف می‌شود.',
                'به مشتری ('.$this->personLabel($order->botUser).') هم خبر داده می‌شود.',
                'برگشت ندارد.',
                '',
                'مطمئن هستید؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، لغو کن', callback_data: "sgiftvoid:{$order->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 انصراف', callback_data: "sgift:{$order->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Take the gift back. The order is stamped FIRST (under a row lock) so a build that is still
     * queued sees `refunded` and stands down, and a second tap finds nothing left to do; only then
     * is the service removed from the panel.
     */
    public function void(BotContext $context, int $orderId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $order = $this->gifts($context)->with('botUser')->find($orderId);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'این هدیه پیدا نشد.', show_alert: true);

            return;
        }

        $claimed = DB::transaction(function () use ($order): bool {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || ($locked->meta['gift_voided'] ?? false)) {
                return false;
            }
            $locked->update([
                'status' => 'refunded',
                'meta' => array_merge($locked->meta ?? [], ['gift_voided' => true, 'gift_voided_at' => now()->toIso8601String()]),
            ]);

            return true;
        });
        if (! $claimed) {
            $context->bot->answerCallbackQuery(text: 'این هدیه پیش‌تر لغو شده است.', show_alert: true);
            $this->detail($context, $orderId);

            return;
        }

        $account = Account::where('order_id', $order->id)->first();
        $name = $account?->displayName();
        $panelOk = null;
        if ($account) {
            try {
                $panelOk = ($account->panel && $account->builtByBot()) ? $account->deleteOnPanel() : null;
            } catch (Throwable $e) {
                report($e);
                $panelOk = false;
            }
            $account->delete();
        }

        AuditLog::record($context->tenant->id, 'service.gift_voided', (int) $context->bot->userId(), $order, [
            'account' => $name, 'panel_deleted' => $panelOk,
        ]);

        CustomerNotice::tell(
            $context->bot,
            $order->botUser,
            $account
                ? "🗑 سرویس هدیهٔ «{$name}» توسط فروشگاه لغو شد.\nاگر فکر می‌کنید اشتباهی رخ داده، از «پشتیبانی» به ما بگویید."
                : "ℹ️ هدیه‌ای که برایتان در نظر گرفته شده بود لغو شد.\nاگر پرسشی دارید، از «پشتیبانی» به ما بگویید.",
        );

        $context->bot->answerCallbackQuery(
            text: $panelOk === false ? 'هدیه لغو شد؛ پنل حذف را تأیید نکرد.' : 'هدیه لغو شد ✅',
            show_alert: $panelOk === false,
        );
        $this->detail($context, $orderId);
    }

    // ── the wizard ───────────────────────────────────────────────────────

    /** Step 1 — who. */
    public function start(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $this->begin($admin, []);
        $this->wizard->arm($admin, 'sgwho');

        $context->bot->editMessageText(
            text: Ui::screen('🎈 هدیهٔ سرویس · مشتری',
                'آیدی عددی یا نام کاربری (username) مشتری را بفرستید:',
                '',
                'مثال: 123456789 یا @username',
                'مشتری باید حداقل یک‌بار ربات را استارت کرده باشد.'),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    /** From a customer's own admin card: the customer is already known, so go straight to the plan. */
    public function startFor(BotContext $context, int $userId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $customer = BotUser::where('tenant_id', $context->tenant->id)->find($userId);
        if (! $customer) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد.', show_alert: true);

            return;
        }
        if ($why = $this->unreachable($customer)) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        $admin = $context->user();
        $this->begin($admin, ['sg_customer' => $customer->id]);
        $this->plans($context, 0);
    }

    /** TextRouter `sgwho` — the typed id or username. Exact matches only: this person is about to be given a service. */
    public function saveWho(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $needle = trim(ltrim(trim(Num::normalize($text)), '@'));

        $reask = function (string $why) use ($context, $admin): void {
            $this->wizard->arm($admin, 'sgwho');
            $context->bot->sendMessage(
                text: "❌ {$why}\nآیدی عددی یا نام کاربری را دوباره بفرستید:",
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
            );
        };

        if ($needle === '') {
            $reask('چیزی وارد نشد.');

            return;
        }
        $found = BotUser::where('tenant_id', $context->tenant->id)
            ->where(fn ($q) => $q->where('telegram_id', ctype_digit($needle) ? $needle : 0)
                ->orWhereRaw('LOWER(username) = ?', [mb_strtolower($needle)]))
            ->get();

        if ($found->isEmpty()) {
            $reask('کاربری با این آیدی یا نام کاربری در این فروشگاه پیدا نشد. کاربر باید حداقل یک‌بار ربات را استارت کرده باشد.');

            return;
        }
        if ($found->count() > 1) {
            $reask('چند کاربر با این نام کاربری پیدا شد. آیدی عددی را بفرستید.');

            return;
        }
        if ($why = $this->unreachable($found->first())) {
            $reask($why);

            return;
        }

        $this->put($admin, ['sg_customer' => $found->first()->id]);
        $this->wizard->disarm($admin->fresh());
        $this->plans($context, 0, send: true);
    }

    /** A customer the bot cannot deliver to is no use as a recipient. */
    private function unreachable(BotUser $user): ?string
    {
        if (! ((int) $user->telegram_id > 0)) {
            return 'این کاربر آیدی تلگرام ندارد و سرویس به او تحویل داده نمی‌شود.';
        }
        if ($user->is_banned) {
            return 'این کاربر مسدود است؛ اول مسدودی‌اش را بردارید.';
        }

        return null;
    }

    /** Step 2 — which plan. */
    public function plans(BotContext $context, int $page = 0, bool $send = false): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $customer = $this->customer($context, $admin);
        if (! $customer) {
            $this->broken($context);

            return;
        }

        // Back here from a typed step: nothing may still be listening for that step's answer.
        $this->wizard->disarm($admin->fresh() ?? $admin);

        $rows = $this->giftable($context, $customer);
        if ($rows->isEmpty()) {
            $context->bot->editMessageText(
                text: Ui::screen('🎈 هدیهٔ سرویس',
                    'پلنی برای هدیه‌دادن آماده نیست.',
                    '',
                    'پلن باید فعال و غیر «دستی» باشد و حداقل یک لوکیشن روی پنل فعال داشته باشد.'),
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('📦 پلن‌ها', callback_data: 'admin:plans'))
                    ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $total = $rows->count();
        $page = Pager::clamp($page, $total, self::PER_PAGE);
        $kb = InlineKeyboardMarkup::make();
        foreach ($rows->values()->slice(Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as $row) {
            $kb->addRow(InlineKeyboardButton::make($this->planRow($row['plan']), callback_data: "sgplan:{$row['plan']->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "sgplans:{$p}", self::PER_PAGE);
        // Not `cancel`: this card is drawn right after a TYPED answer too, and a `cancel` button on a new
        // message makes the client open the keyboard (PromptReply) for a question that is a button pick.
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'admin:servicegifts'));

        $text = Ui::screen('🎈 هدیهٔ سرویس · پلن',
            Ui::field('👤', 'مشتری', $this->personLabel($customer).' ('.$customer->telegram_id.')'),
            Ui::field('📦', 'پلن‌ها', Pager::label($total, $page, self::PER_PAGE)),
            '',
            'پلنی را که می‌خواهید هدیه بدهید انتخاب کنید. حجم و مدتش را در مرحلهٔ بعد می‌توانید عوض کنید.');

        // After a typed answer there is no callback message to edit.
        if ($send) {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);

            return;
        }
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Step 3 — which node, unless the plan has just one. */
    public function pickPlan(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $customer = $this->customer($context, $admin);
        $plan = $context->tenant->plans()->where('is_active', true)->where('is_manual', false)->find($planId);
        if (! $customer || ! $plan) {
            $context->bot->answerCallbackQuery(text: 'پلن پیدا نشد؛ ممکن است حذف یا غیرفعال شده باشد.', show_alert: true);

            return;
        }

        $locations = $this->locationsOf($plan, $context, $customer);
        if ($locations->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'این پلن لوکیشن آماده‌ای ندارد.', show_alert: true);

            return;
        }

        $this->put($admin, ['sg_plan' => $plan->id, 'sg_location' => null, 'sg_gb' => null, 'sg_days' => null, 'sg_note' => null]);

        if ($locations->count() === 1) {
            $this->put($admin, ['sg_location' => $locations->first()->id]);
            $this->askVolume($context, edit: true);

            return;
        }

        $labels = Ui::locationLabels($locations);
        $kb = InlineKeyboardMarkup::make();
        foreach ($locations as $l) {
            $label = $labels[$l->id].($l->panel?->name ? ' — 🖥 '.Ui::label((string) $l->panel->name, 22) : '');
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "sgloc:{$l->id}"));
        }
        $kb->addRow(
            InlineKeyboardButton::make('🔙 مرحلهٔ قبل', callback_data: 'sgplans:0'),
            InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
        );

        $context->bot->editMessageText(
            text: Ui::screen('🎈 هدیهٔ سرویس · لوکیشن',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                '',
                'سرویس روی کدام لوکیشن ساخته شود؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickLocation(BotContext $context, int $locationId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $w = $this->wizardOf($admin);
        $customer = $this->customer($context, $admin);
        $plan = ! empty($w['sg_plan']) ? $context->tenant->plans()->find((int) $w['sg_plan']) : null;
        // Looked up THROUGH the plan, never from the callback alone: the pair is unforgeable that way.
        $location = ($plan && $customer) ? $this->locationsOf($plan, $context, $customer)->firstWhere('id', $locationId) : null;
        if (! $location) {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن دیگر برای پلن معتبر نیست.', show_alert: true);
            $this->plans($context, 0);

            return;
        }

        $this->put($admin, ['sg_location' => $location->id]);
        $this->askVolume($context, edit: true);
    }

    /** Step 4 — volume. */
    private function askVolume(BotContext $context, bool $edit = false, ?string $why = null): void
    {
        $admin = $context->user();
        $plan = $this->planOf($context, $admin);
        if (! $plan) {
            $this->broken($context);

            return;
        }
        $this->wizard->arm($admin, 'sgvol');

        $this->draw($context, $edit,
            ($why ? "{$why}\n\n" : '').Ui::screen('🎈 هدیهٔ سرویس · حجم',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                '',
                'حجم سرویس چند گیگابایت باشد؟ یک عدد بفرستید، یا همان حجم پلن ('.PlanLabel::volume($plan->data_limit_gb).') را نگه دارید.'),
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ همان حجم پلن ('.PlanLabel::volume($plan->data_limit_gb).')', callback_data: 'sgkeepvol'))
                ->addRow(
                    InlineKeyboardButton::make('🔙 مرحلهٔ قبل', callback_data: 'sgplans:0'),
                    InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
                ),
        );
    }

    public function keepVolume(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->put($context->user(), ['sg_gb' => null]);
        $this->askDays($context, edit: true);
    }

    /** TextRouter `sgvol`. */
    public function saveVolume(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $raw = str_replace(['٫', ','], '.', Num::normalize($text));
        if (! preg_match('/^\s*(\d+(?:\.\d+)?)\s*$/', $raw, $m) || (float) $m[1] <= 0 || (float) $m[1] > self::GB_MAX) {
            $this->askVolume($context, why: '❌ عدد معتبر نیست. حجم را به گیگابایت بفرستید (بین ۰٫۱ تا '.Num::persian((string) self::GB_MAX).').');

            return;
        }
        $this->put($admin, ['sg_gb' => round((float) $m[1], 3)]);
        $this->askDays($context);
    }

    /** Step 5 — duration. */
    private function askDays(BotContext $context, bool $edit = false, ?string $why = null): void
    {
        $admin = $context->user();
        $plan = $this->planOf($context, $admin);
        if (! $plan) {
            $this->broken($context);

            return;
        }
        $this->wizard->arm($admin, 'sgdays');

        $this->draw($context, $edit,
            ($why ? "{$why}\n\n" : '').Ui::screen('🎈 هدیهٔ سرویس · مدت',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                '',
                'مدت سرویس چند روز باشد؟ یک عدد بفرستید، یا همان مدت پلن ('.$plan->durationLabel().') را نگه دارید.'),
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ همان مدت پلن ('.$plan->durationLabel().')', callback_data: 'sgkeepdays'))
                ->addRow(
                    InlineKeyboardButton::make('🔙 مرحلهٔ قبل', callback_data: 'sgback:vol'),
                    InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
                ),
        );
    }

    public function keepDays(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->put($context->user(), ['sg_days' => null]);
        $this->askNote($context, edit: true);
    }

    /** TextRouter `sgdays`. */
    public function saveDays(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $days = Num::intOrNull($text);
        if ($days === null || $days < 1 || $days > self::DAYS_MAX) {
            $this->askDays($context, why: '❌ عدد معتبر نیست. مدت را به روز بفرستید (۱ تا '.Num::persian((string) self::DAYS_MAX).').');

            return;
        }
        $this->put($admin, ['sg_days' => $days]);
        $this->askNote($context);
    }

    /** Step 6 — an optional line for the customer. */
    private function askNote(BotContext $context, bool $edit = false, ?string $why = null): void
    {
        $admin = $context->user();
        $this->wizard->arm($admin, 'sgnote');

        $this->draw($context, $edit,
            ($why ? "{$why}\n\n" : '').Ui::screen('🎈 هدیهٔ سرویس · پیام',
                'می‌خواهید همراه سرویس یک پیام کوتاه برای مشتری برود؟ (مثلاً «به پاس همراهی‌تان»)',
                'حداکثر '.Num::persian((string) self::NOTE_MAX).' نویسه.'),
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('➖ بدون پیام', callback_data: 'sgnonote'))
                ->addRow(
                    InlineKeyboardButton::make('🔙 مرحلهٔ قبل', callback_data: 'sgback:days'),
                    InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
                ),
        );
    }

    public function noNote(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->put($context->user(), ['sg_note' => null]);
        $this->confirm($context, edit: true);
    }

    /** TextRouter `sgnote` — kept as typed (it is a message to a person), only trimmed and capped. */
    public function saveNote(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $note = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '');
        if ($note === '' || mb_strlen($note) > self::NOTE_MAX) {
            $this->askNote($context, why: '❌ پیام باید بین ۱ تا '.Num::persian((string) self::NOTE_MAX).' نویسه باشد.');

            return;
        }
        $this->put($admin, ['sg_note' => $note]);
        $this->confirm($context);
    }

    /** One step back, to a question whose answer is a typed one. */
    public function back(BotContext $context, string $to): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        match ($to) {
            'days' => $this->askDays($context, edit: true),
            default => $this->askVolume($context, edit: true),
        };
    }

    /** Step 7 — the summary, before anything is created. */
    private function confirm(BotContext $context, bool $edit = false): void
    {
        $admin = $context->user();
        $this->wizard->disarm($admin->fresh());
        $built = $this->resolved($context, $admin->fresh());
        if ($built === null) {
            $this->broken($context);

            return;
        }
        [$customer, $plan, $location, $w] = $built;

        $lines = [
            Ui::field('👤', 'مشتری', $this->personLabel($customer).' ('.$customer->telegram_id.')'),
            Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
            Ui::field('📍', 'لوکیشن', trim(($location->flag ?? '').' '.$location->name).($location->panel ? ' · 🖥 '.Ui::label((string) $location->panel->name, 24) : '')),
            Ui::field('📊', 'حجم', isset($w['sg_gb']) ? PlanLabel::volume((float) $w['sg_gb']) : PlanLabel::volume($plan->data_limit_gb).' (مثل پلن)'),
            Ui::field('📅', 'مدت', isset($w['sg_days']) ? Num::persian((string) $w['sg_days']).' روز' : $plan->durationLabel().' (مثل پلن)'),
            Ui::field('💬', 'پیام', ! empty($w['sg_note']) ? Ui::label((string) $w['sg_note'], 200) : '—'),
            '',
            'رایگان ساخته و برای مشتری فرستاده می‌شود. هر مشتری در ۲۴ ساعت حداکثر '.Num::persian((string) GiftedService::PER_CUSTOMER_PER_DAY).' هدیهٔ دستی می‌گیرد.',
        ];

        $this->draw($context, $edit, Ui::screen('🎈 هدیهٔ سرویس · تأیید', ...$lines),
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بساز و بفرست', callback_data: 'sgdo', style: Ui::CONFIRM))
                ->addRow(
                    InlineKeyboardButton::make('🔙 مرحلهٔ قبل', callback_data: 'sgback:days'),
                    InlineKeyboardButton::make('❌ لغو', callback_data: 'admin:servicegifts'),
                ),
        );
    }

    /** The one write. The nonce makes a double-tap one service (GiftedService's claim). */
    public function issue(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $built = $this->resolved($context, $admin);
        if ($built === null || empty($this->wizardOf($admin)['sg_nonce'])) {
            $context->bot->answerCallbackQuery(text: 'اطلاعات هدیه ناقص است. دوباره از ابتدا شروع کنید.', show_alert: true);
            $this->index($context);

            return;
        }
        [$customer, $plan, $location, $w] = $built;

        try {
            $result = GiftedService::issue($context->tenant, $customer, $plan, $location, [
                'claim' => hash('sha256', $context->tenant->id.'|'.$w['sg_nonce']),
                'gb' => $w['sg_gb'] ?? null,
                'days' => $w['sg_days'] ?? null,
                'note' => $w['sg_note'] ?? null,
                'actor' => (int) $context->bot->userId(),
            ]);
        } catch (\InvalidArgumentException $e) {
            $context->bot->answerCallbackQuery(
                text: 'این مشتری در ۲۴ ساعت گذشته به حداکثر هدیهٔ دستی رسیده است؛ بعداً دوباره امتحان کنید.',
                show_alert: true,
            );

            return;
        }

        $order = $result['order'];
        $this->forget($admin);
        if ($result['created']) {
            AuditLog::record($context->tenant->id, 'service.gift_issued', (int) $context->bot->userId(), $order, [
                'customer' => $customer->id, 'plan' => $plan->id, 'location' => $location->id,
                'gb' => $w['sg_gb'] ?? null, 'days' => $w['sg_days'] ?? null,
            ]);
        }

        $context->bot->editMessageText(
            text: Ui::screen('🎈 هدیه در راه است',
                Ui::field('👤', 'مشتری', $this->personLabel($customer)),
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                '',
                'سرویس در پس‌زمینه ساخته می‌شود و خودکار برای مشتری فرستاده می‌شود. وضعیتش را از فهرست هدیه‌ها ببینید.'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🎈 مشاهدهٔ هدیه', callback_data: "sgift:{$order->id}"))
                ->addRow(InlineKeyboardButton::make('➕ هدیهٔ دیگر', callback_data: 'sgnew'))
                ->addRow(InlineKeyboardButton::make('🔙 فهرست هدیه‌ها', callback_data: 'admin:servicegifts')),
        );
        $context->bot->answerCallbackQuery(text: $result['created'] ? 'ساخت هدیه آغاز شد ✅' : 'این هدیه قبلاً ثبت شده بود.');
    }

    // ── plumbing ─────────────────────────────────────────────────────────

    /** Draw a step: edit the card the tap came from, or send a fresh one after a typed answer. */
    private function draw(BotContext $context, bool $edit, string $text, InlineKeyboardMarkup $kb): void
    {
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    private function broken(BotContext $context): void
    {
        $context->bot->answerCallbackQuery(text: 'اطلاعات هدیه ناقص یا نامعتبر شد. دوباره از ابتدا شروع کنید.', show_alert: true);
        $this->index($context);
    }

    /** Fresh wizard state — and a clean trail, so the generic «◀️ مرحله قبل» never replays another wizard's prompt. */
    private function begin(BotUser $admin, array $seed): void
    {
        $meta = $admin->meta ?? [];
        $meta['sgift_wizard'] = array_merge(['sg_nonce' => Str::random(16)], $seed);
        $meta['step_trail'] = [];
        unset($meta['awaiting'], $meta['awaiting_at']);
        $admin->update(['meta' => $meta]);
    }

    private function forget(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        if (! isset($meta['sgift_wizard']) && ! str_starts_with((string) ($meta['awaiting'] ?? ''), 'sg')) {
            return;
        }
        unset($meta['sgift_wizard']);
        if (str_starts_with((string) ($meta['awaiting'] ?? ''), 'sg')) {
            unset($meta['awaiting'], $meta['awaiting_at']);
        }
        $admin->update(['meta' => $meta]);
    }

    /** @return array<string, mixed> */
    private function wizardOf(BotUser $admin): array
    {
        return (array) (($admin->fresh() ?? $admin)->meta['sgift_wizard'] ?? []);
    }

    /** @param  array<string, mixed>  $fields */
    private function put(BotUser $admin, array $fields): void
    {
        $fresh = $admin->fresh() ?? $admin;
        $fresh->update(['meta' => array_merge($fresh->meta ?? [], [
            'sgift_wizard' => array_merge((array) ($fresh->meta['sgift_wizard'] ?? []), $fields),
        ])]);
        $admin->refresh();
    }

    private function customer(BotContext $context, BotUser $admin): ?BotUser
    {
        $id = (int) ($this->wizardOf($admin)['sg_customer'] ?? 0);

        return $id > 0 ? BotUser::where('tenant_id', $context->tenant->id)->find($id) : null;
    }

    private function planOf(BotContext $context, BotUser $admin): ?Plan
    {
        $id = (int) ($this->wizardOf($admin)['sg_plan'] ?? 0);

        return $id > 0 ? $context->tenant->plans()->find($id) : null;
    }

    /**
     * Everything the wizard collected, re-read and re-checked against each other.
     *
     * @return array{0: BotUser, 1: Plan, 2: Location, 3: array<string, mixed>}|null
     */
    private function resolved(BotContext $context, BotUser $admin): ?array
    {
        $w = $this->wizardOf($admin);
        $customer = $this->customer($context, $admin);
        $plan = $this->planOf($context, $admin);
        if (! $customer || ! $plan || ! $plan->is_active || $plan->is_manual || empty($w['sg_location']) || $this->unreachable($customer)) {
            return null;
        }
        $location = $this->locationsOf($plan, $context, $customer)->firstWhere('id', (int) $w['sg_location']);

        return $location ? [$customer, $plan, $location, $w] : null;
    }

    /**
     * The plans that can be given to this customer, each with at least one node to build on.
     *
     * @return Collection<int, array{plan: Plan}>
     */
    private function giftable(BotContext $context, BotUser $customer): Collection
    {
        return $context->tenant->plans()
            ->where('is_active', true)->where('is_manual', false)
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (Plan $plan) => $this->locationsOf($plan, $context, $customer)->isNotEmpty())
            ->map(fn (Plan $plan) => ['plan' => $plan])
            ->values();
    }

    /**
     * The nodes a plan may be given on. The shop is GIVING the service, so «نمایش در فروشگاه» is not
     * asked (ServiceTargets::CHOSEN); a dead panel, capacity and the customer's audience still are.
     *
     * @return Collection<int, Location>
     */
    private function locationsOf(Plan $plan, BotContext $context, BotUser $customer): Collection
    {
        return ServiceTargets::forPlan($plan, $context->tenant, $customer, ServiceTargets::CHOSEN)
            ->with('panel')->get()->values();
    }

    private function planRow(Plan $plan): string
    {
        $name = trim((string) $plan->name);
        $parts = [$name !== '' ? Ui::label($name, 28) : PlanLabel::volume($plan->data_limit_gb)];
        if (PlanLabel::volumeIsNews($name, $plan->data_limit_gb)) {
            $parts[] = PlanLabel::volume($plan->data_limit_gb);
        }
        if ($plan->hasExpiry()) {
            $parts[] = $plan->durationLabel();
        }

        return implode(' · ', $parts);
    }
}
