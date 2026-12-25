<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Data\InvoiceData;
use App\Services\ExchangeRate;
use App\Support\CopyButton;
use App\Support\Journey;
use App\Support\Num;
use App\Support\OfflineCrypto;
use App\Support\PaymentMessages;
use App\Support\PayoutAddressNotice;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «💎 ارز دیجیتال (واریز دستی)» — the shop's own wallets, paid by hand and approved by a person (see Support\OfflineCrypto).
 *
 * Admin half: a list of wallets with ➕ and a view/🗑 per row; the add wizard goes coin → network → address → memo → label
 * → rate, one prompt each and every one cancelable (partial data in `meta['ocwallet_wizard']`); a wallet's view edits each
 * field on its own, switches it on/off and deletes it.
 *
 * Customer half: BuyScreen::pay() asks for the wallet (the network choice), the invoice shows the exact amount and the
 * address on copy buttons, and the customer sends a hash and/or a screenshot. The proof lands in the card-to-card review
 * queue (REVIEWED_RAILS) with its own wallet/amount lines.
 */
class OfflineCryptoScreen extends BotScreen
{
    private const BACK = 'admin:offlinecrypto';

    /** The fields a wallet's view edits one at a time: field => [label, prompt]. */
    private const EDITABLE = [
        'address' => ['آدرس', 'آدرس کیف پول تازه را بفرستید:'],
        'network' => ['شبکه', 'نام شبکه را بفرستید (مثلاً TRC20 یا BEP20):'],
        'memo' => ['ممو / تگ', 'ممو یا تگ را بفرستید. برای برداشتن آن «-» بفرستید:'],
        'label' => ['برچسب', 'یک برچسب کوتاه برای شناسایی این کیف پول بفرستید. برای برداشتنش «-» بفرستید:'],
        'rate' => ['نرخ', 'هر یک واحد ارز چند تومان حساب شود؟ فقط عدد بفرستید. برای برگشت به نرخ بازار (فقط تتر/USDC/تون) «-» بفرستید:'],
    ];

    // ── admin: the rail's screen ───────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $wallets = OfflineCrypto::all($tenant);
        $ready = OfflineCrypto::readyWallets($tenant);
        $on = Switches::enabled($tenant, 'payment_offlinecrypto');

        $lines = [
            Ui::field('📌', 'وضعیت', $on ? ($ready !== [] ? '🟢 روشن' : '⚠️ روشن ولی هیچ کیف پول آماده‌ای ندارد') : '🔴 خاموش (پیش‌فرض)'),
            Ui::field('🏦', 'کیف پول‌ها', $wallets === [] ? '❌ هیچ آدرسی ثبت نشده' : Num::persian(count($wallets)).' آدرس'),
            '',
            'مشتری شبکه را انتخاب می‌کند، مبلغ دقیق و آدرس شما را می‌بیند، به کیف پولتان واریز می‌کند و هش تراکنش یا عکس رسید را می‌فرستد. درخواست به همان صف تأیید کارت‌به‌کارت می‌آید و شما دستی تأیید یا رد می‌کنید.',
            'هیچ سرویس بیرونی لازم نیست و ربات تراکنش را در شبکه نمی‌خواند؛ پیش از تأیید، واریز را خودتان در کیف پول یا صرافی ببینید.',
        ];

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('➕ افزودن آدرس کیف پول', callback_data: 'ocwnew', style: Ui::PRIMARY));

        foreach ($wallets as $w) {
            $kb->addRow(
                new InlineKeyboardButton(($w['active'] ? '🟢 ' : '⏸ ').OfflineCrypto::title($w), callback_data: "ocw:{$w['id']}"),
                new InlineKeyboardButton('🗑', callback_data: "ocwdelask:{$w['id']}"),
            );
        }

        $kb->addRow(new InlineKeyboardButton('📝 راهنمای پرداخت'.(OfflineCrypto::help($tenant) !== null ? ' ✅' : ''), callback_data: 'ochelp'))
            ->addRow(Switches::button($tenant, 'payment_offlinecrypto', 'ارز دیجیتال (واریز دستی)'))
            ->addRow(SettingsScreen::railBack($tenant, OfflineCrypto::RAIL));

        $context->bot->editMessageText(text: Ui::screen('💎 ارز دیجیتال (واریز دستی)', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One wallet: everything on it, a copy button, each field's edit, on/off and delete. */
    public function view(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $w = OfflineCrypto::find($context->tenant, $id);
        if ($w === null) {
            $this->gone($context);

            return;
        }

        $rate = OfflineCrypto::rateFor($w);
        $rateLine = match (true) {
            $w['rate'] > 0 => Ui::toman($w['rate']).' (نرخ دستی شما)',
            $rate > 0 => Ui::toman($rate).' (نرخ بازار، خودکار)',
            OfflineCrypto::marketStale($w) => '⚠️ نرخ بازار بیش از نیم ساعت به‌روز نشده؛ تا تازه شدنش (یا ثبت نرخ دستی) این کیف پول به مشتری نشان داده نمی‌شود',
            default => '❌ نرخی ندارد — تا ثبت نشود این کیف پول به مشتری نشان داده نمی‌شود',
        };

        $kb = new InlineKeyboardMarkup;
        CopyButton::addTo($kb, CopyButton::for('📋 کپی آدرس', $w['address']));
        $kb->addRow(new InlineKeyboardButton($w['active'] ? '⏸ خاموش کردن این کیف پول' : '▶️ روشن کردن این کیف پول', callback_data: "ocwtog:{$id}"));
        $kb->addRow(
            new InlineKeyboardButton('✏️ آدرس', callback_data: "ocwedit:{$id}:address"),
            new InlineKeyboardButton('✏️ شبکه', callback_data: "ocwedit:{$id}:network"),
        )->addRow(
            new InlineKeyboardButton('✏️ ممو', callback_data: "ocwedit:{$id}:memo"),
            new InlineKeyboardButton('✏️ برچسب', callback_data: "ocwedit:{$id}:label"),
            new InlineKeyboardButton('✏️ نرخ', callback_data: "ocwedit:{$id}:rate"),
        )->addRow(new InlineKeyboardButton('🗑 حذف این آدرس', callback_data: "ocwdelask:{$id}"))
            ->addRow(new InlineKeyboardButton('🔙 کیف پول‌ها', callback_data: self::BACK));

        $context->bot->editMessageText(
            text: Ui::screen('💎 کیف پول',
                Ui::field('📌', 'وضعیت', $w['active'] ? '🟢 روشن' : '⏸ خاموش'),
                Ui::field('🪙', 'ارز', e(OfflineCrypto::coinName($w['coin']))),
                Ui::field('🌐', 'شبکه', $w['network'] !== '' ? e($w['network']) : '—'),
                Ui::field('🏦', 'آدرس', '<code>'.e($w['address']).'</code>'),
                Ui::field('📝', 'ممو / تگ', $w['memo'] !== '' ? '<code>'.e($w['memo']).'</code>' : '—'),
                Ui::field('🏷', 'برچسب', $w['label'] !== '' ? e($w['label']) : '—'),
                Ui::field('💱', 'نرخ هر واحد', $rateLine),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $w = OfflineCrypto::find($context->tenant, $id);
        if ($w === null) {
            $this->gone($context);

            return;
        }

        OfflineCrypto::update($context->tenant, $id, ['active' => ! $w['active']]);
        AuditLog::record($context->tenant->id, 'offlinecrypto.toggled', $context->telegramId(), $context->tenant, ['wallet' => $id, 'active' => ! $w['active']]);
        $context->bot->answerCallbackQuery(text: $w['active'] ? 'خاموش شد' : 'روشن شد');
        $this->view($context, $id);
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $w = OfflineCrypto::find($context->tenant, $id);
        if ($w === null) {
            $this->gone($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف آدرس کیف پول',
                Ui::field('🪙', 'کیف پول', e(OfflineCrypto::title($w))),
                Ui::field('🏦', 'آدرس', '<code>'.e($w['address']).'</code>'),
                '',
                'این آدرس دیگر به مشتری نشان داده نمی‌شود. فاکتورهایی که قبلاً صادر شده‌اند همچنان با همان آدرس در صف بررسی می‌آیند. مطمئنید؟',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "ocwdel:{$id}", style: Ui::DESTRUCTIVE))
                ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: self::BACK)),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $w = OfflineCrypto::find($context->tenant, $id);
        if ($w === null || ! OfflineCrypto::remove($context->tenant, $id)) {
            $this->gone($context);

            return;
        }

        AuditLog::record($context->tenant->id, 'offlinecrypto.removed', $context->telegramId(), $context->tenant, ['address' => $w['address'], 'coin' => $w['coin']]);
        $context->bot->answerCallbackQuery(text: 'آدرس حذف شد 🗑');
        $this->index($context);
    }

    private function gone(BotContext $context): void
    {
        $context->bot->answerCallbackQuery(text: 'این کیف پول پیدا نشد؛ احتمالاً حذف شده است.', show_alert: true);
        $this->index($context);
    }

    // ── admin: the add wizard (coin → network → address → memo → label → rate) ──

    /** Step 1 of 6 — the coin, as buttons. */
    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $user = $context->user();
        $meta = array_merge($user->meta ?? [], ['ocwallet_wizard' => []]);
        unset($meta['awaiting']);
        $user->update(['meta' => $meta]);

        $kb = new InlineKeyboardMarkup;
        $row = [];
        foreach (array_keys(OfflineCrypto::COINS) as $symbol) {
            $row[] = new InlineKeyboardButton('🪙 '.$symbol, callback_data: "ocwcoin:{$symbol}");
            if (count($row) === 3) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton('✍️ ارز دیگر', callback_data: 'ocwcoin:x'))
            ->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));

        $context->bot->editMessageText(
            text: Ui::screen('➕ افزودن آدرس کیف پول (۱ از ۶)', 'کدام ارز را دریافت می‌کنید؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ocwcoin:{symbol|x}` */
    public function pickCoin(BotContext $context, string $symbol): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $user = $context->user();

        if ($symbol === 'x') {
            $this->ask($context, $user, 'ocwcoin', "➕ افزودن آدرس کیف پول\n\nنماد ارز را بفرستید (مثلاً DOGE یا SOL):", 1, 6, edit: true);

            return;
        }
        if (! isset(OfflineCrypto::COINS[$symbol])) {
            $context->bot->answerCallbackQuery(text: 'این ارز در فهرست نیست.', show_alert: true);

            return;
        }

        $this->setWizard($user, ['coin' => $symbol]);
        // A coin that lives on one network (TON, TRX, BTC…) needs no network question.
        if (count(OfflineCrypto::COINS[$symbol][3]) === 1) {
            $this->setWizard($user, ['network' => OfflineCrypto::COINS[$symbol][3][0]]);
            $this->askAddress($context, $user->fresh() ?? $user, edit: true);

            return;
        }
        $this->networkStep($context, $symbol, edit: true);
    }

    /** TextRouter `ocwcoin` — a coin typed by hand. */
    public function saveCoin(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $symbol = mb_strtoupper(trim($text));
        if (preg_match('/^[A-Z0-9]{2,12}$/', $symbol) !== 1) {
            $this->reask($context, $admin, 'ocwcoin', '❌ نماد باید ۲ تا ۱۲ حرف انگلیسی یا عدد باشد (مثلاً DOGE). دوباره بفرستید:');

            return;
        }

        $this->setWizard($admin, ['coin' => $symbol]);
        $this->networkStep($context, $symbol, edit: false);
    }

    private function networkStep(BotContext $context, string $symbol, bool $edit): void
    {
        $kb = new InlineKeyboardMarkup;
        foreach (OfflineCrypto::COINS[$symbol][3] ?? [] as $i => $network) {
            $kb->addRow(new InlineKeyboardButton('🌐 '.$network, callback_data: "ocwnet:{$i}"));
        }
        $kb->addRow(new InlineKeyboardButton('✍️ شبکهٔ دیگر', callback_data: 'ocwnet:x'))
            ->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));

        $text = Ui::screen('➕ افزودن آدرس کیف پول (۲ از ۶)', 'روی کدام شبکه دریافت می‌کنید؟', '', '🪙 ارز: '.e($symbol));
        $edit
            ? $context->bot->editMessageText(text: $text, reply_markup: $kb)
            : $context->bot->sendMessage(text: $text, reply_markup: $kb);
        if ($edit) {
            $context->bot->answerCallbackQuery();
        }
    }

    /** `ocwnet:{index|x}` */
    public function pickNetwork(BotContext $context, string $index): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $user = $context->user();
        $coin = (string) ($user->meta['ocwallet_wizard']['coin'] ?? '');
        if ($coin === '') {
            $this->expired($context, edit: true);

            return;
        }

        if ($index === 'x') {
            $this->ask($context, $user, 'ocwnetx', "➕ افزودن آدرس کیف پول\n🪙 ارز: {$coin}\n\nنام شبکه را بفرستید (مثلاً TRC20 یا Solana):", 2, 6, edit: true);

            return;
        }

        $network = (OfflineCrypto::COINS[$coin][3] ?? [])[(int) $index] ?? null;
        if ($network === null || ! ctype_digit($index)) {
            $context->bot->answerCallbackQuery(text: 'این شبکه در فهرست نیست.', show_alert: true);

            return;
        }

        $this->setWizard($user, ['network' => $network]);
        $this->askAddress($context, $user->fresh() ?? $user, edit: true);
    }

    /** TextRouter `ocwnetx` — a network typed by hand. */
    public function saveNetwork(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $network = trim($text);
        if ($network === '' || mb_strlen($network) > 30) {
            $this->reask($context, $admin, 'ocwnetx', '❌ نام شبکه باید حداکثر ۳۰ کاراکتر باشد. دوباره بفرستید:');

            return;
        }

        $this->setWizard($admin, ['network' => $network]);
        $this->askAddress($context, $admin->fresh() ?? $admin, edit: false);
    }

    private function askAddress(BotContext $context, BotUser $user, bool $edit): void
    {
        $w = $user->meta['ocwallet_wizard'] ?? [];
        $this->ask($context, $user, 'ocwaddr',
            "➕ افزودن آدرس کیف پول\n🪙 ".($w['coin'] ?? '').' · 🌐 '.($w['network'] ?? '')."\n\nآدرس کیف پول را بفرستید:",
            3, 6, edit: $edit);
    }

    /** TextRouter `ocwaddr` */
    public function saveAddress(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $w = $admin->meta['ocwallet_wizard'] ?? [];
        if (! isset($w['coin'], $w['network'])) {
            $this->expired($context);

            return;
        }

        $address = preg_replace('/\s+/', '', trim($text)) ?? '';
        if (! OfflineCrypto::validAddress($address, (string) $w['network'])) {
            $this->reask($context, $admin, 'ocwaddr', "❌ این آدرس برای شبکهٔ {$w['network']} معتبر نیست. از کیف پول خود کپی کنید و دوباره بفرستید:");

            return;
        }
        if (OfflineCrypto::has($context->tenant, $address, (string) $w['network'])) {
            $this->reask($context, $admin, 'ocwaddr', '⚠️ این آدرس روی این شبکه قبلاً اضافه شده است. آدرس دیگری بفرستید یا لغو کنید:');

            return;
        }

        $this->setWizard($admin, ['address' => $address]);
        $this->ask($context, $admin->fresh() ?? $admin, 'ocwmemo',
            "➕ افزودن آدرس کیف پول\n\nاگر این شبکه ممو یا تگ می‌خواهد (مثل TON)، همین‌جا بفرستید؛ وگرنه «⏭ ندارد» را بزنید:",
            4, 6, extraRows: [[new InlineKeyboardButton('⏭ ندارد', callback_data: 'ocwskip:memo')]]);
    }

    /** TextRouter `ocwmemo` */
    public function saveMemo(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $memo = trim($text);
        if ($memo === '' || mb_strlen($memo) > 80) {
            $this->reask($context, $admin, 'ocwmemo', '❌ ممو باید حداکثر ۸۰ کاراکتر باشد. دوباره بفرستید یا «⏭ ندارد» را بزنید:');

            return;
        }

        $this->setWizard($admin, ['memo' => $memo]);
        $this->askLabel($context, $admin->fresh() ?? $admin, edit: false);
    }

    private function askLabel(BotContext $context, BotUser $user, bool $edit): void
    {
        $this->ask($context, $user, 'ocwlabel',
            "➕ افزودن آدرس کیف پول\n\nیک برچسب کوتاه برای شناسایی (اختیاری، مثلاً «کیف پول اصلی») بفرستید:",
            5, 6, edit: $edit, extraRows: [[new InlineKeyboardButton('⏭ بدون برچسب', callback_data: 'ocwskip:label')]]);
    }

    /** `ocwskip:{memo|label}` */
    public function skip(BotContext $context, string $step): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $user = $context->user();
        if (! isset($user->meta['ocwallet_wizard']['address'])) {
            $this->expired($context, edit: true);

            return;
        }

        if ($step === 'memo') {
            $this->askLabel($context, $user, edit: true);
        } elseif ($step === 'label') {
            $this->askRate($context, $user, edit: true);
        } else {
            $context->bot->answerCallbackQuery();
        }
    }

    /** TextRouter `ocwlabel` */
    public function saveLabel(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $label = trim($text);
        if ($label === '' || mb_strlen($label) > 40) {
            $this->reask($context, $admin, 'ocwlabel', '❌ برچسب باید حداکثر ۴۰ کاراکتر باشد. دوباره بفرستید یا «⏭ بدون برچسب» را بزنید:');

            return;
        }

        $this->setWizard($admin, ['label' => $label]);
        $this->askRate($context, $admin->fresh() ?? $admin, edit: false);
    }

    private function askRate(BotContext $context, BotUser $user, bool $edit): void
    {
        $coin = (string) ($user->meta['ocwallet_wizard']['coin'] ?? '');
        $market = OfflineCrypto::hasMarket($coin);

        $this->ask($context, $user, 'ocwrate',
            "➕ افزودن آدرس کیف پول\n\nهر یک {$coin} چند تومان حساب شود؟ فقط عدد بفرستید — مثال: ۹۵۰۰۰"
            .($market ? "\nیا «📈 نرخ بازار» را بزنید تا خودکار از بازار خوانده شود." : "\nبرای این ارز نرخ بازار نداریم؛ نرخ را خودتان وارد می‌کنید و هر وقت بازار عوض شد، از صفحهٔ کیف پول به‌روزش کنید."),
            6, 6, edit: $edit, extraRows: $market ? [[new InlineKeyboardButton('📈 نرخ بازار (خودکار)', callback_data: 'ocwmarket')]] : []);
    }

    /** TextRouter `ocwrate` */
    public function saveRate(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $rate = Num::intOrNull($text);
        if ($rate === null || $rate < 1 || $rate > 100_000_000_000) {
            $this->reask($context, $admin, 'ocwrate', '❌ عدد معتبر نیست. نرخ هر واحد را به تومان بفرستید — مثال: ۹۵۰۰۰');

            return;
        }
        $coin = (string) ($admin->meta['ocwallet_wizard']['coin'] ?? '');
        if (($problem = app(ExchangeRate::class)->rateProblem($rate, $coin)) !== null) {
            $this->reask($context, $admin, 'ocwrate', "❌ {$problem}\nنرخ هر واحد را به تومان بفرستید:");

            return;
        }

        $this->finish($context, $admin, $rate, edit: false);
    }

    /** `ocwmarket` — follow the bot's market for USDT / USDC / TON. */
    public function useMarket(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $user = $context->user();
        if (! OfflineCrypto::hasMarket((string) ($user->meta['ocwallet_wizard']['coin'] ?? ''))) {
            $context->bot->answerCallbackQuery(text: 'برای این ارز نرخ بازار نداریم؛ نرخ را وارد کنید.', show_alert: true);

            return;
        }

        $this->finish($context, $user, 0, edit: true);
    }

    private function finish(BotContext $context, BotUser $admin, int $rate, bool $edit): void
    {
        $w = $admin->meta['ocwallet_wizard'] ?? [];
        if (! isset($w['coin'], $w['network'], $w['address'])) {
            $this->expired($context, edit: $edit);

            return;
        }

        $id = OfflineCrypto::add($context->tenant, $w + ['rate' => $rate]);
        AuditLog::record($context->tenant->id, 'offlinecrypto.added', (int) $admin->telegram_id, $context->tenant, ['coin' => $w['coin'], 'network' => $w['network'], 'address' => $w['address']]);
        PayoutAddressNotice::send($context->tenant, $admin, 'ارز دیجیتال، واریز دستی ('.$w['coin'].' · '.$w['network'].')', (string) $w['address']);

        $meta = $admin->meta ?? [];
        unset($meta['ocwallet_wizard'], $meta['awaiting'], $meta['step_trail']);
        $admin->update(['meta' => $meta]);

        $text = Ui::screen('✅ آدرس کیف پول اضافه شد',
            Ui::field('🪙', 'ارز', e($w['coin'])),
            Ui::field('🌐', 'شبکه', e((string) $w['network'])),
            Ui::field('🏦', 'آدرس', '<code>'.e((string) $w['address']).'</code>'),
            '',
            'آدرس را یک بار دیگر با کیف پول خود مقایسه کنید؛ پول مشتری دقیقاً به همین آدرس می‌رود. حالا این روش را از «💳 پرداخت‌ها» روشن کنید.',
        );
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('💎 مشاهدهٔ این کیف پول', callback_data: "ocw:{$id}"))
            ->addRow(new InlineKeyboardButton('🔙 کیف پول‌ها', callback_data: self::BACK));

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        }
    }

    /** @param  array<string,mixed>  $fields */
    private function setWizard(BotUser $user, array $fields): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'ocwallet_wizard' => array_merge($user->meta['ocwallet_wizard'] ?? [], $fields),
        ])]);
    }

    private function expired(BotContext $context, bool $edit = false): void
    {
        $text = 'نشست افزودن آدرس منقضی شد. دوباره از «➕ افزودن آدرس کیف پول» شروع کنید.';
        $kb = $this->backTo(self::BACK, '💎 کیف پول‌ها');
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        }
    }

    // ── admin: edit one field ──────────────────────────────────────────

    /** `ocwedit:{id}:{field}` */
    public function askEdit(BotContext $context, int $id, string $field): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! isset(self::EDITABLE[$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $w = OfflineCrypto::find($context->tenant, $id);
        if ($w === null) {
            $this->gone($context);

            return;
        }

        [$label, $prompt] = self::EDITABLE[$field];
        $this->ask($context, $context->user(), "ocedit:{$id}:{$field}",
            Ui::screen('✏️ '.$label.' — '.e(OfflineCrypto::title($w)), $prompt), edit: true);
    }

    /** TextRouter `ocedit:{id}:{field}` */
    public function saveEdit(BotContext $context, BotUser $admin, string $target, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        [$id, $field] = array_pad(explode(':', $target, 2), 2, '');
        $w = OfflineCrypto::find($context->tenant, (int) $id);
        if ($w === null || ! isset(self::EDITABLE[$field])) {
            $this->expired($context);

            return;
        }

        $state = "ocedit:{$target}";
        $text = trim($text);
        $clear = $text === '-';

        if ($field === 'address') {
            $value = preg_replace('/\s+/', '', $text) ?? '';
            if (! OfflineCrypto::validAddress($value, $w['network'])) {
                $this->reask($context, $admin, $state, '❌ این آدرس معتبر نیست. دوباره بفرستید:');

                return;
            }
            foreach (OfflineCrypto::all($context->tenant) as $other) {
                if ($other['id'] !== (int) $id && $other['address'] === $value && mb_strtolower($other['network']) === mb_strtolower($w['network'])) {
                    $this->reask($context, $admin, $state, '⚠️ این آدرس روی این شبکه برای کیف پول دیگری ثبت شده است. آدرس دیگری بفرستید یا لغو کنید:');

                    return;
                }
            }
            $changes = ['address' => $value];
        } elseif ($field === 'rate') {
            if ($clear) {
                if (! OfflineCrypto::hasMarket($w['coin'])) {
                    $this->reask($context, $admin, $state, '❌ برای این ارز نرخ بازار نداریم؛ یک عدد بفرستید:');

                    return;
                }
                $changes = ['rate' => 0];
            } else {
                $rate = Num::intOrNull($text);
                if ($rate === null || $rate < 1 || $rate > 100_000_000_000) {
                    $this->reask($context, $admin, $state, '❌ عدد معتبر نیست. نرخ هر واحد را به تومان بفرستید:');

                    return;
                }
                if (($problem = app(ExchangeRate::class)->rateProblem($rate, $w['coin'])) !== null) {
                    $this->reask($context, $admin, $state, "❌ {$problem}\nنرخ هر واحد را به تومان بفرستید:");

                    return;
                }
                $changes = ['rate' => $rate];
            }
        } else {
            $max = $field === 'label' ? 40 : ($field === 'memo' ? 80 : 30);
            if ($text === '' || mb_strlen($text) > $max || ($clear && $field === 'network')) {
                $this->reask($context, $admin, $state, "❌ مقدار معتبر نیست (حداکثر {$max} کاراکتر). دوباره بفرستید:");

                return;
            }
            // The address was checked against the network it was added for; a network typed in later must still accept it,
            // or customers are shown an address that cannot receive on the network they are told to use.
            if ($field === 'network') {
                foreach (OfflineCrypto::all($context->tenant) as $other) {
                    if ($other['id'] !== (int) $id && $other['address'] === $w['address'] && mb_strtolower($other['network']) === mb_strtolower($text)) {
                        $this->reask($context, $admin, $state, '⚠️ همین آدرس روی این شبکه برای کیف پول دیگری ثبت شده است. شبکهٔ دیگری بفرستید یا لغو کنید:');

                        return;
                    }
                }
            }
            if ($field === 'network' && ! OfflineCrypto::validAddress($w['address'], $text)) {
                $this->reask($context, $admin, $state, "❌ آدرس فعلی این کیف پول برای شبکهٔ {$text} معتبر نیست. برای شبکهٔ دیگر، این آدرس را حذف کنید و آدرس تازه را با همان شبکه اضافه کنید؛ یا شبکهٔ درست را بفرستید:");

                return;
            }
            $changes = [$field => $clear ? '' : $text];
        }

        OfflineCrypto::update($context->tenant, (int) $id, $changes);
        if (isset($changes['address']) && $changes['address'] !== $w['address']) {
            PayoutAddressNotice::send($context->tenant, $admin, 'ارز دیجیتال، واریز دستی ('.$w['coin'].' · '.$w['network'].')', (string) $changes['address'], $w['address']);
        }
        AuditLog::record($context->tenant->id, 'offlinecrypto.edited', (int) $admin->telegram_id, $context->tenant, ['wallet' => (int) $id, 'field' => $field]);
        $meta = $admin->meta ?? [];
        unset($meta['awaiting'], $meta['step_trail']);
        $admin->update(['meta' => $meta]);

        $context->bot->sendMessage(
            text: '✅ ذخیره شد.',
            reply_markup: $this->backTo("ocw:{$id}", '💎 این کیف پول'),
        );
    }

    // ── admin: the help message shown with every invoice (text, or photo/video + caption) ──

    public function helpView(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $help = OfflineCrypto::help($context->tenant);
        $now = match ($help['type'] ?? null) {
            'text' => "📝 متن:\n".e(Str::limit($help['text'], 300)),
            'photo' => '🖼 عکس'.($help['caption'] !== '' ? ' با توضیح: '.e(Str::limit($help['caption'], 200)) : ''),
            'video' => '🎬 ویدیو'.($help['caption'] !== '' ? ' با توضیح: '.e(Str::limit($help['caption'], 200)) : ''),
            default => '❌ ثبت نشده',
        };

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton($help ? '✏️ ویرایش راهنما' : '➕ ثبت راهنما', callback_data: 'ochelpset', style: Ui::PRIMARY));
        if ($help !== null) {
            $kb->addRow(new InlineKeyboardButton('👁 پیش‌نمایش', callback_data: 'ochelpview'), new InlineKeyboardButton('🗑 حذف', callback_data: 'ochelpdelask'));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 کیف پول‌ها', callback_data: self::BACK));

        $context->bot->editMessageText(
            text: Ui::screen('📝 راهنمای پرداخت', Ui::field('📌', 'وضعیت', $now), '', 'این پیام همراه فاکتور به مشتری نشان داده می‌شود؛ مثلاً آموزش خرید ارز یا واریز از صرافی. می‌تواند متن، یا عکس/ویدیو با توضیح باشد.'),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function helpAsk(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $this->ask($context, $context->user(), 'ochelp',
            Ui::screen('📝 راهنمای پرداخت', 'متن راهنما را بفرستید، یا یک عکس یا ویدیو (با توضیح زیرش).'),
            edit: true);
    }

    /** TextRouter `ochelp` — the help as plain text (newlines are content). */
    public function saveHelpText(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        if (trim($text) === '') {
            $this->reask($context, $admin, 'ochelp', 'متن خالی است. متن راهنما را بفرستید یا عکس/ویدیو بفرستید:');

            return;
        }

        $this->storeHelp($context, $admin, ['type' => 'text', 'text' => trim($text)]);
    }

    /** A photo while `ochelp` is armed (called from PaymentReviewScreen::receive). */
    public function receiveHelpPhoto(BotContext $context, BotUser $admin): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        $photos = $context->bot->message()?->photo ?? [];
        $photo = ! empty($photos) ? end($photos) : null;
        if (! $photo?->file_id) {
            $context->bot->sendMessage(text: 'عکس نامعتبر است. دوباره بفرستید.');

            return;
        }

        $this->storeHelp($context, $admin, ['type' => 'photo', 'file_id' => (string) $photo->file_id, 'caption' => trim((string) ($context->bot->message()?->caption ?? ''))]);
    }

    /** A video while `ochelp` is armed; false when this is not that moment (BotHandlers then moves on). */
    public function receiveHelpVideo(BotContext $context): bool
    {
        $user = $context->user();
        if (($user->meta['awaiting'] ?? null) !== 'ochelp' || ! $this->guards->isAdmin($context->tenant, (int) $user->telegram_id)) {
            return false;
        }
        $video = $context->bot->message()?->video;
        if (! $video?->file_id) {
            return false;
        }

        $this->storeHelp($context, $user, ['type' => 'video', 'file_id' => (string) $video->file_id, 'caption' => trim((string) ($context->bot->message()?->caption ?? ''))]);

        return true;
    }

    /** @param  array{type:string, text?:string, file_id?:string, caption?:string}  $help */
    private function storeHelp(BotContext $context, BotUser $admin, array $help): void
    {
        OfflineCrypto::setHelp($context->tenant, $help);
        AuditLog::record($context->tenant->id, 'offlinecrypto.help_set', (int) $admin->telegram_id, $context->tenant, ['type' => $help['type']]);
        $meta = $admin->meta ?? [];
        unset($meta['awaiting'], $meta['step_trail']);
        $admin->update(['meta' => $meta]);

        $context->bot->sendMessage(text: '✅ راهنمای پرداخت ذخیره شد.', reply_markup: $this->backTo('ochelp', '📝 راهنمای پرداخت'));
    }

    public function helpPreview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $this->sendHelp($context);
        $context->bot->answerCallbackQuery();
    }

    public function helpDeleteAsk(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف راهنمای پرداخت', 'راهنما از فاکتورهای بعدی برداشته می‌شود. مطمئنید؟'),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: 'ochelpdel', style: Ui::DESTRUCTIVE))
                ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: 'ochelp')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function helpDelete(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        OfflineCrypto::setHelp($context->tenant, null);
        AuditLog::record($context->tenant->id, 'offlinecrypto.help_cleared', $context->telegramId(), $context->tenant);
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->helpView($context);
    }

    /** Send the seller's help to the current chat — with an invoice (customer) or as a preview (admin). Never throws. */
    public function sendHelp(BotContext $context): void
    {
        $help = OfflineCrypto::help($context->tenant);
        if ($help === null) {
            return;
        }

        try {
            match ($help['type']) {
                'text' => $context->bot->sendMessage(text: $help['text']),
                'photo' => $context->bot->sendPhoto(photo: $help['file_id'], caption: $help['caption'] !== '' ? $help['caption'] : null),
                default => $context->bot->sendVideo(video: $help['file_id'], caption: $help['caption'] !== '' ? $help['caption'] : null),
            };
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ── customer: the network choice, the invoice and the proof ───────

    /** «Which network?» — the wallets this customer can pay into, each with what it comes to. */
    public function pickWallet(BotContext $context, Order $order): void
    {
        $wallets = array_values(array_filter(
            OfflineCrypto::readyWallets($context->tenant),
            fn (array $w) => ! OfflineCrypto::tooSmall((int) $order->amount, OfflineCrypto::rateFor($w), $w['coin']),
        ));
        if ($wallets === []) {
            $context->bot->answerCallbackQuery(
                text: OfflineCrypto::readyWallets($context->tenant) === []
                    ? 'این روش پرداخت پیکربندی نشده است.'
                    : 'این مبلغ برای پرداخت با ارز دیجیتال خیلی کم است. لطفاً روش دیگری را انتخاب کنید.',
                show_alert: true,
            );

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($wallets as $w) {
            $amount = OfflineCrypto::amount((int) $order->amount, OfflineCrypto::rateFor($w), $w['coin']);
            $kb->addRow(new InlineKeyboardButton('💎 '.OfflineCrypto::title($w).' — ≈ '.$amount.' '.$w['coin'], callback_data: "payoc:{$order->id}:{$w['id']}"));
        }
        $kb->addRow(
            new InlineKeyboardButton('🔙 انتخاب روش دیگر', callback_data: "orderback:{$order->id}"),
            new InlineKeyboardButton('❌ انصراف', callback_data: 'cancel'),
        );

        $context->bot->editMessageText(
            text: Ui::screen('💎 پرداخت با ارز دیجیتال',
                Ui::field('🧾', 'مبلغ فاکتور', Ui::toman((int) $order->amount)),
                '',
                'روی کدام ارز و شبکه می‌پردازید؟ کنار هر گزینه مقدار تقریبی آمده؛ مقدار دقیق را صفحهٔ بعد می‌بینید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** The invoice's buttons: copy the amount / address / memo, send the proof, cancel. */
    public static function invoiceKeyboard(InvoiceData $invoice, Payment $payment): InlineKeyboardMarkup
    {
        $kb = new InlineKeyboardMarkup;
        CopyButton::addTo($kb, CopyButton::for($invoice->copyLabel ?? '📋 کپی مبلغ', $invoice->copyValue));
        foreach ($invoice->copies as $label => $value) {
            CopyButton::addTo($kb, CopyButton::for((string) $label, (string) $value));
        }

        return $kb
            ->addRow(new InlineKeyboardButton('📨 ارسال هش تراکنش / عکس رسید', callback_data: "octx:{$payment->id}", style: Ui::PRIMARY))
            ->addRow(
                new InlineKeyboardButton('🔙 انتخاب روش دیگر', callback_data: "orderback:{$payment->order_id}"),
                new InlineKeyboardButton('❌ انصراف', callback_data: 'cancel'),
            );
    }

    /** Listen for this payment's proof — armed when the invoice is drawn, re-armed by its button. */
    public function armProof(BotUser $user, Payment $payment): void
    {
        $meta = $user->meta ?? [];
        unset($meta['awaiting_payment']);
        $user->update(['meta' => array_merge($meta, ['awaiting' => "ocproof:{$payment->order_id}:{$payment->id}"])]);
    }

    /** `octx:{paymentId}` — the step may have expired while the customer was at their wallet. */
    public function askProof(BotContext $context, int $paymentId): void
    {
        $payment = $this->openPayment($context, $context->user(), $paymentId);
        if ($payment === null) {
            $context->bot->answerCallbackQuery(text: 'این فاکتور دیگر باز نیست. اگر پرداخت کرده‌اید با پشتیبانی تماس بگیرید.', show_alert: true);

            return;
        }

        $this->armProof($context->user(), $payment);
        $context->bot->sendMessage(
            text: "📨 هش تراکنش (TXID) را بفرستید، یا عکس رسید / اسکرین‌شات واریز را.\nمی‌توانید هر دو را پشت‌سرهم بفرستید؛ لینک صفحهٔ تراکنش در اکسپلورر هم قبول است.",
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `ocproof:{order}:{payment}` — a transaction hash (or explorer link). */
    public function submitText(BotContext $context, BotUser $user, string $target, string $text): void
    {
        [, $paymentId] = array_pad(explode(':', $target, 2), 2, '0');
        $state = "ocproof:{$target}";

        $payment = $this->openPayment($context, $user, (int) $paymentId);
        if ($payment === null) {
            $context->bot->sendMessage(
                text: 'این فاکتور دیگر باز نیست. اگر مبلغ را فرستاده‌اید، با پشتیبانی تماس بگیرید.',
                reply_markup: $this->backTo('menu:support', '🎫 پشتیبانی'),
            );

            return;
        }

        $txid = OfflineCrypto::parseTxid($text);
        if ($txid === null) {
            $this->reask($context, $user, $state, "❌ این هش تراکنش معتبر نیست.\nهش را از کیف پول یا صرافی کپی کنید و بفرستید، یا به‌جایش عکس رسید را بفرستید:");

            return;
        }

        // Across EVERY shop, deliberately: a transaction is one transfer wherever it is pasted, and the unique index
        // behind this is table-wide. This only reads whether the id is taken.
        if (Payment::acrossTenants()->where('txid', $txid)->where('id', '!=', $payment->id)->exists()) {
            $this->reask($context, $user, $state, "⛔ این هش تراکنش قبلاً برای پرداخت دیگری ثبت شده است.\nهش پرداخت همین فاکتور را بفرستید، یا با پشتیبانی تماس بگیرید:");

            return;
        }

        try {
            $claimed = DB::transaction(function () use ($payment, $txid): bool {
                $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'pending') {
                    return false;
                }
                $locked->update([
                    'txid' => $txid,
                    'receipt_delivered_at' => null,
                    'payload' => array_merge($locked->payload ?? [], ['txid_at' => now()->toIso8601String()]),
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $this->reask($context, $user, $state, '⛔ این هش تراکنش همین حالا برای پرداخت دیگری ثبت شد. هش پرداخت خودتان را بفرستید:');

            return;
        }

        if (! $claimed) {
            $context->bot->sendMessage(text: 'این فاکتور دیگر در انتظار پرداخت نیست؛ اگر مبلغ را فرستاده‌اید، با پشتیبانی تماس بگیرید.');

            return;
        }

        $this->filed($context, $user, $payment, 'txid');
    }

    /** A photo while `ocproof:{order}:{payment}` is armed (called from PaymentReviewScreen::receive). */
    public function receivePhoto(BotContext $context, BotUser $user, string $target): void
    {
        [, $paymentId] = array_pad(explode(':', $target, 2), 2, '0');
        $payment = $this->openPayment($context, $user, (int) $paymentId);
        if ($payment === null) {
            $context->bot->sendMessage(
                text: 'این فاکتور دیگر باز نیست. اگر مبلغ را فرستاده‌اید، با پشتیبانی تماس بگیرید.',
                reply_markup: $this->backTo('menu:support', '🎫 پشتیبانی'),
            );

            return;
        }

        $photos = $context->bot->message()?->photo ?? [];
        $photo = ! empty($photos) ? end($photos) : null;
        if (! $photo?->file_id) {
            $context->bot->sendMessage(text: '📸 عکس نامعتبر است. یک عکس واضح از رسید بفرستید یا هش تراکنش را تایپ کنید.');

            return;
        }

        $hash = $photo->file_unique_id ? hash('sha256', $context->tenant->id.':'.$photo->file_unique_id) : null;

        // The same screenshot already behind another payment is a re-used proof, not a second sale.
        if ($hash !== null && Payment::where('tenant_id', $context->tenant->id)->where('receipt_hash', $hash)->where('id', '!=', $payment->id)->exists()) {
            $context->bot->sendMessage(
                text: '❌ این رسید قبلاً برای پرداخت دیگری استفاده شده است. رسید همین واریز را بفرستید.',
                reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🎫 پشتیبانی', callback_data: 'menu:support')),
            );

            return;
        }

        $payment->update([
            'receipt_path' => (string) $photo->file_id,
            'receipt_hash' => $hash,
            'receipt_delivered_at' => null,
            'payload' => array_merge($payment->payload ?? [], ['receipt_file_id' => (string) $photo->file_id, 'receipt_at' => now()->toIso8601String()]),
        ]);

        $this->filed($context, $user, $payment, 'photo');
    }

    /** The proof is on the payment: acknowledge it, stop listening, and hand it to the reviewers. */
    private function filed(BotContext $context, BotUser $user, Payment $payment, string $via): void
    {
        $meta = $user->meta ?? [];
        unset($meta['awaiting'], $meta['step_trail']);
        $user->update(['meta' => $meta]);

        AuditLog::record($context->tenant->id, 'payment.offline_crypto_proof', (int) $user->telegram_id, $payment, ['via' => $via]);
        Journey::event('payment.submitted', [
            'tenant_id' => (int) $payment->tenant_id, 'payment_id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id, 'rail' => (string) $payment->rail, 'via' => $via,
        ]);

        $ack = $context->bot->sendMessage(
            text: "✅ مدرک پرداخت ثبت شد و برای بررسی رفت.\nپس از تأیید، نتیجه همین‌جا به شما اعلام می‌شود.",
            reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('➕ ارسال مدرک تکمیلی', callback_data: "octx:{$payment->id}")),
        );
        PaymentMessages::remember($context->tenant, (int) $user->telegram_id, PaymentMessages::idOf($ack), $payment, 'receipt');

        DeliverReceiptForReviewJob::dispatch($payment->id);
    }

    /** This customer's still-open offline-crypto payment, or null. */
    private function openPayment(BotContext $context, BotUser $user, int $paymentId): ?Payment
    {
        return Payment::where('tenant_id', $context->tenant->id)
            ->where('rail', OfflineCrypto::RAIL)
            ->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id)->where('status', 'pending'))
            ->whereKey($paymentId)
            ->first();
    }
}
