<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\MassWalletCreditJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\BulkWalletRun;
use App\Support\Num;
use App\Support\Segment;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «💸 افزایش و کاهش گروهی کیف پول» — raising or lowering every wallet in a segment at once.
 *
 * The wallet twin of the bulk service gift, and the more dangerous of the two: this is money, it is
 * spendable immediately, and there is no taking an increase back once a customer has used it. So the
 * wizard is four short steps — direction, group, amount, then a confirmation that states the group,
 * the headcount and the total — and each of them is cancelable.
 *
 * ── Increase and decrease are the same wizard ────────────────────────────────────────────────
 *
 * «➕ افزایش» adds the amount to every customer in the group. «➖ کاهش» takes the same amount from
 * each, but never below zero: a wallet holding less loses only what it holds, an empty one is left
 * alone, and a reseller's wallet — their working float — is never touched. The confirmation of a
 * decrease says how many customers lose all of it, how many only part, how many are skipped and the
 * exact total, because «how much will this really take» is the one question the admin cannot answer
 * from the amount alone.
 *
 * The amount is parsed rather than cast — «۵۰۰۰۰» from a Persian keyboard must not become zero, and
 * zero here is not an error the operator would notice until the credits did not arrive. The sign is
 * chosen with the direction button and never typed: a «-» in the amount is refused rather than read
 * as a double negative.
 */
class MassCreditScreen extends BotScreen
{
    /** The groups a wallet run can address (a decrease leaves out «🤝 نمایندگان»). */
    private const SEGMENTS = ['all', 'active', 'noactive', 'lapsed', 'reseller'];

    /** The ceiling for one amount — a pasted card number must not become a mass credit. */
    private const MAX_AMOUNT = 100_000_000_000;

    /** Step 1 — raise or lower. */
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->forget($context->user());

        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('➕ افزایش موجودی', callback_data: 'mcdir:inc'),
                new InlineKeyboardButton('➖ کاهش موجودی', callback_data: 'mcdir:dec'),
            )
            // The way back from a credit handed out too widely — see MassZeroScreen.
            ->addRow(new InlineKeyboardButton('🗑 صفر کردن همگانی کیف پول', callback_data: 'mzeroask'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:money'));

        $context->bot->editMessageText(
            text: Ui::screen('💸 افزایش و کاهش گروهی کیف پول (۱ از ۴)',
                '➕ افزایش: همان مبلغ به کیف پول هر کاربرِ یک گروه اضافه می‌شود.',
                '➖ کاهش: همان مبلغ از کیف پول هر کاربر کم می‌شود، ولی هیچ کیف پولی منفی نمی‌شود؛ کیف پول کم‌موجودی فقط همان‌قدر که دارد از دست می‌دهد و کیف پول خالی دست نمی‌خورد.',
                '',
                'کدام را می‌خواهید؟',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 2 — the group. */
    public function direction(BotContext $context, string $dir): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($dir, ['inc', 'dec'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $this->remember($admin, ['dir' => $dir]);

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('👥 همه کاربران', callback_data: 'mcredit:all'))
            ->addRow(
                new InlineKeyboardButton('🟢 دارای سرویس فعال', callback_data: 'mcredit:active'),
                new InlineKeyboardButton('⚪️ بدون سرویس فعال', callback_data: 'mcredit:noactive'),
            )
            ->addRow(new InlineKeyboardButton('↩️ خریداران قبلی بدون سرویس فعال', callback_data: 'mcredit:lapsed'));
        if ($dir === 'inc') {
            // A decrease never touches a reseller's wallet, so the group is not offered there.
            $kb->addRow(new InlineKeyboardButton('🤝 نمایندگان', callback_data: 'mcredit:reseller'));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:masscredit'));

        $context->bot->editMessageText(
            text: Ui::screen('💸 '.self::dirTitle($dir).' (۲ از ۴)',
                $dir === 'dec'
                    ? 'نمایندگان و کاربران مسدود شامل کاهش نمی‌شوند.'
                    : 'کاربران مسدود شامل افزایش نمی‌شوند.',
                '',
                'گروه هدف را انتخاب کنید:',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 3 — the amount. */
    public function askAmount(BotContext $context, string $seg): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $admin = $context->user();
        $dir = $this->directionOf($admin);
        if (! in_array($seg, self::SEGMENTS, true) || ($dir === 'dec' && $seg === 'reseller')) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->remember($admin, ['dir' => $dir, 'seg' => $seg]);
        $this->ask(
            $context, $admin, "masscredit:{$seg}",
            '💸 '.self::dirTitle($dir).' — «'.Segment::label($seg).'»'."\n\n"
                .($dir === 'dec'
                    ? 'چند تومان از کیف پول هر کاربر کم شود؟ فقط عدد، بدون علامت منفی:'
                    : 'چند تومان به کیف پول هر کاربر اضافه شود؟ فقط عدد:'),
            step: 3, total: 4, edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Typed amount → a confirmation that states exactly what will happen, to how many people. */
    public function saveAmount(BotContext $context, BotUser $admin, string $seg, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $dir = $this->directionOf($admin);
        if (! in_array($seg, self::SEGMENTS, true) || ($dir === 'dec' && $seg === 'reseller')) {
            $context->bot->sendMessage(text: 'اطلاعات ناقص است. دوباره از ابتدا شروع کنید.', reply_markup: $this->backTo('admin:masscredit', '🔙 بازگشت'));

            return;
        }

        if (Num::isNegative($value)) {
            $this->reask($context, $admin, "masscredit:{$seg}", '❌ علامت منفی نگذارید؛ افزایش یا کاهش را همان دکمهٔ قبلی تعیین کرد. فقط مبلغ را بفرستید:');

            return;
        }
        $digits = ltrim((string) Num::intOrNull($value), '0');
        // Past 18 digits `(int)` saturates to PHP_INT_MAX — a pasted card number became a mass credit
        // of nine quintillion on the confirm card. Refused like any other non-amount, as «💰 کیف پول» does.
        $amount = strlen($digits) > 18 ? 0 : (int) $digits;
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            $this->reask($context, $admin, "masscredit:{$seg}", '❌ مبلغ نامعتبر است. یک مبلغ بزرگ‌تر از صفر به تومان بفرستید:');

            return;
        }

        $this->remember($admin, ['dir' => $dir, 'seg' => $seg, 'amount' => $amount]);
        $signed = $dir === 'dec' ? -$amount : $amount;

        if ($dir === 'dec') {
            $f = MassWalletCreditJob::decreaseFigures($context->tenant, $seg, $amount);
            if ($f['full'] + $f['partial'] === 0) {
                $context->bot->sendMessage(
                    text: Ui::screen('💸 کاهش گروهی کیف پول',
                        Ui::field('👥', 'گروه', Segment::label($seg)),
                        '',
                        'در این گروه کسی موجودی کیف پول ندارد؛ چیزی برای کاهش نیست.',
                    ),
                    reply_markup: $this->backTo('admin:masscredit', '🔙 بازگشت'),
                );

                return;
            }
            $lines = [
                Ui::field('➖', 'عملیات', 'کاهش موجودی'),
                Ui::field('👥', 'گروه', Segment::label($seg)),
                Ui::field('💵', 'مبلغ برای هر کاربر', Ui::toman($amount)),
                '',
                Ui::field('🧮', 'اعضای گروه', number_format($f['members']).' نفر'),
                Ui::field('✅', 'کاهش کامل', number_format($f['full']).' نفر'),
                Ui::field('✂️', 'کاهش ناقص (موجودی کمتر از مبلغ)', number_format($f['partial']).' نفر'),
                Ui::field('⏭', 'ردشده (کیف پول خالی)', number_format($f['skipped']).' نفر'),
                Ui::field('💰', 'جمع کل کسرشده', Ui::toman($f['total'])),
                '',
                'ℹ️ هر کاربر فقط تا صفر کم می‌شود؛ نماینده‌ها و کاربران مسدود کنار گذاشته می‌شوند و کسی که وسط «🧩 پرداخت ترکیبی» است هم دست نمی‌خورد.',
                '⚠️ برگرداندن این کار خودکار نیست؛ پول کسرشده فقط با شارژ دستی برمی‌گردد.',
            ];
            $title = '💸 تأیید کاهش گروهی (۴ از ۴)';
        } else {
            $count = Segment::users($context->tenant, $seg)->count();
            $lines = [
                Ui::field('➕', 'عملیات', 'افزایش موجودی'),
                Ui::field('👥', 'گروه', Segment::label($seg).' ('.number_format($count).' نفر)'),
                Ui::field('💵', 'مبلغ برای هر کاربر', Ui::toman($amount)),
                Ui::field('💰', 'جمع کل', Ui::toman($amount * $count)),
                '',
                'ℹ️ این مبلغ بلافاصله به کیف پول هر کاربر افزوده می‌شود و قابل خرج‌کردن است.',
            ];
            $title = '💸 تأیید افزایش گروهی (۴ از ۴)';
        }

        $lines[] = '';
        $lines[] = 'به کاربران خبر بدهیم؟';
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('🔔 اجرا و به کاربران خبر بده', callback_data: "mcgo:{$seg}:{$signed}:1", style: Ui::CONFIRM))
            ->addRow(new InlineKeyboardButton('🔕 اجرا، بدون پیام', callback_data: "mcgo:{$seg}:{$signed}:0"))
            ->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: 'admin:masscredit'));

        $context->bot->sendMessage(text: Ui::screen($title, ...$lines), reply_markup: $kb);
    }

    /** Confirmed — one run per confirmation, one run per shop at a time. */
    public function confirm(BotContext $context, string $seg, int $amount, bool $notify = true): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($seg, self::SEGMENTS, true) || $amount === 0 || ($amount < 0 && $seg === 'reseller')) {
            $context->bot->answerCallbackQuery();

            return;
        }

        // One confirmation message is one run: a second tap landing before the first job starts would dispatch another
        // batch, and the per-batch ledger marker would then change every customer twice. Claimed before anything is
        // dispatched. A deliberate re-run comes from a fresh confirmation; finishing a broken one is resume().
        $claim = 'mcredit:confirm:'.$context->tenant->id.':'.(int) $context->bot->chatId().':'.(int) $context->bot->messageId();
        if (! Cache::add($claim, true, now()->addHours(6))) {
            $context->bot->answerCallbackQuery(text: 'این عملیات قبلاً با همین تأیید آغاز شده است.', show_alert: true);

            return;
        }

        $debit = $amount < 0;
        // Emptied since the confirmation (or a stale card): nothing to run, so nothing audited or queued.
        if ($debit && MassWalletCreditJob::decreaseTargets($context->tenant, $seg)->doesntExist()) {
            Cache::forget($claim);
            $context->bot->answerCallbackQuery(text: 'در این گروه کسی موجودی کیف پول ندارد.', show_alert: true);
            $this->index($context);

            return;
        }

        $batch = (string) Str::uuid();
        // One bulk wallet run per shop at a time — see BulkWalletRun. Refused, the claim is let go so the
        // same confirmation can be tapped again once the other run has reported.
        if (! BulkWalletRun::start($context->tenant->id, $debit ? BulkWalletRun::DEBIT : BulkWalletRun::CREDIT, $batch)) {
            Cache::forget($claim);
            $context->bot->answerCallbackQuery(text: BulkWalletRun::busyMessage(BulkWalletRun::running($context->tenant->id) ?? []), show_alert: true);

            return;
        }

        $this->forget($context->user());
        $detail = ['segment' => $seg, 'amount' => abs($amount), 'notify' => $notify, 'batch' => $batch];
        if ($debit) {
            $f = MassWalletCreditJob::decreaseFigures($context->tenant, $seg, abs($amount));
            $detail += ['users' => $f['full'] + $f['partial'], 'partial' => $f['partial'], 'skipped' => $f['skipped'], 'total' => $f['total']];
        }
        // Written before the dispatch, with the figures as the admin confirmed them: the job may run
        // (and change these wallets) before this line would otherwise be reached.
        AuditLog::record($context->tenant->id, $debit ? 'wallet.mass_debit' : 'wallet.mass_credit', (int) $context->bot->userId(), $context->tenant, $detail);
        MassWalletCreditJob::dispatch($context->tenant->id, $seg, $amount, (int) $context->bot->userId(), $batch, null, $notify);

        $context->bot->editMessageText(
            text: '⏳ '.($debit ? 'کاهش' : 'افزایش').' گروهی کیف پول آغاز شد. پس از پایان، گزارش نتیجه برای شما ارسال می‌شود.',
            reply_markup: AdminNav::toRoot(),
        );
        $context->bot->answerCallbackQuery();
    }

    /** «🔁 ادامه برای بقیه» of a run that did not reach everybody: the same batch, so whoever was reached is skipped. */
    public function resume(BotContext $context, string $batch): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $left = MassWalletCreditJob::unfinished($context->tenant->id, $batch);
        if ($left === null) {
            $context->bot->answerCallbackQuery(text: 'این عملیات قبلاً ادامه داده شده یا بیش از یک روز از آن گذشته است.', show_alert: true);

            return;
        }
        if (! BulkWalletRun::start($context->tenant->id, $left['amount'] < 0 ? BulkWalletRun::DEBIT : BulkWalletRun::CREDIT, $batch)) {
            $context->bot->answerCallbackQuery(text: BulkWalletRun::busyMessage(BulkWalletRun::running($context->tenant->id) ?? []), show_alert: true);

            return;
        }
        MassWalletCreditJob::continued($context->tenant->id, $batch);
        AuditLog::record($context->tenant->id, $left['amount'] < 0 ? 'wallet.mass_debit' : 'wallet.mass_credit', (int) $context->bot->userId(), $context->tenant, ['segment' => $left['segment'], 'amount' => abs($left['amount']), 'batch' => $batch, 'continued' => true]);
        MassWalletCreditJob::dispatch($context->tenant->id, $left['segment'], $left['amount'], (int) $context->bot->userId(), $batch, null, $left['notify']);
        $context->bot->answerCallbackQuery(text: '⏳ ادامهٔ عملیات آغاز شد؛ نتیجه برایتان ارسال می‌شود.', show_alert: true);
    }

    private static function dirTitle(string $dir): string
    {
        return $dir === 'dec' ? 'کاهش گروهی کیف پول' : 'افزایش گروهی کیف پول';
    }

    /** The direction chosen on step 1; an old message that skipped it is an increase, as it always was. */
    private function directionOf(BotUser $admin): string
    {
        return ($admin->meta['masswallet_wizard']['dir'] ?? 'inc') === 'dec' ? 'dec' : 'inc';
    }

    /** @param array<string, mixed> $data */
    private function remember(BotUser $admin, array $data): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'masswallet_wizard' => $data])]);
    }

    private function forget(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        unset($meta['masswallet_wizard']);
        $meta['awaiting'] = null;
        $admin->update(['meta' => $meta]);
    }
}
