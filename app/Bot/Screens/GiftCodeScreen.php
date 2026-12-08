<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\GiftCode;
use App\Services\WalletService;
use App\Support\AdminNav;
use App\Support\BotText;
use App\Support\CopyButton;
use App\Support\GiftClaim;
use App\Support\GiftCodeAdmin;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PromoCode;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Wallet credit as a code somebody types in — both sides of it.
 *
 * A seller creates a code worth N toman with a ceiling on uses; a customer redeems it into their
 * wallet. Both halves live here because they are one object seen twice, and splitting them would put
 * the redemption rules in a different file from the thing that sets them.
 *
 * ── One redemption per person, enforced where it matters ────────────────────────────────────
 *
 * A code is credited inside a transaction that claims the redemption row first, so the same customer
 * tapping twice, or two devices racing, cannot double it. Checking «has this person redeemed» and
 * then crediting would be correct in a test and wrong under any real concurrency — and this is money.
 *
 * A redeem attempt on a spent or unknown code says which it was. «Invalid» for both would leave a
 * customer holding a valid code they mistyped with no idea it was the typing.
 */
class GiftCodeScreen extends BotScreen
{
    /** Code → amount → cap. */
    private const STEPS = 3;

    private const AMOUNT_HINT = '❌ مبلغ را به تومان و با رقم بفرستید — بیشتر از صفر، مثلاً 50000:';

    /**
     * A gift amount as typed — whole toman, more than zero — or null.
     *
     * A zero-toman code is a use spent on «۰ تومان به کیف پول شما اضافه شد»; «-5000» used to be read as
     * 5000 and «۵۰ هزار» as fifty toman. Each is refused and asked again.
     */
    private static function amountOf(string $typed): ?int
    {
        $amount = Num::whole($typed);

        return $amount !== null && $amount > 0 && $amount <= PromoCode::MAX_TOMAN ? $amount : null;
    }

    /** A cap as typed — «۰» unlimited — or null for anything that is not one plain whole number. */
    private static function capOf(string $typed): ?int
    {
        $cap = Num::whole($typed);

        return $cap !== null && $cap <= PromoCode::MAX_USES ? $cap : null;
    }

    public function redeemPrompt(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'menu:wallet')) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'gift'])]);
        $giftText = BotText::get($context->tenant, 'gift_prompt');
        $context->bot->editMessageText(text: $giftText, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function redeem(BotContext $context, BotUser $user, string $code): void
    {
        // Guessing is stopped before the lookup: a wrong code is a free try at the shop's money.
        if (GiftClaim::guessingBlocked($this->source($context), $user)) {
            $context->bot->sendMessage(text: GiftClaim::BLOCKED_TEXT, reply_markup: $this->backTo('menu:wallet', '🔙 بازگشت'));

            return;
        }

        // As typed, then canonical — Persian digits and a pasted direction mark included (GiftClaim::find).
        $gift = GiftClaim::find($this->source($context), $code);

        if (! $gift) {
            GiftClaim::recordMiss($this->source($context), $user);
            // A mistyped code is the common case, so stay in the step and let them fix it in place
            // rather than sending them back through the wallet menu to start the flow again.
            $this->wizard->arm($user, 'gift');
            $context->bot->sendMessage(text: '❌ این کد معتبر نیست یا مهلتش تمام شده. اگر اشتباه تایپ شده، دوباره بفرستید:', reply_markup: $this->cancelRow(false));

            return;
        }

        // The code itself is real but spent — retrying the SAME code cannot help, so end the step
        // with a way out instead of leaving the user on a message with no buttons at all.
        $walletBack = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:wallet'),
        );

        // Claim a slot atomically — one use per PERSON across the shop family, then the row lock and
        // the unique index for the concurrent cases. Shared with the mini app's redeem, which held a
        // copy of the transaction; see GiftClaim. The credit rides INSIDE the claim: credited after a
        // committed claim, a credit that threw spent the person's one use on nothing.
        // What was actually credited — the locked row's amount, not the one read before the lock, which
        // an admin editing the code in between would have made the wrong figure to announce.
        $credited = 0;
        try {
            $result = GiftClaim::claim($gift, $user, $this->source($context), function (GiftCode $locked) use ($user, $code, &$credited): void {
                $credited = (int) $locked->amount;
                app(WalletService::class)->credit($user, $credited, 'topup', "Gift {$code}");
            });
        } catch (Throwable $e) {
            report($e);
            $context->bot->sendMessage(text: '❌ ثبت این کد هدیه الان ممکن نشد و کد شما مصرف نشد. کمی بعد دوباره امتحان کنید.', reply_markup: $walletBack);

            return;
        }
        if ($result === GiftClaim::FULL) {
            $context->bot->sendMessage(text: '❌ ظرفیت این کد هدیه تکمیل شده است.', reply_markup: $walletBack);

            return;
        }
        if ($result === GiftClaim::USED) {
            $context->bot->sendMessage(text: '❌ شما قبلاً از این کد استفاده کرده‌اید. هر کد هدیه برای هر نفر فقط یک بار قابل استفاده است.', reply_markup: $walletBack);

            return;
        }

        $context->bot->sendMessage(
            text: '🎉 کد هدیه اعمال شد! '.number_format($credited)." تومان به کیف پول شما اضافه شد.\nموجودی جدید: ".number_format($user->fresh()->wallet_balance).' تومان',
            reply_markup: $walletBack,
        );
    }

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $total = GiftCode::where('tenant_id', $context->tenant->id)->count();
        $page = Pager::clamp($page, $total);
        $codes = GiftCode::where('tenant_id', $context->tenant->id)->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('➕ ساخت کد جدید', callback_data: 'giftnew'));
        foreach ($codes as $g) {
            $mark = $g->is_active ? '🟢' : '🔴';
            $what = '💰 '.number_format($g->amount).' ت';
            $kb->addRow(InlineKeyboardButton::make(Ui::label("{$mark} {$g->code} · {$what} · {$g->used_count}/".($g->max_uses ?? '∞'), 60), callback_data: "gift:{$g->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "giftpage:{$pg}");
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(text: "🎁 مدیریت کدهای هدیه\n━━━━━━━━━━━━━━\n📄 ".Pager::label($total, $page)."\nبرای مدیریت روی هر کد بزنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gift_wizard' => []])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'giftcode', "🎁 ساخت کد هدیه\n━━━━━━━━━━━━━━\nکد هدیه را بفرستید (مثال: WELCOME):", 1, self::STEPS, edit: true);
    }

    /**
     * Step 1 — the code, canonicalised and refused if the shop already has one by that name.
     *
     * saveMaxUses() writes with `updateOrCreate`, so re-using a name did not create a code: it
     * REPLACED the amount and the cap of a code already in circulation, kept its `used_count`, and
     * said «✅ ساخته شد». This is the wallet-crediting one, so the failure is somebody holding a
     * «50٬000 toman» code that is now worth whatever the seller typed the second time.
     */
    public function saveCode(BotContext $context, BotUser $admin, string $code): void
    {
        if (! $this->answeredByOwner($context, $admin, 'marketing')) {
            return;
        }

        $code = PromoCode::canonical($code);
        if ($code === null) {
            $this->reask($context, $admin, 'giftcode',
                '❌ کد نامعتبر است. فقط حروف انگلیسی، عدد، «_» و «-» — دست‌کم دو نویسه. دوباره بفرستید:');

            return;
        }

        if (PromoCode::clash(GiftCode::where('tenant_id', $context->tenant->id), $code)) {
            $this->reask($context, $admin, 'giftcode',
                "❌ کد هدیهٔ «{$code}» از قبل وجود دارد.\n"
                    .'یک کد دیگر بفرستید — یا برای تغییر مبلغش، از فهرست کدهای هدیه بازش کنید.');

            return;
        }

        // The code waits in the wizard bag; the amount is the next question.
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gift_wizard' => ['code' => $code]])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'giftamount', "🎁 ساخت کد هدیه\nکد: {$code}\n\nمبلغ اعتبار (تومان) را بفرستید:", 2, self::STEPS);
    }

    public function saveAmount(BotContext $context, BotUser $admin, string $amount): void
    {
        if (! $this->answeredByOwner($context, $admin, 'marketing')) {
            return;
        }
        $amt = self::amountOf($amount);
        if ($amt === null) {
            $this->reask($context, $admin, 'giftamount', self::AMOUNT_HINT);

            return;
        }
        $wizard = array_merge($admin->meta['gift_wizard'] ?? [], ['amount' => $amt]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gift_wizard' => $wizard])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'giftmaxuses', "🎁 ساخت کد هدیه\nمبلغ: ".number_format($amt)." تومان\n\nحداکثر تعداد استفاده را بفرستید (۰ = نامحدود):", 3, self::STEPS);
    }

    public function saveMaxUses(BotContext $context, BotUser $admin, string $max): void
    {
        if (! $this->answeredByOwner($context, $admin, 'marketing')) {
            return;
        }
        $wizard = $admin->meta['gift_wizard'] ?? [];
        if (empty($wizard['code']) || ! isset($wizard['amount'])) {
            $context->bot->sendMessage(
                text: "اطلاعات این کد هدیه کامل نیست، پس ساخته نشد.\n"
                    .'دوباره از ابتدا بسازید و مراحل را پشت‌هم کامل کنید.',
                reply_markup: $this->backTo('admin:gift'),
            );

            return;
        }
        // «۰» is unlimited, as the prompt says — but a reply with no number in it is not «۰». The
        // digit filter read «ده» or an emoji as nothing and nothing as unlimited, so a code meant for
        // ten people went out with no cap at all.
        $typed = self::capOf($max);
        if ($typed === null) {
            $this->reask($context, $admin, 'giftmaxuses', '❌ تعداد را با رقم بفرستید (۰ = نامحدود):');

            return;
        }
        $maxUses = $typed > 0 ? $typed : null;

        // Re-checked at the write, as saveCode does at step 1: the code may have been taken by another
        // admin while this one was typing the amount. The wallet write used to be
        // an updateOrCreate by code, which rewrote the other admin's code in place.
        if (PromoCode::clash(GiftCode::where('tenant_id', $context->tenant->id), (string) $wizard['code'])) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['gift_wizard' => null])]);
            $context->bot->sendMessage(text: "❌ کد هدیهٔ «{$wizard['code']}» از قبل وجود دارد و ساخته نشد.", reply_markup: $this->backTo('admin:gift'));

            return;
        }

        GiftCode::create([
            'tenant_id' => $context->tenant->id, 'code' => $wizard['code'], 'kind' => GiftCode::KIND_WALLET,
            'amount' => (int) $wizard['amount'], 'max_uses' => $maxUses, 'is_active' => true,
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gift_wizard' => null])]);
        $context->bot->sendMessage(
            text: "✅ کد هدیه «{$wizard['code']}» به مبلغ ".number_format((int) $wizard['amount'])." تومان ساخته شد.\n"
                .'🔢 سقف کل: '.($maxUses === null ? 'نامحدود' : Num::persian((string) $maxUses))."\n"
                .'👤 هر کاربر: فقط یک بار — کد را می‌توانید در کانال بگذارید؛ هیچ‌کس نمی‌تواند دو بار از آن استفاده کند.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:gift')),
        );
    }

    public function detail(BotContext $context, int $giftId): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $g = GiftCode::where('tenant_id', $context->tenant->id)->find($giftId);
        if (! $g) {
            $context->bot->answerCallbackQuery(text: 'این کد هدیه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $text = "🎁 کد هدیه: {$g->code}\n━━━━━━━━━━━━━━\n"
            ."🏷 نوع: 💰 شارژ کیف پول\n".'💰 مبلغ: '.number_format($g->amount)." تومان\n"
            ."🔢 استفاده: {$g->used_count} از ".($g->max_uses ?? 'نامحدود')."\n"
            // Stated, not implied. «۰ از ۵۰» on its own does not say whether one person can take all
            // fifty, and that is the first thing a seller wants to know before posting the code to a
            // channel — the answer is «no», and it is enforced, so the screen should say so.
            .'👤 هر کاربر: فقط یک بار'."\n"
            .'وضعیت: '.($g->is_active ? '🟢 فعال' : '🔴 غیرفعال');
        $kb = InlineKeyboardMarkup::make();
        // The whole point of a gift code is handing it to someone — copy, don't retype.
        CopyButton::addTo($kb, CopyButton::for('📋 کپی کد هدیه', $g->code));
        $kb->addRow(
            InlineKeyboardButton::make('💰 مبلغ', callback_data: "gset:amount:{$g->id}"),
            InlineKeyboardButton::make('🔢 سقف استفاده', callback_data: "gset:max_uses:{$g->id}"),
        )
            ->addRow(
                InlineKeyboardButton::make($g->is_active ? '🔴 غیرفعال کردن' : '🟢 فعال کردن', callback_data: "gifttoggle:{$g->id}"),
                InlineKeyboardButton::make('🗑 حذف', callback_data: "giftdelask:{$g->id}"),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:gift'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context, int $giftId): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if ($g = GiftCode::where('tenant_id', $context->tenant->id)->find($giftId)) {
            $g->update(['is_active' => ! $g->is_active]);
            $context->bot->answerCallbackQuery(text: $g->is_active ? 'فعال شد ✅' : 'غیرفعال شد');
            $this->detail($context, $giftId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این کد هدیه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    public function askField(BotContext $context, string $key, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! in_array($key, ['amount', 'max_uses'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "gfield:{$key}:{$id}"])]);
        $label = $key === 'amount' ? 'مبلغ جدید (تومان) را بفرستید:' : 'سقف استفاده جدید را بفرستید (۰ = نامحدود):';
        $context->bot->editMessageText(text: $label, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, 'marketing')) {
            return;
        }
        [$key, $id] = array_pad(explode(':', $payload, 2), 2, null);
        // Read the way the create wizard reads them: Persian digits and «۵۰٬۰۰۰» are numbers here too,
        // and «-5», «1.5» or «1e5» are refused rather than cast — is_numeric() let all three through
        // (as 0, 1 and 100000) while refusing «۵۰۰۰۰».
        $num = match ($key) {
            'amount' => self::amountOf($value),
            'max_uses' => self::capOf($value),
            default => null,
        };
        if ($num === null) {
            $this->reask($context, $admin, "gfield:{$payload}", $key === 'amount'
                ? self::AMOUNT_HINT
                : '❌ تعداد را با رقم بفرستید (۰ = نامحدود):');

            return;
        }
        $g = GiftCode::where('tenant_id', $context->tenant->id)->find((int) $id);
        if (! $g) {
            $context->bot->sendMessage(
                text: 'این کد هدیه دیگر وجود ندارد؛ شاید حذف شده باشد.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:gift'),
                ),
            );

            return;
        }
        $g->update($key === 'amount' ? ['amount' => $num] : ['max_uses' => $num > 0 ? $num : null]);
        $context->bot->sendMessage(
            text: '✅ کد هدیه به‌روزرسانی شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: "gift:{$g->id}"),
            ),
        );
    }

    public function confirmDelete(BotContext $context, int $giftId): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $g = GiftCode::where('tenant_id', $context->tenant->id)->find($giftId);
        if (! $g) {
            $context->bot->answerCallbackQuery(text: 'این کد هدیه پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "giftdel:{$giftId}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "gift:{$giftId}"));
        $context->bot->editMessageText(text: "⚠️ حذف کد هدیه «{$g->code}»؟ این عمل قابل بازگشت نیست.", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $giftId): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if ($gift = GiftCode::where('tenant_id', $context->tenant->id)->find($giftId)) {
            GiftCodeAdmin::delete($context->tenant, $gift);
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }
}
