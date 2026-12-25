<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Support\ConfigDelivery;
use App\Support\CopyButton;
use App\Support\CustomerNotice;
use App\Support\CustomServiceName;
use App\Support\FixedTerms;
use App\Support\FormAnswers;
use App\Support\Jalali;
use App\Support\MoneyInFlight;
use App\Support\NextPlanRenewal;
use App\Support\Num;
use App\Support\PanelLeftovers;
use App\Support\ProRata;
use App\Support\RefundRequests;
use App\Support\RenewMode;
use App\Support\ServicePersonalNote;
use App\Support\ServiceView;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * One customer's service, from the operator's side of the counter.
 *
 * «تو بخش کاربران فقط میشه سرویس ها رو به صورت متنی دید. نوع سرویس مشخص نیست که از چه پلنی خریده.
 * اگه میشه یه آپشن اضافه کن که بشه سرویس کاربر رو دید چی خریده و حتی بشه به حجمش اضافه کرد و کم کرد.»
 *
 * The user screen listed a customer's services as lines of text: a panel id, a usage figure and a
 * date. Which PLAN they bought was not among them, and it is the first thing support is asked —
 * every other answer («should this be 50 GB?», «is a month right?») depends on it. Nothing was
 * tappable either, so an operator who could see a problem had to go to the panel to fix it.
 *
 * ── Why the adjustments are absolute and free ───────────────────────────────────────────────
 *
 * These are not sales. ServiceTopUpScreen sells volume and days to the CUSTOMER, priced, as an order;
 * this hands them over because support decided to, and it can take them back — «کم کردن» has no
 * meaning as a purchase. So there is no order and no money, and each change is written to the
 * AuditLog with the admin who made it, which is the only record that an operator moved someone's
 * quota by hand.
 *
 * The customer is told. A service that silently grows is merely confusing; one that silently shrinks
 * looks like the shop cheating them, and they will open a ticket about it either way.
 */
class AdminServiceScreen extends BotScreen
{
    /** Presets, in gigabytes. Whole numbers because a support decision is rarely 2.5 GB. */
    private const VOLUME_STEPS = [1, 5, 10, 50];

    /** Presets, in days. */
    private const DAY_STEPS = [1, 7, 30];

    /** A pool-sold config has no panel, so nothing here can be pushed anywhere. */
    private const UNSUPPORTED = 'مدت و حجم این سرویس را گروه/پروفایل خودِ پنل (IBSng یا میکروتیک) تعیین می‌کند و تغییر دلخواه آن از ربات ممکن نیست؛ این کار را داخل خود پنل انجام دهید.';

    private const NO_PANEL = 'این سرویس از انبار محصولات آماده ارائه شده و پنلی پشت آن نیست؛ حجم و زمانش از داخل ربات قابل تغییر نیست.';

    /**
     * The service, scoped to this shop — never `$this->account()`, which scopes to the CALLER.
     *
     * That helper exists for a customer acting on their own service and would refuse an admin every
     * time: the account belongs to the customer, not to the operator looking at it.
     */
    private function find(BotContext $context, int $id): ?Account
    {
        $account = Account::where('tenant_id', $context->tenant->id)->with(['order.plan', 'panel', 'botUser'])->find($id);

        if (! $account) {
            $context->bot->answerCallbackQuery(text: 'این سرویس پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $account;
    }

    /** «ماهانه ۵۰ گیگ» — what the customer actually bought, or an honest answer when there is none. */
    public static function planLabel(Account $account): string
    {
        if ($name = trim((string) ($account->currentPlan()?->name ?? ''))) {
            return $name;
        }

        $meta = $account->order?->meta ?? [];

        return match (true) {
            (bool) ($meta['trial'] ?? false) => 'تست رایگان',
            (bool) ($meta['emergency'] ?? false) => 'کانفیگ اضطراری',
            (bool) ($meta['custom'] ?? false) => CustomServiceName::of($account->tenant),
            (bool) ($meta['gift_claim'] ?? false) => 'هدیه',
            default => 'نامشخص (پلن حذف شده)',
        };
    }

    /** The one-line summary used in the user screen's button. */
    public static function buttonLabel(Account $account): string
    {
        return Ui::accountDot($account).' '.Ui::label(self::planLabel($account), 24)
            .' · '.$account->volumeLabel()
            .' · '.Jalali::date($account->expires_at, 'نامحدود');
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $used = round($account->used_traffic_bytes / 1073741824, 2);
        $owner = $account->botUser;
        $ownerName = trim((string) ($owner?->first_name ?? '')) ?: (string) ($owner?->telegram_id ?? '—');

        // What the customer answered when they bought it. An operator opening a service to answer
        // «چرا این تحویل نشده؟» or «کدام حساب بود؟» needs the form here as much as the queue does —
        // and once a pool product is delivered, this card is the only place it is still readable.
        $answers = FormAnswers::lines($account->order?->meta['answers'] ?? null);

        $text = Ui::screen('📦 سرویس '.Ui::label($account->displayName(), 40),
            Ui::field('🧾', 'پلن', self::planLabel($account)),
            Ui::field('👤', 'مشتری', $ownerName.($owner?->username ? ' (@'.$owner->username.')' : '')),
            Ui::field('🖥', 'پنل', $account->panel?->name ?? 'بدون پنل (مخزن آماده)'),
            Ui::field('🔖', 'شناسه', (string) $account->external_id),
            '',
            Ui::field('📊', 'مصرف', Ui::gb($used).' گیگ از '.$account->volumeLabel()),
            ServiceView::expiryLine($account),
            Ui::field('🔌', 'وضعیت', Ui::serviceStatus($account->status)),
            ServiceView::lastConnect($account),
            ...($answers === [] ? [] : ['', ...$answers]),
            // The customer's own «📝 یادداشت» — read-only here; only the owner writes it.
            ...(($note = ServicePersonalNote::plain($account)) === null ? [] : ['', "📝 یادداشت مشتری:\n{$note}"]),
        );

        $kb = new InlineKeyboardMarkup;
        CopyButton::addTo($kb, CopyButton::for('📋 کپی لینک اشتراک', $account->subscription_url));
        // «کانفیگم نیومد» / «پاکش کردم» is a weekly message in every shop, and the answer to it was
        // to copy the link above and paste it into a chat by hand — losing the QR, the install
        // buttons and the picker that a real delivery carries. This sends the customer exactly what
        // the purchase sent them, to THEM, and says whether it arrived.
        $kb->addRow(new InlineKeyboardButton('📤 ارسال دوبارهٔ کانفیگ به مشتری', callback_data: "asvcsend:{$account->id}"));
        $kb->addRow(
            new InlineKeyboardButton('📊 تغییر حجم', callback_data: "asvcvol:{$account->id}"),
            new InlineKeyboardButton('📅 تغییر زمان', callback_data: "asvctime:{$account->id}"),
        );
        // The device count, set outright — only where the panel enforces one (UserCountScreen).
        if ($account->panel?->supportsIpLimit()) {
            $kb->addRow(new InlineKeyboardButton(
                '👥 تعداد کاربر: '.((int) ($account->ip_limit ?? 0) > 0 ? Num::persian((string) $account->ip_limit) : 'نامحدود'),
                callback_data: "asvcusers:{$account->id}",
            ));
        }
        // Only where a renewal means something: it runs the plan the service was sold on, so a
        // pool-sold config or a custom build has nothing to renew FROM.
        if ($account->panel && $account->currentPlan()) {
            $kb->addRow(new InlineKeyboardButton('🔁 تمدید سرویس', callback_data: "asvcrenew:{$account->id}"));
        }
        // A renewal queued as the user's next plan (PasarGuard): visible and cancellable here.
        if (NextPlanRenewal::reserved($account) !== null) {
            $kb->addRow(new InlineKeyboardButton('🗓 لغو تمدید رزروی…', callback_data: "asvcnpask:{$account->id}"));
        }
        // Ending the service, from the screen the operator is already looking at. Both open a
        // confirmation, and they sit on their own row above «بازگشت» — never beside it.
        if ($this->refundableOrder($account)) {
            $kb->addRow(new InlineKeyboardButton('♻️ حذف سرویس + بازگشت مبلغ', callback_data: "asvcref:{$account->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('🗑 حذف سرویس', callback_data: "asvcdelask:{$account->id}"));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "aussvc:{$account->bot_user_id}"));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Send this service's connection details to its owner again — the tool a «تحویل نشد» alert is
     * worth nothing without.
     *
     * The customer's own «🔗 لینک و QR» is scoped to the requesting customer, by design: the id in a
     * callback is whatever the sender typed, so without that scope anyone could read anyone's
     * config. Which means an ADMIN tapping it gets nothing — so an alert telling the shop a config
     * never arrived was a dead end, and the operator's only move was to paste the link by hand.
     *
     * Delivered through ConfigDelivery, so what the customer receives is byte-for-byte what the
     * purchase would have sent: QR, copyable text, install buttons, the multi-config picker. To the
     * OWNER, never to whoever tapped: the recipient is read off the account.
     */
    public function resend(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $chatId = (int) ($account->botUser?->telegram_id ?? 0);
        if ($chatId <= 0) {
            $context->bot->answerCallbackQuery(
                text: 'این سرویس به هیچ حساب تلگرامی وصل نیست (مثلاً از طریق API نماینده ساخته شده)، پس جایی برای فرستادن نیست.',
                show_alert: true,
            );

            return;
        }

        $delivered = ConfigDelivery::send($context->bot, $chatId, $account);

        AuditLog::record($context->tenant->id, 'service.config_resent', (int) $context->bot->userId(), $account, [
            'to' => $chatId,
            'delivered' => $delivered,
        ]);

        // Whether it LANDED, not whether it was attempted. A customer who has blocked the bot is
        // the commonest reason a config «did not arrive», and telling the operator «فرستاده شد»
        // about a message Telegram refused sends them back to waiting.
        $context->bot->answerCallbackQuery(
            text: $delivered
                ? 'کانفیگ دوباره برای مشتری فرستاده شد ✅'
                : 'تلگرام پیام را نپذیرفت — احتمالاً مشتری ربات را بلاک کرده یا هنوز /start نزده است.',
            show_alert: ! $delivered,
        );

        // If the order carried a «تحویل نشد» stamp, a delivery that landed clears it: the flag is a
        // record of an unanswered problem, and leaving it set after the fix makes it noise.
        if ($delivered && ($order = $account->order) && isset($order->meta['delivery_failed'])) {
            $meta = $order->meta;
            unset($meta['delivery_failed']);
            $order->forceFill(['meta' => $meta])->save();
        }
    }

    // ── Volume ──────────────────────────────────────────────────────────────────────────────

    public function volume(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }
        if (! $account->isPanelBacked()) {
            $context->bot->answerCallbackQuery(text: self::NO_PANEL, show_alert: true);

            return;
        }
        // An unlimited service has no ceiling to MOVE — «+۵۰ گیگ» against «نامحدود» is not a
        // number — so the ± rows are hidden for one. What it can be given is a ceiling, which is
        // the thing a seller actually wants here and the thing this screen used to refuse outright:
        // «حجم نمیشه تغییر داد ولی زمانش میشه».
        $unlimited = (float) ($account->data_limit_gb ?? 0) <= 0;

        $kb = new InlineKeyboardMarkup;
        if (! $unlimited) {
            foreach (self::VOLUME_STEPS as $gb) {
                $kb->addRow(
                    new InlineKeyboardButton("➕ {$gb} گیگ", callback_data: "asvcvolset:{$account->id}:add:{$gb}"),
                    new InlineKeyboardButton("➖ {$gb} گیگ", callback_data: "asvcvolset:{$account->id}:sub:{$gb}"),
                );
            }
            $kb->addRow(
                new InlineKeyboardButton('✏️ افزودن دلخواه', callback_data: "asvcvolask:{$account->id}:add"),
                new InlineKeyboardButton('✏️ کاهش دلخواه', callback_data: "asvcvolask:{$account->id}:sub"),
            );
        }
        // Absolute, and offered both ways round: a service sold without a limit can be given one,
        // and one sold with a limit can be opened up. Neither was expressible before.
        $kb->addRow(new InlineKeyboardButton('📊 تعیین حجم دقیق', callback_data: "asvcvolask:{$account->id}:set"));
        if (! $unlimited) {
            $kb->addRow(new InlineKeyboardButton('♾ نامحدود کردن', callback_data: "asvcvolset:{$account->id}:set:0"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "asvc:{$account->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('📊 تغییر حجم سرویس '.Ui::label($account->displayName(), 40),
                ServiceView::statusLine($account),
                '',
                'این تغییر رایگان است و مبلغی از کاربر کم نمی‌شود. کاربر از تغییر باخبر می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function changeVolume(BotContext $context, int $id, string $direction, string $amount): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $gb = (float) $amount;
        // «♾ نامحدود کردن» arrives here as set:0, where zero IS the instruction.
        if ($gb <= 0 && $direction !== 'set') {
            $context->bot->answerCallbackQuery(text: 'مقدار نامعتبر است.', show_alert: true);

            return;
        }

        $failure = $direction === 'set'
            ? $this->applySetVolume($context, $account, $gb)
            : $this->applyVolume($context, $account, $direction === 'sub' ? -$gb : $gb);

        if ($failure !== null) {
            $context->bot->answerCallbackQuery(text: $failure, show_alert: true);
        }
        $this->volume($context, $id);
    }

    public function askVolume(BotContext $context, int $id, string $direction): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "asvcvol:{$direction}:{$account->id}");
        $context->bot->editMessageText(
            text: match ($direction) {
                'sub' => '✏️ چند گیگ از حجم این سرویس کم شود؟ (اعشاری مجاز است، مثل 0.5)',
                'set' => "✏️ حجم کل این سرویس چند گیگ باشد؟ (اعشاری مجاز است، مثل 0.5)\nبرای نامحدود کردن، ۰ بفرستید.",
                default => '✏️ چند گیگ به حجم این سرویس اضافه شود؟ (اعشاری مجاز است، مثل 0.5)',
            },
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The typed amount. `$payload` is «add:12» / «sub:12» — the direction and the service. */
    public function saveVolume(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        [$direction, $id] = array_pad(explode(':', $payload, 2), 2, null);
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $account = Account::where('tenant_id', $context->tenant->id)->with(['order.plan', 'panel'])->find((int) $id);
        if (! $account) {
            $context->bot->sendMessage(text: 'این سرویس پیدا نشد.', reply_markup: $this->backTo('admin:users', '🔙 بازگشت'));

            return;
        }

        // Read by Num::decimalOrNull once the words around the number («۵ گیگ») are dropped. The
        // Persian keyboard's own decimal mark «٫» used to be stripped as a non-digit, so «۰٫۵» arrived
        // as «05» — five gigabytes instead of half of one.
        $parsed = Num::decimalOrNull((string) preg_replace('/[^\d۰-۹٠-٩.٫,،٬]/u', '', $value));
        $gb = round((float) $parsed, 3);
        // On «تعیین حجم» a zero is an ANSWER — «نامحدود» — not a typo, so it must not be refused as
        // one. On the ± paths it still is: adding nothing is not an operation.
        if ($parsed === null || ($gb <= 0 && $direction !== 'set')) {
            $this->wizard->arm($admin, "asvcvol:{$direction}:{$id}");
            $context->bot->sendMessage(text: '❌ این یک عدد معتبر نیست. مقدار را به گیگ بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $failure = $direction === 'set'
            ? $this->applySetVolume($context, $account, $gb)
            : $this->applyVolume($context, $account, $direction === 'sub' ? -$gb : $gb);

        $context->bot->sendMessage(
            text: $failure === null
                ? Ui::screen('✅ حجم سرویس تغییر کرد', ServiceView::statusLine($account->fresh()))
                : '❌ '.$failure,
            reply_markup: $this->backTo("asvc:{$account->id}", '🔙 بازگشت'),
        );
    }

    /**
     * Set the cap outright. Returns the reason it could not be, or null when it was.
     *
     * Its own method rather than a flag on applyVolume() because the two are different operations
     * with different audit trails: one records a delta against a known ceiling, this one records
     * what the ceiling BECAME — and «از نامحدود به ۱۰۰ گیگ» has no delta to record.
     */
    private function applySetVolume(BotContext $context, Account $account, float $gb): ?string
    {
        $failure = self::setVolumeFor($context->tenant, $context->bot, (int) $context->bot->userId(), $account, $gb);
        if ($failure === null) {
            $context->bot->answerCallbackQuery(text: 'سقف جدید: '.$account->fresh()->volumeLabel().' ✅');
        }

        return $failure;
    }

    /**
     * The write behind «📊 تعیین حجم دقیق», with no chat attached. Returns the reason it could not be done, or null.
     */
    public static function setVolumeFor(Tenant $tenant, ?Nutgram $bot, int $actorId, Account $account, float $gb): ?string
    {
        $before = $account->volumeLabel();

        try {
            $updated = app(ProvisioningService::class)->setVolume($account, $gb > 0 ? $gb : null);
        } catch (Throwable $e) {
            if ($e instanceof UnsupportedPanelOperation) {
                return self::UNSUPPORTED;
            }
            report($e);

            return 'پنل این تغییر را نپذیرفت. کمی بعد دوباره تلاش کنید.';
        }

        if (! $updated) {
            return self::NO_PANEL;
        }

        AuditLog::record($tenant->id, 'service.volume_set', $actorId, $updated, [
            'before' => $before, 'after' => $updated->volumeLabel(),
        ]);

        if ($bot !== null) {
            CustomerNotice::tell($bot, $updated->botUser, self::volumeNotice($updated, 'تغییر کرد'));
        }

        return null;
    }

    // ── Time ────────────────────────────────────────────────────────────────────────────────

    public function time(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }
        if (! $account->isPanelBacked()) {
            $context->bot->answerCallbackQuery(text: self::NO_PANEL, show_alert: true);

            return;
        }
        // No expiry means either «never expires» or «not started yet». Writing a date would end a
        // service sold not to end, or start a clock the customer has not started.
        if (! $account->expires_at) {
            $context->bot->answerCallbackQuery(
                text: $account->starts_on_first_use
                    ? 'این سرویس هنوز با اولین اتصال شروع نشده؛ پس از شروع، زمانش قابل تغییر است.'
                    : 'این سرویس تاریخ انقضا ندارد و زمانش قابل تغییر نیست.',
                show_alert: true,
            );

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach (self::DAY_STEPS as $days) {
            $kb->addRow(
                new InlineKeyboardButton("➕ {$days} روز", callback_data: "asvctimeset:{$account->id}:add:{$days}"),
                new InlineKeyboardButton("➖ {$days} روز", callback_data: "asvctimeset:{$account->id}:sub:{$days}"),
            );
        }
        $kb->addRow(
            new InlineKeyboardButton('✏️ افزودن دلخواه', callback_data: "asvctimeask:{$account->id}:add"),
            new InlineKeyboardButton('✏️ کاهش دلخواه', callback_data: "asvctimeask:{$account->id}:sub"),
        )
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "asvc:{$account->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('📅 تغییر زمان سرویس '.Ui::label($account->displayName(), 40),
                ServiceView::expiryLine($account),
                '',
                'این تغییر رایگان است و مبلغی از کاربر کم نمی‌شود. کاربر از تغییر باخبر می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function changeTime(BotContext $context, int $id, string $direction, string $amount): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $days = (int) $amount;
        if ($days <= 0) {
            $context->bot->answerCallbackQuery(text: 'مقدار نامعتبر است.', show_alert: true);

            return;
        }

        // The button path has a callback query to answer, so the reason goes there.
        if (($failure = $this->applyDays($context, $account, $direction === 'sub' ? -$days : $days)) !== null) {
            $context->bot->answerCallbackQuery(text: $failure, show_alert: true);
        }
        $this->time($context, $id);
    }

    public function askTime(BotContext $context, int $id, string $direction): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "asvctime:{$direction}:{$account->id}");
        $context->bot->editMessageText(
            text: $direction === 'sub'
                ? '✏️ چند روز از زمان این سرویس کم شود؟'
                : '✏️ چند روز به زمان این سرویس اضافه شود؟',
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveTime(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        [$direction, $id] = array_pad(explode(':', $payload, 2), 2, null);
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $account = Account::where('tenant_id', $context->tenant->id)->with(['order.plan', 'panel'])->find((int) $id);
        if (! $account) {
            $context->bot->sendMessage(text: 'این سرویس پیدا نشد.', reply_markup: $this->backTo('admin:users', '🔙 بازگشت'));

            return;
        }

        // Whole days: intOrNull() alone strips the point, and «۱٫۵» became fifteen days.
        $days = Num::hasFraction($value) ? null : Num::intOrNull($value);
        if ($days === null || $days <= 0) {
            $this->wizard->arm($admin, "asvctime:{$direction}:{$id}");
            $context->bot->sendMessage(text: '❌ این یک عدد معتبر نیست. تعداد روز را بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $failure = $this->applyDays($context, $account, $direction === 'sub' ? -$days : $days);
        $context->bot->sendMessage(
            text: $failure === null
                ? Ui::screen('✅ زمان سرویس تغییر کرد', ServiceView::expiryLine($account->fresh()))
                : '❌ '.$failure,
            reply_markup: $this->backTo("asvc:{$account->id}", '🔙 بازگشت'),
        );
    }

    // ── The writes ──────────────────────────────────────────────────────────────────────────

    /**
     * Push a volume change to the panel, audit it, and tell the customer.
     *
     * A failing panel is reported to the operator rather than swallowed: the whole value of this
     * screen is that the change is real, and a green tick over a panel that refused the write would
     * send support away believing a problem was fixed.
     */
    private function applyVolume(BotContext $context, Account $account, float $deltaGb): ?string
    {
        $failure = self::adjustVolumeFor($context->tenant, $context->bot, (int) $context->bot->userId(), $account, $deltaGb);
        if ($failure === null) {
            $context->bot->answerCallbackQuery(text: 'سقف جدید: '.$account->fresh()->volumeLabel().' ✅');
        }

        return $failure;
    }

    /** The write behind «➕/➖ گیگ», chat-free; see setVolumeFor(). Returns the failure reason or null. */
    public static function adjustVolumeFor(Tenant $tenant, ?Nutgram $bot, int $actorId, Account $account, float $deltaGb, ?bool &$panelWritten = null): ?string
    {
        $before = (float) ($account->data_limit_gb ?? 0);
        $provisioning = app(ProvisioningService::class);
        $panelWritten = false;

        try {
            $updated = $provisioning->adjustVolume($account, $deltaGb);
        } catch (Throwable $e) {
            $panelWritten = $provisioning->panelWritten;
            if ($e instanceof UnsupportedPanelOperation) {
                return self::UNSUPPORTED;
            }
            report($e);

            return 'پنل این تغییر را نپذیرفت. کمی بعد دوباره تلاش کنید.';
        }

        $panelWritten = $provisioning->panelWritten;

        if (! $updated) {
            // Two different problems, told apart: an unlimited service has no ceiling to move.
            return $account->isPanelBacked()
                ? 'حجم این سرویس نامحدود است؛ برای دادن سقف به آن از «📊 تعیین حجم دقیق» استفاده کنید.'
                : self::NO_PANEL;
        }

        $after = (float) $updated->data_limit_gb;
        AuditLog::record($tenant->id, 'service.volume_adjusted', $actorId, $updated, [
            'delta_gb' => $deltaGb, 'before_gb' => $before, 'after_gb' => $after,
        ]);

        if ($bot !== null) {
            CustomerNotice::tell($bot, $updated->botUser, self::volumeNotice($updated, $deltaGb > 0 ? 'افزایش یافت' : 'تغییر کرد'));
        }

        return null;
    }

    /**
     * The customer's notice of a volume change. A fair-use service is sold as unlimited, so the new
     * cap is never quoted to the customer — the admin's own toast keeps the real number.
     */
    private static function volumeNotice(Account $account, string $verb): string
    {
        $head = "📊 حجم سرویس «{$account->displayName()}» {$verb}.";

        return $account->isFairUse()
            ? $head."\nوضعیت: ".$account->customerVolumeLabel()
            : $head."\nسقف جدید: ".$account->volumeLabel();
    }

    /**
     * Returns the REASON it could not be done, or null when it was.
     *
     * It used to report its own failure with `answerCallbackQuery`, which works for the button path
     * and is silent on the other one: the custom-amount wizard arrives as a TYPED message, where
     * there is no callback query to answer. So an operator who typed a number and hit a panel that
     * refused the change was shown «زمان این سرویس قابل تغییر نیست» by the caller — a sentence about
     * the SERVICE — when what actually happened was the panel saying no, which is temporary and
     * worth retrying. Two different problems, one message, and the wrong one.
     */
    private function applyDays(BotContext $context, Account $account, int $deltaDays): ?string
    {
        $failure = self::adjustDaysFor($context->tenant, $context->bot, (int) $context->bot->userId(), $account, $deltaDays);
        if ($failure === null) {
            $context->bot->answerCallbackQuery(text: 'انقضای جدید: '.Jalali::date($account->fresh()->expires_at).' ✅');
        }

        return $failure;
    }

    /** The write behind «➕/➖ روز», chat-free; see setVolumeFor(). Returns the failure reason or null. */
    public static function adjustDaysFor(Tenant $tenant, ?Nutgram $bot, int $actorId, Account $account, int $deltaDays, ?bool &$panelWritten = null): ?string
    {
        $before = $account->expires_at?->toDateTimeString();
        $provisioning = app(ProvisioningService::class);
        $panelWritten = false;

        try {
            $updated = $provisioning->adjustDays($account, $deltaDays);
        } catch (Throwable $e) {
            $panelWritten = $provisioning->panelWritten;
            if ($e instanceof UnsupportedPanelOperation) {
                return self::UNSUPPORTED;
            }
            report($e);

            return 'پنل این تغییر را نپذیرفت. کمی بعد دوباره تلاش کنید.';
        }

        $panelWritten = $provisioning->panelWritten;

        if (! $updated) {
            return $account->isPanelBacked()
                ? 'این سرویس تاریخ انقضا ندارد، پس زمانی برای تغییر دادن نیست.'
                : self::NO_PANEL;
        }

        AuditLog::record($tenant->id, 'service.time_adjusted', $actorId, $updated, [
            'delta_days' => $deltaDays, 'before' => $before, 'after' => $updated->expires_at?->toDateTimeString(),
        ]);

        if ($bot !== null) {
            CustomerNotice::tell($bot, $updated->botUser, "📅 تاریخ انقضای سرویس «{$updated->displayName()}» تغییر کرد.\n"
                .'انقضای جدید: '.Jalali::date($updated->expires_at));
        }

        return null;
    }

    // ── renewing on the customer's behalf ───────────────────────────────────────────────────

    /**
     * «تمدید سرویس» from the admin side — what the operator reaches for when a customer has paid
     * outside the bot, or when support owes somebody a period.
     *
     * Support could already push the DATE out («تغییر زمان») and hand back VOLUME («تغییر حجم»),
     * which looks like the same thing and is not: a renewal is one operation with a policy attached
     * (RenewMode — reset the quota, move the clock, or add to both), and doing it as two manual
     * adjustments gets that policy wrong in a way nobody notices until the panel re-limits the
     * account. So this runs the real renewal path — the same ProvisioningService::renew the customer's
     * own purchase runs — rather than reimplementing it a third time.
     *
     * Confirmed first, because it is not reversible by repeating it and the mode decides whether the
     * customer's unused days survive.
     */
    // ── Ending a service ────────────────────────────────────────────────────────────────────

    /**
     * «امکان حذف سرویس یا حذف سرویس با بازگشت مبلغ اضافه کنید.»
     *
     * There was neither. A service could be given volume, given days and renewed, but not ended: an
     * operator handling «اشتباهی خریدم» or «این سرور برام کار نمی‌کنه» had to open the panel, delete
     * the account there, and then leave a dead row in the customer's «سرویس‌های من» — or start from
     * «💸 بازپرداخت» in the finance section, which asks for a tracking code the operator is not
     * holding, because they are looking at the SERVICE.
     *
     * Two buttons, because they answer two different questions. Delete alone is for a service that
     * was never paid for or never worked; delete with money back is for one the customer paid for and
     * is handing back part-used.
     */
    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $order = $this->refundableOrder($account);
        // An order still holding money for this service — a renewal receipt waiting, a paid top-up
        // being built. Deleting the service makes that order fail «account not found» the moment it
        // runs, so the confirm names it and the delete becomes a
        // separate, explicit tap that says what it overrides.
        $inFlight = MoneyInFlight::orderFor($account);
        $confirm = $inFlight !== null
            ? new InlineKeyboardButton('⚠️ با وجود سفارش باز، حذف کن', callback_data: "asvcdelforce:{$account->id}", style: Ui::DESTRUCTIVE)
            : new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "asvcdelok:{$account->id}", style: Ui::DESTRUCTIVE);

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف سرویس',
                Ui::field('📦', 'سرویس', e($account->displayName())),
                Ui::field('🧾', 'پلن', e(self::planLabel($account))),
                Ui::field('🖥', 'پنل', e($account->panel?->name ?? 'بدون پنل (مخزن آماده)')),
                '',
                'سرویس از پنل و از «سرویس‌های من» مشتری حذف می‌شود و کانفیگش از کار می‌افتد. این کار برگشت‌پذیر نیست.',
                '',
                $order !== null
                    ? '💰 این سرویس '.Ui::toman((int) $order->amount).' خریداری شده و پولش برگردانده '
                        .'<b>نمی‌شود</b>. اگر می‌خواهید مبلغ مصرف‌نشده به کیف پول مشتری برگردد، «انصراف» بزنید و '
                        .'«♻️ حذف سرویس + بازگشت مبلغ» را انتخاب کنید.'
                    : '💰 سفارش قابل بازپرداختی پشت این سرویس نیست، پس چیزی برنمی‌گردد.',
                ...($inFlight !== null ? [
                    '',
                    '⚠️ <b>برای این سرویس پول در جریان است:</b> '.e(MoneyInFlight::describe($inFlight)).'.',
                    'با حذف سرویس، آن سفارش دیگر انجام نمی‌شود و باید مبلغش را دستی به مشتری برگردانید. '
                        .'بهتر است اول تکلیف آن سفارش را روشن کنید (رد رسید یا بازپرداخت).',
                ] : []),
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow($confirm)
                ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "asvc:{$account->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * `$force` is the «⚠️ با وجود سفارش باز» button, offered only by a confirm that named the open
     * order. The ordinary confirm asks again here, because it can be tapped on a screen drawn before
     * the receipt arrived — and then it goes back to the confirm, which now says why.
     */
    public function destroy(BotContext $context, int $id, bool $force = false): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $inFlight = MoneyInFlight::orderFor($account);
        if ($inFlight !== null && ! $force) {
            $context->bot->answerCallbackQuery(text: '⚠️ برای این سرویس سفارش پرداخت‌شده‌ای در جریان است؛ پیش از حذف آن را ببینید.', show_alert: true);
            $this->confirmDelete($context, $id);

            return;
        }

        $owner = $account->botUser;
        $name = $account->displayName();
        $userId = (int) $account->bot_user_id;

        $externalId = (string) $account->external_id;
        $onPanel = $this->removeFromPanel($account);
        MoneyInFlight::recordDeletion($account, 'admin', (int) $context->bot->userId(), 'deleted by an admin from the service card', [
            'plan' => self::planLabel($account),
            'refunded' => false,
            // null: nothing of ours on a panel to remove (pool config, adopted account).
            'panel_deleted' => $onPanel,
            'in_flight_order_id' => $inFlight?->id,
            'in_flight_tracking' => $inFlight?->tracking_number,
        ], action: 'service.deleted_by_admin');
        $account->delete();

        // A service vanishing without a word is the shop looking like it lost their money.
        CustomerNotice::tell($context->bot, $owner, "🗑 سرویس «{$name}» حذف شد.\nاگر فکر می‌کنید اشتباهی رخ داده، از «پشتیبانی» به ما بگویید.");

        $context->bot->answerCallbackQuery(text: 'سرویس حذف شد ✅');
        $context->bot->editMessageText(
            text: "🗑 سرویس «{$name}» حذف شد و مشتری هم اطلاع داده شد."
                // Said, not hidden: the client may still be running on the panel with no row left in
                // the bot to find it by — the customer keeps a working config and the panel keeps
                // counting it.
                .($onPanel === false
                    ? "\n\n⚠️ پنل حذف را تأیید نکرد (در دسترس نبود یا خطا داد). اگر کاربر «{$externalId}» هنوز روی پنل هست، آن را دستی حذف کنید."
                    : ''),
            reply_markup: $this->backTo("aussvc:{$userId}", '🔙 بازگشت'),
        );
    }

    /**
     * Delete and give back what the customer has not used — the calculation, before it happens.
     *
     * «مثلاً ده گیگ، بعد پنج گیگش رو استفاده کرده … از مصرفیش کم کنه و خودکار مبلغش رو به کیف پولش
     * اضافه کنه.» ProRata does the arithmetic and shows its working: the operator sees the usage, the
     * remaining days and the resulting figure BEFORE approving it, because a refund is not
     * recallable and «چرا این‌قدر؟» is the first thing the customer will ask.
     */
    public function refundOptions(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $order = $this->refundableOrder($account);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش قابل بازپرداختی پشت این سرویس نیست.', show_alert: true);

            return;
        }

        $split = ProRata::unused($account, $order, adminView: true);
        $paid = (int) $order->amount;
        $blocked = RefundService::partialBlocked($order);
        $inFlight = RefundRequests::inFlight($account, $order);

        // With money in flight there is nothing to confirm yet — see refundAndDelete(). The figure is
        // still shown, so the operator can come back once the open order is settled.
        $kb = new InlineKeyboardMarkup;
        if ($inFlight === null && ! $blocked && $split['refund'] > 0 && $split['refund'] < $paid) {
            $kb->addRow(new InlineKeyboardButton(
                '♻️ بازگشت '.Ui::toman($split['refund']),
                callback_data: "asvcrefok:{$account->id}",
                style: Ui::CONFIRM,
            ));
        }
        if ($inFlight === null) {
            $kb->addRow(new InlineKeyboardButton('💰 بازگشت کل مبلغ ('.Ui::toman($paid).')', callback_data: "asvcreffull:{$account->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "asvc:{$account->id}"));

        $note = match (true) {
            $blocked => '⚠️ این سفارش از اعتبار نمایندگی عبور کرده است، پس فقط بازگشت کل مبلغ '
                .'ممکن است — بازگشت جزئی باید سهم آن‌ها را هم به همان نسبت برگرداند و آن کار جداگانه‌ای است.',
            $split['measured'] === [] => 'ℹ️ این سرویس نه حجم محدودی دارد و نه تاریخ انقضا، پس مصرفش قابل اندازه‌گیری نیست '
                .'و کل مبلغ قابل بازگشت است.',
            $split['refund'] <= 0 => 'ℹ️ این سرویس عملاً کامل مصرف شده، پس سهم مصرف‌نشده صفر است. اگر باز هم می‌خواهید '
                .'پول را برگردانید، «بازگشت کل مبلغ» را بزنید.',
            default => 'ℹ️ مبلغ پیشنهادی = مبلغ پرداختی × سهم مصرف‌نشده. سهم مصرف‌نشده کوچک‌ترین باقی‌ماندهٔ حجم و '
                .'زمان است، چون سرویس با هرکدام که اول تمام شود، تمام می‌شود.',
        };

        $lines = [
            Ui::field('📦', 'سرویس', e($account->displayName())),
            Ui::field('🧾', 'سفارش', e((string) $order->tracking_number).' — '.Ui::toman($paid)
                .($order->type === 'renew' ? ' (تمدید)' : '')),
            '',
            ...$split['lines'],
            Ui::field('💵', 'سهم مصرف‌نشده', Num::persian((string) (int) round($split['fraction'] * 100)).'٪'),
            Ui::field('♻️', 'مبلغ پیشنهادی بازگشت', Ui::toman($split['refund'])),
            '',
            'مبلغ به کیف پول مشتری اضافه می‌شود و سرویس حذف می‌گردد.',
            '',
            $note,
            ...($inFlight !== null ? ['', RefundRequests::inFlightNote($inFlight)] : []),
        ];

        $context->bot->editMessageText(
            text: Ui::screen('♻️ حذف سرویس + بازگشت مبلغ', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Do it: money to the wallet, service gone, both sides told. */
    public function refundAndDelete(BotContext $context, int $id, bool $full): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $order = $this->refundableOrder($account);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش قابل بازپرداختی پشت این سرویس نیست.', show_alert: true);

            return;
        }

        // Money still on its way to this service — a renewal receipt waiting, a paid top-up being
        // built. Deleting the service under it fails that order «account not found»,
        // which the plain delete has refused to do since; a refund deletes the service just the same.
        if (RefundRequests::inFlight($account, $order) !== null) {
            $context->bot->answerCallbackQuery(text: '⚠️ برای این سرویس سفارش پرداخت‌شده‌ای در جریان است؛ اول تکلیف آن را روشن کنید.', show_alert: true);
            $this->refundOptions($context, $id);

            return;
        }

        // Recomputed here rather than carried in the callback data. A figure in a button is a figure
        // from whenever that message was drawn, and this message stays on the operator's phone: the
        // customer can burn the rest of their traffic between the two taps.
        $amount = $full ? null : ProRata::unused($account, $order)['refund'];
        // Used up between the drawing and the tap — see RefundRequestScreen::approveRequest().
        if ($amount !== null && $amount <= 0) {
            $context->bot->answerCallbackQuery(text: 'سرویس در این فاصله کامل مصرف شده و سهم مصرف‌نشده صفر است.', show_alert: true);
            $this->refundOptions($context, $id);

            return;
        }

        $owner = $account->botUser;
        $name = $account->displayName();
        $userId = (int) $account->bot_user_id;

        // RefundService deletes the service itself, and owns the atomic claim that stops a
        // double-tapped button crediting a wallet twice.
        $outcome = app(RefundService::class)->refund($order, true, (int) $context->bot->userId(), $amount);

        if ($outcome === null) {
            $context->bot->answerCallbackQuery(text: 'این سفارش قابل بازپرداخت نیست.', show_alert: true);

            return;
        }

        $dest = $outcome['to_credit'] ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
        $share = $outcome['partial'] ? ' (سهم مصرف‌نشدهٔ سرویس)' : '';
        $claw = RefundService::clawbackNote($outcome);
        CustomerNotice::tell($context->bot, $owner,
            "♻️ سرویس «{$name}» حذف شد و ".Ui::toman($outcome['amount'])." به {$dest} اضافه شد{$share}.".$claw);

        $context->bot->answerCallbackQuery(text: 'انجام شد ✅');
        $context->bot->editMessageText(
            text: '♻️ سرویس «'.$name.'» حذف شد و '.Ui::toman($outcome['amount'])
                .' به '.($outcome['to_credit'] ? 'اعتبار نمایندگی' : 'کیف پول').' مشتری برگشت'
                .($outcome['partial'] ? ' (به‌اندازهٔ سهم مصرف‌نشده).' : ' (کل مبلغ).').$claw
                // Said, not hidden, as destroy() says it: a panel that refused the delete, or an
                // account the bot did not build and only switched off. See RefundService::operatorNotes().
                .RefundService::operatorNotes($outcome['panel_problems']),
            reply_markup: $this->backTo("aussvc:{$userId}", '🔙 بازگشت'),
        );
    }

    /**
     * The order this service's money would come back from, or null.
     *
     * The customer's «درخواست بازگشت وجه» asks the same question, and the two answers must never
     * differ — so this is that rule, not a copy of it. The account's own originating order, or the
     * paid renewal of a service that started free (a trial, a gift, an admin-built service renewed
     * for money); a free service never renewed for money has nothing to give back, and the refund
     * button is not offered on it at all.
     */
    private function refundableOrder(Account $account): ?Order
    {
        return RefundRequests::refundableOrder($account);
    }

    /**
     * Best-effort removal from the panel, before the local row goes.
     *
     * The order matters and is the same lesson RefundService::settleService() records: several
     * adapters throw for an account the panel no longer has, which is the ordinary case when an
     * operator has already tidied up by hand. A throw must not stop the local delete, or the shop is
     * told the service is gone while the customer keeps a dead row in «سرویس‌های من».
     *
     * Returns whether the panel confirmed it — true, false when it refused or could not be reached
     * (the caller says so), null when there was nothing of the bot's there to remove.
     */
    private function removeFromPanel(Account $account): ?bool
    {
        if (! $account->panel || ! $account->builtByBot()) {
            return null;
        }

        try {
            // Adopted accounts are left on the panel — see Account::builtByBot(). The row goes
            // either way, which is the seller's own decision; the account on THEIR panel, which the
            // bot never created, is not the bot's to remove even when asked to remove the service.
            return $account->deleteOnPanel();
        } catch (Throwable $e) {
            report($e);
            PanelLeftovers::remember($account, 'admin', $e);

            return false;
        }
    }

    public function confirmRenew(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $plan = $account->currentPlan();
        if (! $account->panel || ! $plan) {
            $context->bot->answerCallbackQuery(
                text: 'این سرویس پلنی ندارد که بتوان از روی آن تمدید کرد (مخزن آماده یا '.CustomServiceName::of($context->tenant).').',
                show_alert: true,
            );

            return;
        }

        $mode = RenewMode::forAccount($account);

        $context->bot->editMessageText(
            text: Ui::screen('🔁 تمدید سرویس',
                Ui::field('📦', 'سرویس', e($account->displayName())),
                Ui::field('🧾', 'پلن', e((string) $plan->name)),
                Ui::field('📅', 'انقضای فعلی', Jalali::date($account->expires_at, 'نامحدود')),
                Ui::field('♻️', 'حالت تمدید این پنل', RenewMode::label($mode)),
                '',
                RenewMode::help($mode),
                '',
                '💰 این تمدید رایگان است و از مشتری چیزی کسر نمی‌شود؛ در سوابق به‌عنوان سفارش صفر تومانی ثبت می‌شود '
                    .'و در درآمد فروشگاه حساب نمی‌گردد.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، تمدید کن', callback_data: "asvcrenewgo:{$account->id}", style: Ui::CONFIRM))
                ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "asvc:{$account->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function renew(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->find($context, $id);
        if (! $account) {
            return;
        }

        $plan = $account->currentPlan();
        if (! $account->panel || ! $plan) {
            $context->bot->answerCallbackQuery(text: 'این سرویس قابل تمدید نیست.', show_alert: true);

            return;
        }

        $result = self::renewFor($context->tenant, (int) $context->bot->userId(), $account, $plan);
        if ($result['error'] !== null) {
            $context->bot->answerCallbackQuery(text: $result['error'], show_alert: true);

            return;
        }
        $order = $result['order'];

        $context->bot->answerCallbackQuery(text: 'تمدید در حال انجام است ✅');
        $context->bot->editMessageText(
            text: Ui::screen('🔁 تمدید ثبت شد',
                Ui::field('📦', 'سرویس', e($account->displayName())),
                Ui::field('🏷', 'کد پیگیری', '<code>'.e((string) $order->tracking_number).'</code>'),
                '',
                'تمدید در صف انجام است. پس از اعمال روی پنل، نتیجه برای مشتری ارسال می‌شود.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('📦 سرویس', callback_data: "asvc:{$account->id}"))
                ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "aussvc:{$account->bot_user_id}")),
            parse_mode: 'HTML',
        );
    }

    /**
     * The guarded free renewal, chat-free: the bot's «✅ بله، تمدید کن» calls it. At most one renewal at a time per service — a double tap, or a second admin on the
     * same confirm, used to mint a second free period.
     *
     * @return array{order: Order|null, error: string|null}
     */
    public static function renewFor(Tenant $tenant, int $actorId, Account $account, Plan $plan): array
    {
        // Free or not, a renewal the panel cannot apply (FixedTerms::renewalRefusal) would only end in
        // an «active» order on a service that did not change.
        if (($why = FixedTerms::renewalRefusal($account, $plan)) !== null) {
            return ['order' => null, 'error' => $why];
        }

        $lock = Cache::lock("asvcrenew:{$account->id}", 15);
        if (! $lock->get()) {
            return ['order' => null, 'error' => 'تمدید این سرویس همین الان در حال ثبت است.'];
        }

        try {
            // The queued order is the evidence (it stays `paid` until the job applies it); the lock
            // covers two taps landing together, before either order exists.
            $queued = $account->pendingRenewal();
            if ($queued !== null) {
                return ['order' => null, 'error' => 'یک تمدید برای این سرویس در صف است یا هنوز اعمال نشده (کد '.$queued->tracking_number.')؛ پس از اعمال یا بازپرداخت آن، در صورت نیاز دوباره تمدید کنید.'];
            }

            return ['order' => self::queueRenewal($tenant, $actorId, $account, $plan), 'error' => null];
        } finally {
            $lock->release();
        }
    }

    /** The free renewal order, audited and queued. */
    private static function queueRenewal(Tenant $tenant, int $actorId, Account $account, Plan $plan): Order
    {
        // A zero-amount PAID order, which is the shape the system already uses for everything it
        // delivers without taking money (gifts, trials, family children). `scopeSales` excludes it
        // from revenue by construction, so a support renewal cannot inflate the shop's own figures.
        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $account->bot_user_id,
            'plan_id' => $plan->id,
            'type' => 'renew',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => [
                'account_id' => $account->id,
                'location_id' => $account->location_id,
                // Who did it, so the sale notification and the order history both say «by an admin»
                // rather than looking like a renewal the customer bought.
                'admin_renew' => $actorId,
            ],
        ]);

        AuditLog::record($tenant->id, 'service.renewed_by_admin', $actorId, $account, [
            'order' => $order->tracking_number,
            'plan' => $plan->name,
            'mode' => RenewMode::forAccount($account),
        ]);

        // Queued, like every other provisioning path: the panel call can be slow or fail, and the
        // job already owns the retry, the failure alert and the customer's delivery message.
        ProvisionAccountJob::dispatch($order->id);

        return $order;
    }
}
