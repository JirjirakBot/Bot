<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\MassWalletZeroJob;
use App\Models\AuditLog;
use App\Support\BulkWalletRun;
use App\Support\Segment;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🗑 صفر کردن همگانی کیف پول» — every wallet in a segment taken back to 0, from «💸 افزایش و کاهش گروهی کیف پول».
 *
 * The bulk twin of the user card's «🗑 صفر کردن کیف پول», for a shop that handed out credit in bulk
 * and wants it back in bulk: one shop held 313 million Toman across 5,306 of its 5,504 customers —
 * two months of mass credits on top of the balances moved in from its previous bot. The danger in that is the opposite of a mass credit's: some of those
 * wallets also hold money the customer PAID, and a zero takes it with the gift. So the first screen
 * says how many wallets may hold the customer's own money — paid in here, or moved in from another
 * bot with no record of where it came from — and offers to leave those alone (see
 * MassWalletZeroJob::targets()); the second states the headcount and the total and asks whether
 * anyone is told. Two taps apart, each with its own figures, before anything moves.
 *
 * Segments are the mass credit's minus «🤝 نمایندگان»: a reseller's wallet is their working float,
 * not a gift to take back in bulk — the user card does one at a time.
 */
class MassZeroScreen extends BotScreen
{
    private const SEGMENTS = ['all', 'active', 'noactive', 'lapsed'];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('👥 همه کاربران', callback_data: 'mzeroseg:all'))
            ->addRow(
                InlineKeyboardButton::make('🟢 دارای سرویس فعال', callback_data: 'mzeroseg:active'),
                InlineKeyboardButton::make('⚪️ بدون سرویس فعال', callback_data: 'mzeroseg:noactive'),
            )
            ->addRow(InlineKeyboardButton::make('↩️ خریداران قبلی بدون سرویس فعال', callback_data: 'mzeroseg:lapsed'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:masscredit'));
        $context->bot->editMessageText(
            text: Ui::screen('🗑 صفر کردن همگانی کیف پول',
                'موجودی کیف پول همهٔ کاربرانِ یک گروه صفر می‌شود؛ هر کیف پول با یک ردیف «تعدیل / انتقال» در گردش کیف پولش.',
                'کاربران مسدود و نماینده‌ها جزو این کار نیستند؛ برای آن‌ها از کارت همان کاربر استفاده کنید.',
                '',
                'گروه هدف را انتخاب کنید:',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 1 of 2: the segment's figures, and whether wallets holding the customer's own money are spared. */
    public function scope(BotContext $context, string $seg): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($seg, self::SEGMENTS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        [$allCount, $allSum] = MassWalletZeroJob::figures($context->tenant, $seg, 'all');
        [$giftCount, $giftSum] = MassWalletZeroJob::figures($context->tenant, $seg, 'gift');
        $ownCount = $allCount - $giftCount;

        $kb = InlineKeyboardMarkup::make();
        $lines = [
            Ui::field('👥', 'گروه', Segment::label($seg)),
            Ui::field('👛', 'دارای موجودی', number_format($allCount).' نفر · جمع '.Ui::toman($allSum)),
        ];

        if ($allCount === 0) {
            $lines[] = '';
            $lines[] = 'در این گروه کسی موجودی کیف پول ندارد؛ چیزی برای صفر کردن نیست.';
        } else {
            if ($ownCount > 0) {
                $lines[] = '';
                $lines[] = '💳 در کیف پول '.number_format($ownCount).' نفر از این‌ها (جمع موجودی '.Ui::toman($allSum - $giftSum).') '
                    .'پولی هست که هدیهٔ فروشگاه نبوده یا معلوم نیست از کجا آمده: شارژ، بازپرداخت، انتقال از کاربر دیگر، '
                    .'افزایش دستی اعتبار، کد هدیه یا موجودی منتقل‌شده از ربات قبلی. ممکن است بخشی از آن پول خودشان باشد.';
                if ($giftCount > 0) {
                    $kb->addRow(InlineKeyboardButton::make('🎁 فقط موجودیِ هدیه ('.number_format($giftCount).' نفر)', callback_data: "mzeroscope:{$seg}:gift"));
                }
            }
            $kb->addRow(InlineKeyboardButton::make('👥 همهٔ دارای موجودی ('.number_format($allCount).' نفر)', callback_data: "mzeroscope:{$seg}:all"));
            $lines[] = '';
            $lines[] = 'کیف پول کدام کاربران صفر شود؟';
        }
        $kb->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'mzeroask'));

        $context->bot->editMessageText(text: Ui::screen('🗑 صفر کردن همگانی کیف پول (۱ از ۲)', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /** Step 2 of 2: the headcount and total of exactly this run, and whether the customers are told. */
    public function confirm(BotContext $context, string $seg, string $scope): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($seg, self::SEGMENTS, true) || ! in_array($scope, MassWalletZeroJob::SCOPES, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        [$count, $sum] = MassWalletZeroJob::figures($context->tenant, $seg, $scope);
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: 'در این گروه کسی موجودی کیف پول ندارد.', show_alert: true);
            $this->scope($context, $seg);

            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔕 صفر کن، بدون پیام', callback_data: "mzerogo:{$seg}:{$scope}:0"))
            ->addRow(InlineKeyboardButton::make('🔔 صفر کن و به کاربران خبر بده', callback_data: "mzerogo:{$seg}:{$scope}:1"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "mzeroseg:{$seg}"));

        $context->bot->editMessageText(
            text: Ui::screen('🗑 تأیید صفر کردن همگانی (۲ از ۲)',
                Ui::field('👥', 'گروه', Segment::label($seg)),
                Ui::field('🎯', 'دامنه', self::scopeLabel($scope)),
                Ui::field('👛', 'کیف پول‌ها', '<b>'.number_format($count).' نفر</b>'),
                Ui::field('💰', 'جمع موجودی', '<b>'.Ui::toman($sum).'</b>'),
                '',
                'ℹ️ هر کیف پول با موجودیِ همان لحظهٔ اجرا صفر می‌شود و یک ردیف «تعدیل / انتقال» در گردش کیف پولش ثبت می‌شود. '
                    .'کسانی که وسط «🧩 پرداخت ترکیبی» هستند کنار گذاشته می‌شوند.',
                '⚠️ برگرداندن این کار خودکار نیست؛ پول کسرشده فقط با شارژ دستی برمی‌گردد.',
                '',
                '<b>به کاربران خبر بدهیم؟</b>',
                '🔕 بدون پیام: کسی پیامی نمی‌گیرد.',
                '🔔 با پیام: به هر نفر پیام «موجودی کیف پول شما صفر شد» با مبلغ کسرشده می‌رود (جز کسانی که ربات را بلاک کرده‌اند).',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function run(BotContext $context, string $seg, string $scope, bool $notify): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($seg, self::SEGMENTS, true) || ! in_array($scope, MassWalletZeroJob::SCOPES, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        // One confirmation message is one run — the double-tap guard MassCreditScreen::confirm keeps.
        $claim = 'mzero:confirm:'.$context->tenant->id.':'.(int) $context->bot->chatId().':'.(int) $context->bot->messageId();
        if (! Cache::add($claim, true, now()->addHours(6))) {
            $context->bot->answerCallbackQuery(text: 'این عملیات قبلاً با همین تأیید آغاز شده است.', show_alert: true);

            return;
        }

        // Emptied since step 2 (or a stale confirmation): nothing to run, so nothing audited or queued.
        [$count, $sum] = MassWalletZeroJob::figures($context->tenant, $seg, $scope);
        if ($count === 0) {
            Cache::forget($claim);
            $context->bot->answerCallbackQuery(text: 'در این گروه کسی موجودی کیف پول ندارد.', show_alert: true);
            $this->scope($context, $seg);

            return;
        }

        // One bulk wallet run per shop at a time — see BulkWalletRun.
        $batch = (string) Str::uuid();
        if (! BulkWalletRun::start($context->tenant->id, BulkWalletRun::ZERO, $batch)) {
            Cache::forget($claim);
            $context->bot->answerCallbackQuery(text: BulkWalletRun::busyMessage(BulkWalletRun::running($context->tenant->id) ?? []), show_alert: true);

            return;
        }

        // Written before the dispatch, with the figures as the admin confirmed them: the job may run
        // (and empty these wallets) before this line would otherwise be reached. The batch id is in
        // the meta of every ledger row the run writes (`mass_zero`), so the audit line leads to them.
        AuditLog::record($context->tenant->id, 'wallet.mass_zero', (int) $context->bot->userId(), $context->tenant, [
            'segment' => $seg,
            'scope' => $scope,
            'notify' => $notify,
            'batch' => $batch,
            'users' => $count,
            'total' => $sum,
        ]);
        MassWalletZeroJob::dispatch($context->tenant->id, $seg, $scope, $notify, (int) $context->bot->userId(), $batch);
        $context->bot->editMessageText(
            text: '⏳ صفر کردن همگانی کیف پول آغاز شد. پس از پایان، گزارش نتیجه برای شما ارسال می‌شود.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:masscredit')),
        );
        $context->bot->answerCallbackQuery();
    }

    private static function scopeLabel(string $scope): string
    {
        return $scope === 'gift'
            ? 'فقط کسانی که کل موجودی‌شان هدیهٔ فروشگاه است (شارژ همگانی، هدیهٔ عضویت، قرعه‌کشی، پاداش دعوت، کش‌بک)'
            : 'همهٔ دارای موجودی';
    }
}
