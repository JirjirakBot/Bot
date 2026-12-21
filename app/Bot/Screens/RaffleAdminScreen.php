<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Exceptions\RaffleDrawRefused;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ChannelPostJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\RaffleWinner;
use App\Services\RaffleService;
use App\Support\AdminNav;
use App\Support\BroadcastDelivery;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PostChannels;
use App\Support\RafflePrize;
use App\Support\RaffleRepeat;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🎲 قرعه‌کشی» — a campaign customers join and the shop draws, one prize per rank.
 *
 * «توی ربات واسشون یه پیام بره، بعد یه دکمه بزنن توی اون قرعه‌کشی شرکت کنن، و بعد توی مدیریت بشه
 * قرعه‌کشی ساخت، ویرایش کرد، شرکت‌کننده‌ها رو دید و قرعه‌کشی رو انجام داد. نفر اول، دوم، سوم هم بشه
 * مشخص کرد.» Not the prize wheel — that pays out on a spin; this is announced, joined and drawn once.
 *
 * ── Built as a wizard, kept as a card ───────────────────────────────────────────────────────
 *
 * Creating one walks every field in order — title, description, how many winners, each rank's prize,
 * who may join, when it ends — one question at a time, each cancelable. After that the raffle is a
 * card, and every field on it is its own one-question edit, until it is drawn and nothing may move.
 *
 * ── One open at a time ──────────────────────────────────────────────────────────────────────
 *
 * Any number of drafts, but only one raffle taking entries. Two open raffles would make every
 * announcement's button ambiguous about which one the customer is joining, and no shop asked for it.
 *
 * The draw, the prizes and the rules live in Services\RaffleService; this is the screen.
 */
class RaffleAdminScreen extends BotScreen
{
    private const SCOPE = 'marketing';

    /** Where a raffle being created keeps its answers until it exists, and afterwards whether to chain. */
    private const WIZARD = 'raffle_wizard';

    private const ENTRIES_PAGE = 20;

    private const PLANS_PAGE = 8;

    private const STATUS = [
        Raffle::DRAFT => '📝 پیش‌نویس',
        Raffle::OPEN => '🟢 در حال ثبت‌نام',
        Raffle::CLOSED => '⛔️ ثبت‌نام بسته',
        Raffle::DRAWN => '🎲 قرعه کشیده شد',
    ];

    // ── the list ────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $raffles = Raffle::where('tenant_id', $context->tenant->id)->latest('id')->limit(30)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ قرعه‌کشی جدید', callback_data: 'arafnew', style: Ui::CONFIRM));
        foreach ($raffles as $raffle) {
            $kb->addRow(InlineKeyboardButton::make(
                (self::STATUS[$raffle->status] ?? '').' · '.($raffle->repeats() ? '🔁 ' : '').Ui::label((string) $raffle->title, 30)
                    .((int) $raffle->round > 1 ? ' · دور '.Num::persian((string) $raffle->round) : ''),
                callback_data: "araf:{$raffle->id}",
            ));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: Ui::screen('🎲 قرعه‌کشی',
                'مشتری‌ها با یک دکمه در قرعه‌کشی شرکت می‌کنند و شما نفر اول، دوم، سوم و… را می‌کشید.',
                'جایزه می‌تواند کد تخفیف، شارژ کیف پول، یک سرویس یا محصول آماده، یا متن دلخواه باشد.',
                '',
                $raffles->isEmpty() ? 'هنوز قرعه‌کشی‌ای نساخته‌اید.' : '👇 برای مدیریت روی هر قرعه‌کشی بزنید:',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── creating ────────────────────────────────────────────────────────

    public function create(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => []])]);
        $this->ask($context, $admin->fresh() ?? $admin, 'raftitle', "🎲 قرعه‌کشی جدید\nعنوان قرعه‌کشی را بفرستید (مثال: جشنوارهٔ پاییز):", 1, 3, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveTitle(BotContext $context, BotUser $admin, string $title): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $title = Ui::label($title, 100);
        if ($title === '') {
            $this->reask($context, $admin, 'raftitle', 'عنوان خالی است. دوباره بفرستید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => ['title' => $title]])]);
        $this->ask($context, $admin->fresh() ?? $admin, 'rafdesc',
            "🎲 قرعه‌کشی جدید\nیک توضیح کوتاه بفرستید؛ در پیام اعلام به کاربران می‌آید.\nبرای رد شدن، - بفرستید:", 2, 3);
    }

    public function saveDescription(BotContext $context, BotUser $admin, string $description): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = (array) ($admin->meta[self::WIZARD] ?? []);
        if (($wizard['title'] ?? '') === '') {
            $context->bot->sendMessage(text: 'این مرحله دیگر معتبر نیست؛ از اول شروع کنید.', reply_markup: $this->backTo('admin:raffles', '🎲 قرعه‌کشی'));

            return;
        }

        $wizard['description'] = self::cleanDescription($description);
        $admin->update(['meta' => array_merge($this->wizard->withoutTransient($admin->meta ?? []), [self::WIZARD => $wizard])]);

        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(range(1, Raffle::MAX_RANKS), 5) as $row) {
            $kb->addRow(...array_map(fn (int $n) => InlineKeyboardButton::make(Num::persian((string) $n), callback_data: "arafcnt:{$n}"), $row));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));

        $context->bot->sendMessage(
            text: Ui::screen('🎲 قرعه‌کشی جدید (۳ از ۳)', 'چند برنده دارد؟', 'برای هر رتبه (نفر اول، دوم، …) جدا جایزه تعیین می‌کنید.'),
            reply_markup: $kb,
        );
    }

    /** The winner count — and the raffle exists from here, as a draft, so every later step edits a real row. */
    public function pickCount(BotContext $context, int $count): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $admin = $context->user();
        $wizard = (array) ($admin->meta[self::WIZARD] ?? []);
        if (($wizard['title'] ?? '') === '' || $count < 1 || $count > Raffle::MAX_RANKS) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر معتبر نیست؛ از اول شروع کنید.', show_alert: true);

            return;
        }

        $raffle = Raffle::create([
            'tenant_id' => $context->tenant->id,
            'title' => $wizard['title'],
            'description' => $wizard['description'] ?? null,
            'status' => Raffle::DRAFT,
            'prizes' => array_map(fn (int $rank) => ['rank' => $rank], range(1, $count)),
            'conditions' => [],
            'created_by' => (int) $admin->telegram_id,
        ]);
        AuditLog::record($context->tenant->id, 'raffle.created', (int) $admin->telegram_id, $raffle, ['title' => $raffle->title, 'ranks' => $count]);

        // From here on the wizard CHAINS: each prize, then the rules, then the end time.
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => ['id' => $raffle->id, 'chain' => true]])]);

        $this->kindPicker($context, $raffle, 1);
    }

    // ── prizes ──────────────────────────────────────────────────────────

    /** «🏆 جایزه‌ها» — each rank with its prize, and a rank added or taken off the end. */
    public function prizes(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($raffle->rankedPrizes() as $prize) {
            $rank = (int) $prize['rank'];
            $kb->addRow(InlineKeyboardButton::make(
                RafflePrize::rankLabel($rank).': '.(RafflePrize::isComplete($prize) ? RafflePrize::label($prize) : '⚠️ تعیین نشده'),
                callback_data: "arafrank:{$raffle->id}:{$rank}",
            ));
        }
        $count = count($raffle->rankedPrizes());
        $row = array_values(array_filter([
            $count < Raffle::MAX_RANKS ? InlineKeyboardButton::make('➕ افزودن رتبه', callback_data: "arafrankadd:{$raffle->id}") : null,
            $count > 1 ? InlineKeyboardButton::make('➖ حذف رتبهٔ آخر', callback_data: "arafrankdel:{$raffle->id}") : null,
        ]));
        if ($row !== []) {
            $kb->addRow(...$row);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🏆 جایزه‌های «'.Ui::label((string) $raffle->title, 40).'»', 'برای تغییر جایزهٔ هر رتبه روی آن بزنید:'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function addRank(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $prizes = $raffle->rankedPrizes();
        if (count($prizes) >= Raffle::MAX_RANKS) {
            $context->bot->answerCallbackQuery(text: 'بیشتر از '.Num::persian((string) Raffle::MAX_RANKS).' برنده نمی‌شود.', show_alert: true);

            return;
        }
        $prizes[] = ['rank' => count($prizes) + 1];
        $raffle->update(['prizes' => $prizes]);

        $this->kindPicker($context, $raffle, count($prizes));
    }

    public function removeLastRank(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $prizes = $raffle->rankedPrizes();
        if (count($prizes) > 1) {
            array_pop($prizes);
            $raffle->update(['prizes' => $prizes]);
        }

        $this->prizes($context, $raffle->id);
    }

    /** One rank's prize: which kind. */
    public function editRank(BotContext $context, int $raffleId, int $rank): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $this->kindPicker($context, $raffle, $rank);
    }

    private function kindPicker(BotContext $context, Raffle $raffle, int $rank): void
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (RafflePrize::KINDS as $kind => $label) {
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "arafpk:{$raffle->id}:{$rank}:{$kind}"));
        }
        // To the card, not «لغو»: the raffle already exists as a draft, and the card is where the
        // rest of it is finished — a cancel would drop the admin at the top of the panel instead.
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🏆 جایزهٔ '.RafflePrize::rankLabel($rank),
                'قرعه‌کشی: «'.Ui::label((string) $raffle->title, 40).'»',
                '',
                'نوع جایزه را انتخاب کنید:',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickKind(BotContext $context, int $raffleId, int $rank, string $kind): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }
        if (! isset(RafflePrize::KINDS[$kind]) || ! $this->hasRank($raffle, $rank)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $label = RafflePrize::rankLabel($rank);

        match ($kind) {
            RafflePrize::PERCENT => $this->ask($context, $admin, "rafval:{$raffle->id}:{$rank}:{$kind}", "🎟 {$label}\nچند درصد تخفیف؟ (۱ تا ۱۰۰)", edit: true),
            RafflePrize::FIXED => $this->ask($context, $admin, "rafval:{$raffle->id}:{$rank}:{$kind}", "🎟 {$label}\nمبلغ تخفیف به تومان را بفرستید (مثال: 50000):", edit: true),
            RafflePrize::WALLET => $this->ask($context, $admin, "rafval:{$raffle->id}:{$rank}:{$kind}", "👛 {$label}\nمبلغ شارژ کیف پول به تومان را بفرستید (مثال: 100000):", edit: true),
            RafflePrize::TEXT => $this->ask($context, $admin, "raftext:{$raffle->id}:{$rank}", "✍️ {$label}\nمتنی را بفرستید که عیناً برای برنده فرستاده شود — مثلاً یک کانفیگ یا کد گیفت‌کارت:", edit: true),
            default => $this->planPicker($context, $raffle, $rank, 0),
        };
        $context->bot->answerCallbackQuery();
    }

    /** A number for a code or a wallet credit — then the code's validity, or done. */
    public function saveValue(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        [$raffleId, $rank, $kind] = array_pad(explode(':', $payload, 3), 3, '');
        $raffle = $this->typedEditable($context, $admin, (int) $raffleId);
        if (! $raffle || ! $this->hasRank($raffle, (int) $rank) || ! in_array($kind, [RafflePrize::PERCENT, RafflePrize::FIXED, RafflePrize::WALLET], true)) {
            return;
        }

        $value = Num::intOrNull($text);
        $ok = $value !== null && ($kind === RafflePrize::PERCENT ? $value >= 1 && $value <= 100 : $value > 0);
        if (! $ok) {
            $this->reask($context, $admin, "rafval:{$payload}", $kind === RafflePrize::PERCENT
                ? 'یک عدد بین ۱ تا ۱۰۰ بفرستید:'
                : 'یک مبلغ بزرگ‌تر از صفر به تومان بفرستید:');

            return;
        }

        $this->setPrize($raffle, (int) $rank, ['kind' => $kind, 'value' => $value]);

        if ($kind === RafflePrize::WALLET) {
            $this->afterPrize($context, $admin, $raffle->fresh(), (int) $rank);

            return;
        }

        $this->ask($context, $admin, "rafdays:{$raffle->id}:{$rank}",
            "⏳ کد تخفیف چند روز معتبر باشد؟\nعدد روز را بفرستید، یا - برای ".Num::persian((string) RafflePrize::DEFAULT_DAYS).' روز:');
    }

    public function saveDays(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        [$raffleId, $rank] = array_pad(explode(':', $payload, 2), 2, '');
        $raffle = $this->typedEditable($context, $admin, (int) $raffleId);
        $prize = $raffle ? $this->prizeAt($raffle, (int) $rank) : null;
        if (! $raffle || ! in_array($prize['kind'] ?? null, [RafflePrize::PERCENT, RafflePrize::FIXED], true)) {
            return;
        }

        $days = trim($text) === '-' ? RafflePrize::DEFAULT_DAYS : Num::intOrNull($text);
        if ($days === null || $days < 1 || $days > 365) {
            $this->reask($context, $admin, "rafdays:{$payload}", 'یک عدد بین ۱ تا ۳۶۵ بفرستید، یا - برای پیش‌فرض:');

            return;
        }

        $this->setPrize($raffle, (int) $rank, array_merge($prize, ['days' => $days]));
        $this->afterPrize($context, $admin, $raffle->fresh(), (int) $rank);
    }

    public function saveText(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        [$raffleId, $rank] = array_pad(explode(':', $payload, 2), 2, '');
        $raffle = $this->typedEditable($context, $admin, (int) $raffleId);
        if (! $raffle || ! $this->hasRank($raffle, (int) $rank)) {
            return;
        }

        $text = trim($text);
        if ($text === '') {
            $this->reask($context, $admin, "raftext:{$payload}", 'متن خالی است. دوباره بفرستید:');

            return;
        }

        $this->setPrize($raffle, (int) $rank, ['kind' => RafflePrize::TEXT, 'text' => mb_substr($text, 0, RafflePrize::MAX_TEXT)]);
        $this->afterPrize($context, $admin, $raffle->fresh(), (int) $rank);
    }

    /** The plans a prize can be — the shop's active plans, a page at a time. */
    public function planPicker(BotContext $context, Raffle $raffle, int $rank, int $page): void
    {
        $plans = Plan::where('tenant_id', $context->tenant->id)->where('is_active', true)
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('id')->get();

        if ($plans->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'هیچ پلن فعالی ندارید. اول یک پلن بسازید.', show_alert: true);

            return;
        }

        $total = $plans->count();
        $page = Pager::clamp($page, $total, self::PLANS_PAGE);
        $kb = InlineKeyboardMarkup::make();
        foreach ($plans->slice(Pager::offset($page, self::PLANS_PAGE), self::PLANS_PAGE) as $plan) {
            $kb->addRow(InlineKeyboardButton::make(
                '📦 '.Ui::label((string) $plan->name, 40).($plan->hasExpiry() ? ' · '.$plan->durationLabel() : ''),
                callback_data: "arafplan:{$raffle->id}:{$rank}:{$plan->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "arafplp:{$raffle->id}:{$rank}:{$p}", self::PLANS_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafrank:{$raffle->id}:{$rank}"));

        $context->bot->editMessageText(
            text: Ui::screen('📦 '.RafflePrize::rankLabel($rank),
                'کدام پلن؟ برای برنده یک سرویس رایگان از همین پلن ساخته می‌شود — یا اگر محصول آماده باشد، یکی از انبارش تحویل داده می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function planPage(BotContext $context, int $raffleId, int $rank, int $page): void
    {
        $raffle = $this->editable($context, $raffleId);
        if ($raffle && $this->hasRank($raffle, $rank)) {
            $this->planPicker($context, $raffle, $rank, $page);
        }
    }

    public function pickPlan(BotContext $context, int $raffleId, int $rank, int $planId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle || ! $this->hasRank($raffle, $rank)) {
            return;
        }

        $plan = Plan::where('tenant_id', $context->tenant->id)->where('is_active', true)->find($planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد یا غیرفعال است.', show_alert: true);

            return;
        }

        $this->setPrize($raffle, $rank, ['kind' => RafflePrize::PLAN, 'plan_id' => $plan->id]);
        $context->bot->answerCallbackQuery(text: '✅ ثبت شد');
        $this->afterPrize($context, $context->user(), $raffle->fresh(), $rank, edit: true);
    }

    /** After a prize: the next rank while the create wizard is chaining, else back to the prize list. */
    private function afterPrize(BotContext $context, BotUser $admin, Raffle $raffle, int $rank, bool $edit = false): void
    {
        // Read BEFORE the step is disarmed: withoutTransient() drops every `*_wizard` key, this one
        // included, and the chain would end at the first prize.
        $chain = (array) ($admin->meta[self::WIZARD] ?? []);
        $chaining = ($chain['chain'] ?? false) && (int) ($chain['id'] ?? 0) === $raffle->id;
        $meta = $this->wizard->withoutTransient($admin->meta ?? []);
        if ($chaining) {
            $meta[self::WIZARD] = $chain;
        }
        $admin->update(['meta' => $meta]);

        if ($chaining && $this->hasRank($raffle, $rank + 1)) {
            $this->sendOrEdit($context, $edit, fn () => $this->kindPicker($context, $raffle, $rank + 1),
                '✅ جایزهٔ '.RafflePrize::rankLabel($rank).' ثبت شد.', "arafrank:{$raffle->id}:".($rank + 1), 'ادامه: جایزهٔ '.RafflePrize::rankLabel($rank + 1));

            return;
        }
        if ($chaining) {
            $this->sendOrEdit($context, $edit, fn () => $this->conditions($context, $raffle->id),
                '✅ جایزه‌ها ثبت شد.', "arafcond:{$raffle->id}", 'ادامه: چه کسی شرکت کند؟');

            return;
        }

        $this->sendOrEdit($context, $edit, fn () => $this->prizes($context, $raffle->id),
            '✅ جایزهٔ '.RafflePrize::rankLabel($rank).' ثبت شد.', "arafprizes:{$raffle->id}", '🏆 جایزه‌ها');
    }

    /**
     * A typed step has no message to edit — the only message in hand is the admin's own text — so it
     * answers with a fresh message and a button to the next screen; a tapped step draws it in place.
     */
    private function sendOrEdit(BotContext $context, bool $edit, callable $draw, string $done, string $next, string $label): void
    {
        if ($edit) {
            $draw();

            return;
        }

        $context->bot->sendMessage(text: $done, reply_markup: $this->backTo($next, '➡️ '.$label));
    }

    // ── who may join ────────────────────────────────────────────────────

    public function conditions(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $on = $raffle->conditionKeys();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(($on === [] ? '✅ ' : '▫️ ').'👥 همهٔ کاربران ربات', callback_data: "arafcondt:{$raffle->id}:all"));
        foreach (RaffleService::RULES as $key => $label) {
            $kb->addRow(InlineKeyboardButton::make((in_array($key, $on, true) ? '✅ ' : '▫️ ').$label, callback_data: "arafcondt:{$raffle->id}:{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('💾 ذخیره و ادامه', callback_data: "arafconddone:{$raffle->id}", style: Ui::CONFIRM));
        // A way out without saving: opened from the raffle's own card to look, an admin had to save to leave.
        $kb->addRow(InlineKeyboardButton::make('🔙 قرعه‌کشی', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('👥 چه کسی شرکت کند؟',
                'قرعه‌کشی: «'.Ui::label((string) $raffle->title, 40).'»',
                '',
                'چند شرط را می‌شود با هم انتخاب کرد؛ شرکت‌کننده باید همه را داشته باشد. هنگام ثبت‌نام بررسی می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleCondition(BotContext $context, int $raffleId, string $rule): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $on = $raffle->conditionKeys();
        if ($rule === 'all') {
            $on = [];
        } elseif (isset(RaffleService::RULES[$rule])) {
            $on = in_array($rule, $on, true) ? array_values(array_diff($on, [$rule])) : [...$on, $rule];
        }
        $raffle->update(['conditions' => $on]);

        $this->conditions($context, $raffle->id);
    }

    public function conditionsDone(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $chain = (array) ($context->user()->meta[self::WIZARD] ?? []);
        if (($chain['chain'] ?? false) && (int) ($chain['id'] ?? 0) === $raffle->id) {
            $this->endPicker($context, $raffle->id);

            return;
        }

        $this->detail($context, $raffle->id);
    }

    // ── when it ends ────────────────────────────────────────────────────

    public function endPicker(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ([[1, 3, 7], [14, 30]] as $row) {
            $kb->addRow(...array_map(fn (int $d) => InlineKeyboardButton::make(Num::persian((string) $d).' روز دیگر', callback_data: "arafendset:{$raffle->id}:{$d}"), $row));
        }
        $kb->addRow(InlineKeyboardButton::make('⌨️ تعداد روز دلخواه', callback_data: "arafendtype:{$raffle->id}"))
            ->addRow(InlineKeyboardButton::make('🔁 تکراری: هر شب یا هر هفته', callback_data: "arafrep:{$raffle->id}"))
            ->addRow(InlineKeyboardButton::make('♾ بدون زمان — خودم قرعه می‌کشم', callback_data: "arafendset:{$raffle->id}:0"))
            ->addRow(InlineKeyboardButton::make('🔙 قرعه‌کشی', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('⏰ پایان ثبت‌نام',
                'قرعه‌کشی: «'.Ui::label((string) $raffle->title, 40).'»',
                '',
                'با زمان پایان، ربات همان موقع خودش قرعه می‌کشد و برنده‌ها را اعلام می‌کند. شما هم هر وقت خواستید می‌توانید زودتر قرعه بکشید.',
                $raffle->ends_at ? 'الان: '.Jalali::dateTime($raffle->ends_at) : '',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setEnd(BotContext $context, int $raffleId, int $days): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $this->storeEnd($context, $context->user(), $raffle, $days);
        $this->detail($context, $raffle->id);
    }

    public function askEndDays(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $this->ask($context, $context->user(), "rafenddays:{$raffle->id}", "⏰ ثبت‌نام چند روز دیگر بسته شود؟\nعدد روز را بفرستید (۱ تا ۹۰):", edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveEndDays(BotContext $context, BotUser $admin, int $raffleId, string $text): void
    {
        $raffle = $this->typedEditable($context, $admin, $raffleId);
        if (! $raffle) {
            return;
        }

        $days = Num::intOrNull($text);
        if ($days === null || $days < 1 || $days > 90) {
            $this->reask($context, $admin, "rafenddays:{$raffle->id}", 'یک عدد بین ۱ تا ۹۰ بفرستید:');

            return;
        }

        $this->storeEnd($context, $admin, $raffle, $days);
        $context->bot->sendMessage(text: '✅ زمان پایان ثبت شد: '.Jalali::dateTime($raffle->fresh()->ends_at), reply_markup: $this->backTo("araf:{$raffle->id}", '🎲 قرعه‌کشی'));
    }

    // ── repeating: «قرعه‌کشی شبانه» ─────────────────────────────────────
    //
    // Picked, never typed: how often → (the weekday) → the hour → the minute, each a row of buttons,
    // the choices so far riding in the callback data. A time typed as «22:30» would be two fields
    // in one message, and a quarter-hour grid is all a nightly draw needs.

    public function repeatPicker(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🌙 هر روز (قرعه‌کشی شبانه)', callback_data: "arafrepset:{$raffle->id}:daily"))
            ->addRow(InlineKeyboardButton::make('📅 هر هفته', callback_data: "arafrepset:{$raffle->id}:weekly"))
            ->addRow(InlineKeyboardButton::make('⏹ بدون تکرار', callback_data: "arafrepset:{$raffle->id}:none"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔁 تکرار قرعه‌کشی',
                'قرعه‌کشی: «'.Ui::label((string) $raffle->title, 40).'»',
                Ui::field('📍', 'الان', $raffle->repeatLabel()),
                '',
                'با تکرار، سر ساعتی که انتخاب می‌کنید (به وقت تهران) قرعه کشیده می‌شود و بلافاصله دور بعد با همین عنوان، جایزه‌ها و شرط‌ها باز و به کاربران اعلام می‌شود.',
                'هر وقت خواستید، «⏹ توقف تکرار» را روی کارت بزنید؛ دورِ در حال ثبت‌نام آخرین دور می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setRepeat(BotContext $context, int $raffleId, string $mode): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        if ($mode === RaffleRepeat::DAILY) {
            $this->hourPicker($context, $raffle, -1);

            return;
        }
        if ($mode === RaffleRepeat::WEEKLY) {
            $kb = InlineKeyboardMarkup::make();
            foreach (array_chunk(RaffleRepeat::WEEKDAYS, 4, true) as $row) {
                $kb->addRow(...array_map(
                    fn (int $day, string $name) => InlineKeyboardButton::make($name, callback_data: "arafrepd:{$raffle->id}:{$day}"),
                    array_keys($row), $row,
                ));
            }
            $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafrep:{$raffle->id}"));

            $context->bot->editMessageText(text: Ui::screen('📅 تکرار هفتگی', 'قرعه‌کشی کدام روز هفته کشیده شود؟'), reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }

        // None: this round is the last. Its end time stays — it is still drawn when it was going to be.
        $raffle->update(['repeat' => RaffleRepeat::NONE]);
        AuditLog::record($context->tenant->id, 'raffle.repeat_stopped', (int) $context->bot->userId(), $raffle, []);
        $context->bot->answerCallbackQuery(text: '⏹ تکرار متوقف شد؛ بعد از این دور، دور تازه‌ای باز نمی‌شود.', show_alert: true);
        $this->detail($context, $raffle->id);
    }

    public function pickRepeatDay(BotContext $context, int $raffleId, int $day): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }
        if (! isset(RaffleRepeat::WEEKDAYS[$day])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->hourPicker($context, $raffle, $day);
    }

    /** The hour, in six rows of four — `$day` is the weekday, or -1 for every day. */
    private function hourPicker(BotContext $context, Raffle $raffle, int $day): void
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(range(0, 23), 4) as $row) {
            $kb->addRow(...array_map(
                fn (int $h) => InlineKeyboardButton::make(Num::persian(sprintf('%02d', $h)), callback_data: "arafreph:{$raffle->id}:{$day}:{$h}"),
                $row,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafrep:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🕰 ساعت قرعه‌کشی',
                ($day < 0 ? 'هر روز' : 'هر '.RaffleRepeat::WEEKDAYS[$day]).' — چه ساعتی؟ (به وقت تهران)',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickRepeatHour(BotContext $context, int $raffleId, int $day, int $hour): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }
        if ($hour < 0 || $hour > 23 || ($day >= 0 && ! isset(RaffleRepeat::WEEKDAYS[$day]))) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $kb = InlineKeyboardMarkup::make()->addRow(...array_map(
            fn (int $m) => InlineKeyboardButton::make(RaffleRepeat::clock($hour * 60 + $m), callback_data: "arafrepm:{$raffle->id}:{$day}:{$hour}:{$m}"),
            RaffleRepeat::MINUTES,
        ));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $day < 0 ? "arafrepset:{$raffle->id}:daily" : "arafrepd:{$raffle->id}:{$day}"));

        $context->bot->editMessageText(text: Ui::screen('🕰 دقیقه', 'کدام؟'), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The schedule, saved — and this round's end moved to its next occurrence, so the first nightly
     * draw is tonight's rather than whenever the end time used to say.
     */
    public function saveRepeat(BotContext $context, int $raffleId, int $day, int $hour, int $minute): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }
        $mode = $day < 0 ? RaffleRepeat::DAILY : RaffleRepeat::WEEKLY;
        $minuteOfDay = $hour * 60 + $minute;
        $endsAt = RaffleRepeat::next($mode, $hour >= 0 && $hour <= 23 && in_array($minute, RaffleRepeat::MINUTES, true) ? $minuteOfDay : null, $day < 0 ? null : $day, now());
        if ($endsAt === null) {
            $context->bot->answerCallbackQuery(text: 'این زمان معتبر نیست؛ دوباره انتخاب کنید.', show_alert: true);

            return;
        }

        $raffle->update([
            'repeat' => $mode,
            'repeat_minute' => $minuteOfDay,
            'repeat_weekday' => $day < 0 ? null : $day,
            'series_id' => $raffle->series_id ?? $raffle->id,
            'ends_at' => $endsAt,
        ]);
        AuditLog::record($context->tenant->id, 'raffle.repeat_set', (int) $context->bot->userId(), $raffle, ['repeat' => $raffle->repeatLabel()]);

        // The last step of the create wizard, when it came from «⏰ پایان ثبت‌نام».
        $admin = $context->user();
        $meta = $this->wizard->withoutTransient($admin->meta ?? []);
        unset($meta[self::WIZARD]);
        $admin->update(['meta' => $meta]);

        $context->bot->answerCallbackQuery(text: '✅ '.$raffle->repeatLabel().' قرعه کشیده می‌شود. اولین قرعه: '.Jalali::dateTime($endsAt), show_alert: true);
        $this->detail($context, $raffle->id);
    }

    private function storeEnd(BotContext $context, BotUser $admin, Raffle $raffle, int $days): void
    {
        $raffle->update(['ends_at' => $days > 0 ? now()->addDays($days) : null]);

        // The last step of the create wizard: the chain ends here, and the admin lands on the card.
        $meta = $this->wizard->withoutTransient($admin->meta ?? []);
        unset($meta[self::WIZARD]);
        $admin->update(['meta' => $meta]);
    }

    // ── editing a field ─────────────────────────────────────────────────

    public function askTitle(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if ($raffle) {
            $this->ask($context, $context->user(), "raftitleed:{$raffle->id}", "✏️ عنوان تازه را بفرستید:\n\nالان: ".$raffle->title, edit: true);
            $context->bot->answerCallbackQuery();
        }
    }

    public function saveTitleEdit(BotContext $context, BotUser $admin, int $raffleId, string $text): void
    {
        $raffle = $this->typedEditable($context, $admin, $raffleId);
        if (! $raffle) {
            return;
        }

        $title = Ui::label($text, 100);
        if ($title === '') {
            $this->reask($context, $admin, "raftitleed:{$raffle->id}", 'عنوان خالی است. دوباره بفرستید:');

            return;
        }

        $raffle->update(['title' => $title]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(text: '✅ عنوان عوض شد.', reply_markup: $this->backTo("araf:{$raffle->id}", '🎲 قرعه‌کشی'));
    }

    public function askDescription(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if ($raffle) {
            $this->ask($context, $context->user(), "rafdesced:{$raffle->id}", '📝 توضیح تازه را بفرستید، یا - برای پاک کردن:', edit: true);
            $context->bot->answerCallbackQuery();
        }
    }

    public function saveDescriptionEdit(BotContext $context, BotUser $admin, int $raffleId, string $text): void
    {
        $raffle = $this->typedEditable($context, $admin, $raffleId);
        if (! $raffle) {
            return;
        }

        $raffle->update(['description' => self::cleanDescription($text)]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(text: '✅ توضیح ذخیره شد.', reply_markup: $this->backTo("araf:{$raffle->id}", '🎲 قرعه‌کشی'));
    }

    // ── the card ────────────────────────────────────────────────────────

    public function detail(BotContext $context, int $raffleId): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }

        // Reaching the card ends the create wizard's chaining, however the admin got here: otherwise a
        // prize edited later from «🏆 جایزه‌ها» would walk on into the next rank as though creating.
        $admin = $context->user();
        if ((int) (($admin->meta[self::WIZARD] ?? [])['id'] ?? 0) === $raffle->id) {
            $meta = $admin->meta ?? [];
            unset($meta[self::WIZARD]);
            $admin->update(['meta' => $meta]);
        }

        $entries = $raffle->entries()->count();
        $kb = InlineKeyboardMarkup::make();

        if ($raffle->isEditable()) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ عنوان', callback_data: "araftitle:{$raffle->id}"),
                InlineKeyboardButton::make('📝 توضیح', callback_data: "arafdesc:{$raffle->id}"),
            )->addRow(
                InlineKeyboardButton::make('🏆 جایزه‌ها', callback_data: "arafprizes:{$raffle->id}"),
                InlineKeyboardButton::make('👥 شرط شرکت', callback_data: "arafcond:{$raffle->id}"),
            )->addRow(
                InlineKeyboardButton::make('⏰ زمان پایان', callback_data: "arafend:{$raffle->id}"),
                InlineKeyboardButton::make('🔁 تکرار', callback_data: "arafrep:{$raffle->id}"),
            );
            // «قرعه‌کشی شبانه» stops with this round: it is drawn, and no next one is opened.
            if ($raffle->repeats()) {
                $kb->addRow(InlineKeyboardButton::make('⏹ توقف تکرار (این دور آخرین است)', callback_data: "arafrepset:{$raffle->id}:none"));
            }
        }
        // Only while that round still exists: an admin who deleted tonight's round (which ends the
        // series) was left a button on last night's card that answered «پیدا نشد».
        if ($raffle->next_round_id !== null
            && Raffle::where('tenant_id', $context->tenant->id)->whereKey($raffle->next_round_id)->exists()) {
            $kb->addRow(InlineKeyboardButton::make('🔁 دور بعد', callback_data: "araf:{$raffle->next_round_id}"));
        }

        $kb->addRow(InlineKeyboardButton::make('👥 شرکت‌کننده‌ها ('.Num::persian((string) $entries).')', callback_data: "arafent:{$raffle->id}:0"));

        match ($raffle->status) {
            Raffle::DRAFT => $kb->addRow(InlineKeyboardButton::make('🟢 شروع ثبت‌نام', callback_data: "arafopen:{$raffle->id}", style: Ui::CONFIRM)),
            Raffle::OPEN => $kb->addRow(
                InlineKeyboardButton::make('📣 اعلام به کاربران', callback_data: "arafann:{$raffle->id}"),
                InlineKeyboardButton::make('📢 انتشار در کانال', callback_data: "arafch:{$raffle->id}"),
            )
                ->addRow(InlineKeyboardButton::make('⛔️ بستن ثبت‌نام', callback_data: "arafclose:{$raffle->id}")),
            Raffle::CLOSED => $kb->addRow(InlineKeyboardButton::make('🟢 باز کردن دوباره', callback_data: "arafopen:{$raffle->id}")),
            default => null,
        };
        if (in_array($raffle->status, [Raffle::OPEN, Raffle::CLOSED], true)) {
            $kb->addRow(InlineKeyboardButton::make('🎲 قرعه‌کشی', callback_data: "arafdraw:{$raffle->id}", style: Ui::PRIMARY));
        }

        $winnersText = '';
        if ($raffle->status === Raffle::DRAWN) {
            $lines = [];
            foreach ($raffle->currentWinners()->with('botUser')->get() as $winner) {
                $lines[] = RafflePrize::rankLabel((int) $winner->rank).': '.self::who($winner->botUser).' — '.self::winnerStatus($winner);
                if ($winner->status !== RaffleWinner::DELIVERED) {
                    $kb->addRow(
                        InlineKeyboardButton::make('🔄 ارسال دوباره · '.RafflePrize::rankLabel((int) $winner->rank), callback_data: "arafresend:{$winner->id}"),
                        InlineKeyboardButton::make('🎲 جایگزین', callback_data: "arafrepl:{$winner->id}"),
                    );
                }
            }
            $winnersText = "\n🏆 برنده‌ها:\n".($lines === [] ? 'کسی برای قرعه‌کشی نبود.' : implode("\n", $lines));
        }

        $kb->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "arafdelask:{$raffle->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:raffles'));

        $prizeLines = array_map(
            fn (array $p) => RafflePrize::rankLabel((int) $p['rank']).': '.(RafflePrize::isComplete($p) ? RafflePrize::label($p) : '⚠️ تعیین نشده'),
            $raffle->rankedPrizes(),
        );

        $context->bot->editMessageText(
            text: Ui::screen('🎲 '.Ui::label((string) $raffle->title, 60),
                Ui::field('📍', 'وضعیت', self::STATUS[$raffle->status] ?? $raffle->status),
                Ui::field('👥', 'شرکت‌کننده', Num::persian((string) $entries).' نفر'),
                Ui::field('⏰', 'پایان', $raffle->ends_at ? Jalali::dateTime($raffle->ends_at) : 'بدون زمان — دستی'),
                Ui::field('🔁', 'تکرار', $raffle->repeatLabel().((int) $raffle->round > 1 ? ' · دور '.Num::persian((string) $raffle->round) : '')),
                Ui::field('✅', 'شرط شرکت', self::conditionsLabel($raffle)),
                $raffle->description ? "\n📝 ".$raffle->description : '',
                '',
                '🎁 جایزه‌ها:',
                implode("\n", $prizeLines),
                $winnersText,
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function entries(BotContext $context, int $raffleId, int $page): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $total = $raffle->entries()->count();
        $page = Pager::clamp($page, $total, self::ENTRIES_PAGE);
        $rows = $raffle->entries()->with('botUser')->orderBy('id')
            ->skip(Pager::offset($page, self::ENTRIES_PAGE))->take(self::ENTRIES_PAGE)->get();

        $lines = [];
        foreach ($rows as $i => $entry) {
            $lines[] = Num::persian((string) (Pager::offset($page, self::ENTRIES_PAGE) + $i + 1)).'. '.self::who($entry->botUser)
                .' — '.Jalali::dateTime($entry->created_at);
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => "arafent:{$raffle->id}:{$p}", self::ENTRIES_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('👥 شرکت‌کننده‌های «'.Ui::label((string) $raffle->title, 40).'»',
                Ui::field('📊', 'مجموع', Num::persian((string) $total).' نفر'),
                '',
                $lines === [] ? 'هنوز کسی شرکت نکرده است.' : implode("\n", $lines),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── status ──────────────────────────────────────────────────────────

    public function open(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        if (($why = app(RaffleService::class)->openRefusal($raffle)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        $raffle->update(['status' => Raffle::OPEN, 'opened_at' => $raffle->opened_at ?? now()]);
        AuditLog::record($context->tenant->id, 'raffle.opened', (int) $context->bot->userId(), $raffle, []);
        $context->bot->answerCallbackQuery(text: '🟢 ثبت‌نام باز شد. حالا «📣 اعلام به کاربران» را بزنید.', show_alert: true);
        $this->detail($context, $raffle->id);
    }

    public function close(BotContext $context, int $raffleId): void
    {
        $raffle = $this->editable($context, $raffleId);
        if (! $raffle || $raffle->status !== Raffle::OPEN) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $raffle->update(['status' => Raffle::CLOSED]);
        AuditLog::record($context->tenant->id, 'raffle.closed', (int) $context->bot->userId(), $raffle, []);
        $this->detail($context, $raffle->id);
    }

    public function confirmAnnounce(BotContext $context, int $raffleId): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('📣 اعلام به کاربران', 'این پیام برای '.self::audienceLabel($raffle).' فرستاده می‌شود:', '', self::announcement($raffle)),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ ارسال کن', callback_data: "arafannok:{$raffle->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "araf:{$raffle->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function announce(BotContext $context, int $raffleId): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        // Through the broadcast pipeline: its rate budget, its chunking and its completion summary to
        // this admin. The segment narrows to active customers when only they may join — a message
        // inviting everyone to something most of them would be refused is not an invitation.
        BroadcastMessageJob::dispatch(
            $context->tenant->id, [], self::announcement($raffle), (int) $context->bot->userId(),
            segment: in_array('active', $raffle->conditionKeys(), true) ? 'active' : 'all',
            button: ['kind' => 'raffle', 'id' => $raffle->id, 'label' => '🎟 شرکت در قرعه‌کشی'],
        );
        AuditLog::record($context->tenant->id, 'raffle.announced', (int) $context->bot->userId(), $raffle, []);

        $context->bot->answerCallbackQuery(text: '📣 ارسال شروع شد؛ گزارشش همین‌جا می‌آید.', show_alert: true);
        $this->detail($context, $raffle->id);
    }

    // ── the channel post ────────────────────────────────────────────────

    /**
     * «📢 انتشار در کانال» — the same announcement, published in one of the shop's channels.
     *
     * «📣 اعلام به کاربران» reaches the people already inside the bot; a channel post reaches the
     * followers who have never opened it, and stays there. The channels are the ones the shop has
     * already told the bot about (PostChannels: the post screen's own, the notify chats, the forced-join
     * channels), listed with a ➕ that connects another without leaving the raffle.
     *
     * The post's «🎟 شرکت در قرعه‌کشی» is a `t.me/<bot>?start=raffle_<id>` link rather than a callback
     * (BroadcastButton::make): a follower's tap opens the bot and enters them there. A repeating raffle's
     * old post stays useful — the join hands a drawn round's tap on to the round it opened.
     */
    public function channels(BotContext $context, int $raffleId): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $targets = PostChannels::targets($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach ($targets as $t) {
            $kb->addRow(InlineKeyboardButton::make('📢 '.Ui::label((string) $t['title'], 40), callback_data: "arafchpick:{$raffle->id}:{$t['key']}"));
        }
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن کانال', callback_data: "arafchadd:{$raffle->id}", style: Ui::CONFIRM))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('📢 انتشار قرعه‌کشی در کانال',
                $targets === []
                    ? "هنوز هیچ کانالی به ربات وصل نشده.\nبا «➕ افزودن کانال» ربات را ادمین کانال کنید و یک پیام از کانال را همین‌جا فوروارد کنید."
                    : 'پست قرعه‌کشی در کدام کانال منتشر شود؟',
                '',
                'ℹ️ زیر پست دکمهٔ «🎟 شرکت در قرعه‌کشی» می‌آید: هر عضو کانال با زدنش وارد ربات می‌شود و همان‌جا ثبت‌نام می‌کند — حتی اگر ربات را قبلاً استارت نکرده باشد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «➕ افزودن کانال» from the raffle — the post screen's connect step, coming back here. */
    public function addChannel(BotContext $context, int $raffleId): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle) {
            return;
        }

        app(ChannelPostScreen::class)->askChannel($context, $raffle->id);
    }

    /** One channel picked: the post exactly as it will read there, and the confirm. */
    public function pickChannel(BotContext $context, int $raffleId, string $key): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle || ! ($target = $this->channelTarget($context, $raffle, $key))) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('📢 انتشار در «'.Ui::label((string) $target['title'], 40).'»',
                'این پست با دکمهٔ «🎟 شرکت در قرعه‌کشی» در کانال منتشر می‌شود:',
                '',
                self::announcement($raffle),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ انتشار در کانال', callback_data: "arafchok:{$raffle->id}:{$key}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafch:{$raffle->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Publish. The bot's rights are asked of Telegram first — a channel connected months ago may have
     * demoted the bot since — so the admin reads «ربات ادمین نیست» rather than «خطای تلگرام»; and what
     * Telegram refuses anyway is put in the same words the channel-post report uses.
     */
    public function publishToChannel(BotContext $context, int $raffleId, string $key): void
    {
        $raffle = $this->announceable($context, $raffleId);
        if (! $raffle || ! ($target = $this->channelTarget($context, $raffle, $key))) {
            return;
        }

        $bot = ltrim(trim((string) $context->tenant->bot_username), '@');
        if ($bot === '') {
            // Without the username the join button cannot be a link, and a callback under a channel
            // post is dead in a follower's hands.
            $context->bot->answerCallbackQuery(text: 'نام کاربری ربات ثبت نشده، پس دکمهٔ شرکت در کانال کار نمی‌کند. با پشتیبانی تماس بگیرید.', show_alert: true);

            return;
        }

        // A double tap is two posts in front of the whole channel.
        if (! Cache::add("raffle-chpost:{$context->tenant->id}:{$raffle->id}:{$key}", 1, 15)) {
            $context->bot->answerCallbackQuery(text: '⏳ در حال انتشار…');

            return;
        }

        $title = Ui::label((string) $target['title'], 40);
        $back = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 دوباره امتحان کن', callback_data: "arafchok:{$raffle->id}:{$key}"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafch:{$raffle->id}"));

        if (($error = app(ChannelPostScreen::class)->postingError($context, $target['id'])) !== null) {
            Cache::forget("raffle-chpost:{$context->tenant->id}:{$raffle->id}:{$key}");
            $context->bot->editMessageText(
                text: Ui::screen('❌ پست در «'.$title.'» منتشر نشد', rtrim($error, ':').'.'),
                reply_markup: $back,
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        try {
            $sent = (new BroadcastDelivery(
                message: self::announcement($raffle),
                button: ['kind' => 'raffle', 'id' => $raffle->id, 'label' => '🎟 شرکت در قرعه‌کشی'],
                deepLinkBot: $bot,
                channel: true,
            ))->to($context->bot, $target['id']);
        } catch (Throwable $e) {
            report($e);
            Cache::forget("raffle-chpost:{$context->tenant->id}:{$raffle->id}:{$key}");
            $context->bot->editMessageText(
                text: Ui::screen('❌ پست در «'.$title.'» منتشر نشد', ChannelPostJob::reason($e).'.'),
                reply_markup: $back,
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        AuditLog::record($context->tenant->id, 'raffle.posted_to_channel', (int) $context->bot->userId(), $raffle, [
            'channel' => $target['id'], 'title' => $target['title'],
        ]);

        $context->bot->editMessageText(
            text: Ui::screen('✅ پست قرعه‌کشی منتشر شد',
                'در کانال «'.$title.'»'.ChannelPostJob::link($target['id'], $sent?->message_id),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📢 انتشار در کانال دیگر', callback_data: "arafch:{$raffle->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "araf:{$raffle->id}")),
            disable_web_page_preview: true,
        );
        $context->bot->answerCallbackQuery(text: '✅ منتشر شد');
    }

    /** The picked channel, still one of the shop's — or an alert, the list again, and null. */
    private function channelTarget(BotContext $context, Raffle $raffle, string $key): ?array
    {
        $target = PostChannels::targets($context->tenant)[$key] ?? null;
        if ($target === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال دیگر در دسترس نیست.', show_alert: true);
            $this->channels($context, $raffle->id);
        }

        return $target;
    }

    /**
     * Open, and with every prize complete. A rank added after opening starts empty, and an
     * announcement listing «⚠️ تعیین نشده» — or a prize nobody can be given — is not one to send.
     */
    private function announceable(BotContext $context, int $raffleId): ?Raffle
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return null;
        }
        if ($raffle->status !== Raffle::OPEN) {
            $context->bot->answerCallbackQuery(text: 'فقط قرعه‌کشیِ در حال ثبت‌نام را می‌شود اعلام کرد.', show_alert: true);

            return null;
        }
        foreach ($raffle->rankedPrizes() as $prize) {
            if (! RafflePrize::isComplete($prize)) {
                $context->bot->answerCallbackQuery(text: 'جایزهٔ '.RafflePrize::rankLabel((int) $prize['rank']).' تعیین نشده؛ اول آن را کامل کنید.', show_alert: true);

                return null;
            }
        }

        return $raffle;
    }

    // ── the draw ────────────────────────────────────────────────────────

    public function confirmDraw(BotContext $context, int $raffleId): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }
        if (($why = app(RaffleService::class)->drawRefusal($raffle)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        $entries = $raffle->entries()->count();
        $ranks = count($raffle->rankedPrizes());

        $context->bot->editMessageText(
            text: Ui::screen('🎲 قرعه‌کشی «'.Ui::label((string) $raffle->title, 40).'»',
                Ui::field('👥', 'شرکت‌کننده', Num::persian((string) $entries).' نفر'),
                Ui::field('🏆', 'برنده', Num::persian((string) $ranks).' نفر'),
                '',
                'ثبت‌نام بسته می‌شود، برنده‌ها به‌صورت تصادفی انتخاب می‌شوند، جایزه‌ها ارسال می‌شود و نتیجه به همهٔ شرکت‌کننده‌ها اعلام می‌شود. این کار برگشت‌پذیر نیست.',
                $entries < $ranks ? "\n⚠️ شرکت‌کننده‌ها کمتر از برنده‌هاست؛ رتبه‌های آخر بدون برنده می‌مانند." : '',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، قرعه بکش', callback_data: "arafdrawok:{$raffle->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "araf:{$raffle->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function draw(BotContext $context, int $raffleId): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }

        try {
            app(RaffleService::class)->draw($raffle, (int) $context->bot->userId());
        } catch (RaffleDrawRefused $e) {
            $context->bot->answerCallbackQuery(text: $e->getMessage(), show_alert: true);

            return;
        } catch (Throwable $e) {
            // Anything else is a fault, not a refusal: its message may be SQL, so it goes to the log.
            // Retrying is safe: a fault inside the draw's transaction rolled it back, and a raffle that
            // did get drawn is refused as «قبلاً انجام شده» on the next tap.
            report($e);
            $context->bot->answerCallbackQuery(text: '❌ قرعه‌کشی انجام نشد؛ خطا ثبت شد. کمی بعد دوباره امتحان کنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: '🎲 قرعه کشیده شد و جایزه‌ها ارسال شد.', show_alert: true);
        $this->detail($context, $raffle->id);
    }

    public function resend(BotContext $context, int $winnerId): void
    {
        $winner = $this->winner($context, $winnerId);
        if (! $winner) {
            return;
        }

        $done = app(RaffleService::class)->deliver($winner);
        $context->bot->answerCallbackQuery(text: match ($done->status) {
            RaffleWinner::DELIVERED => '✅ رسید.',
            RaffleWinner::UNNOTIFIED => '⚠️ جایزه داده شد، اما پیام باز هم نرسید — احتمالاً ربات را بلاک کرده.',
            default => '❌ جایزه ارسال نشد: '.mb_substr((string) (($done->delivery ?? [])['error'] ?? ''), 0, 150),
        }, show_alert: true);
        $this->detail($context, $winner->raffle_id);
    }

    public function confirmReplace(BotContext $context, int $winnerId): void
    {
        $winner = $this->winner($context, $winnerId);
        if (! $winner) {
            return;
        }

        $given = isset(($winner->delivery ?? [])['given_at']);
        $context->bot->editMessageText(
            text: Ui::screen('🎲 برندهٔ جایگزین برای '.RafflePrize::rankLabel((int) $winner->rank),
                'برندهٔ فعلی: '.self::who($winner->botUser),
                '',
                'از بین شرکت‌کننده‌هایی که هنوز برنده نشده‌اند، یک نفر به‌صورت تصادفی انتخاب می‌شود و جایزه برای او ارسال می‌شود.',
                $given ? '⚠️ آنچه به برندهٔ فعلی داده شده (شارژ کیف پول یا سرویس) پس گرفته نمی‌شود؛ کد تخفیفی که به دستش نرسیده باطل می‌شود.' : '',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، جایگزین کن', callback_data: "arafreplok:{$winner->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "araf:{$winner->raffle_id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function replace(BotContext $context, int $winnerId): void
    {
        $winner = $this->winner($context, $winnerId);
        if (! $winner) {
            return;
        }

        $new = app(RaffleService::class)->replace($winner, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(
            text: $new ? '🎲 برندهٔ جایگزین: '.self::who($new->botUser) : 'شرکت‌کنندهٔ دیگری برای جایگزینی نمانده است.',
            show_alert: true,
        );
        $this->detail($context, $winner->raffle_id);
    }

    // ── delete ──────────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $raffleId): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف قرعه‌کشی «'.Ui::label((string) $raffle->title, 40).'»',
                'شرکت‌کننده‌ها و سابقهٔ برنده‌ها هم پاک می‌شوند. جایزه‌هایی که قبلاً داده شده پس گرفته نمی‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "arafdel:{$raffle->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "araf:{$raffle->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $raffleId): void
    {
        $raffle = $this->find($context, $raffleId);
        if (! $raffle) {
            return;
        }

        AuditLog::record($context->tenant->id, 'raffle.deleted', (int) $context->bot->userId(), $raffle, ['title' => $raffle->title]);
        $raffle->delete();
        $this->index($context);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The shop's own raffle, for an owner with the marketing scope — or an alert and null. */
    private function find(BotContext $context, int $raffleId): ?Raffle
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return null;
        }

        $raffle = Raffle::where('tenant_id', $context->tenant->id)->find($raffleId);
        if (! $raffle) {
            $context->bot->answerCallbackQuery(text: 'این قرعه‌کشی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $raffle;
    }

    /** find(), and refused once drawn: a drawn raffle's prizes and rules are its record, not a draft. */
    private function editable(BotContext $context, int $raffleId): ?Raffle
    {
        $raffle = $this->find($context, $raffleId);
        if ($raffle && ! $raffle->isEditable()) {
            $context->bot->answerCallbackQuery(text: 'این قرعه‌کشی انجام شده و دیگر قابل ویرایش نیست.', show_alert: true);

            return null;
        }

        return $raffle;
    }

    /** The same for a typed step — answered with a message, because there is no callback to alert on. */
    private function typedEditable(BotContext $context, BotUser $admin, int $raffleId): ?Raffle
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return null;
        }

        $raffle = Raffle::where('tenant_id', $context->tenant->id)->find($raffleId);
        if (! $raffle || ! $raffle->isEditable()) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: 'این قرعه‌کشی پیدا نشد یا دیگر قابل ویرایش نیست.', reply_markup: $this->backTo('admin:raffles', '🎲 قرعه‌کشی'));

            return null;
        }

        return $raffle;
    }

    private function winner(BotContext $context, int $winnerId): ?RaffleWinner
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return null;
        }

        $winner = RaffleWinner::with(['raffle', 'botUser'])->whereNull('replaced_at')->find($winnerId);
        if (! $winner || (int) $winner->raffle?->tenant_id !== (int) $context->tenant->id) {
            $context->bot->answerCallbackQuery(text: 'این برنده پیدا نشد.', show_alert: true);

            return null;
        }

        return $winner;
    }

    private function hasRank(Raffle $raffle, int $rank): bool
    {
        return $this->prizeAt($raffle, $rank) !== null;
    }

    private function prizeAt(Raffle $raffle, int $rank): ?array
    {
        foreach ($raffle->rankedPrizes() as $prize) {
            if ((int) $prize['rank'] === $rank) {
                return $prize;
            }
        }

        return null;
    }

    private function setPrize(Raffle $raffle, int $rank, array $prize): void
    {
        $prizes = array_map(
            fn (array $p) => (int) $p['rank'] === $rank ? ['rank' => $rank] + $prize : $p,
            $raffle->rankedPrizes(),
        );
        $raffle->update(['prizes' => $prizes]);
    }

    public static function cleanDescription(string $text): ?string
    {
        $text = trim($text);

        return ($text === '' || $text === '-') ? null : mb_substr($text, 0, 600);
    }

    /** What a customer receives: the title, the description, what can be won, and until when. */
    public static function announcement(Raffle $raffle): string
    {
        $lines = ['🎲 قرعه‌کشی «'.$raffle->title.'»', '━━━━━━━━━━━━━━'];
        if ($raffle->description) {
            $lines[] = $raffle->description;
            $lines[] = '';
        }
        $lines[] = '🎁 جایزه‌ها:';
        foreach ($raffle->rankedPrizes() as $prize) {
            $lines[] = RafflePrize::rankLabel((int) $prize['rank']).': '.RafflePrize::publicLabel($prize);
        }
        if ($raffle->ends_at) {
            $lines[] = '';
            $lines[] = '⏰ مهلت شرکت: تا '.Jalali::dateTime($raffle->ends_at);
        }
        if ($raffle->repeats()) {
            $lines[] = '🔁 '.$raffle->repeatLabel().' قرعه کشیده می‌شود'
                .((int) $raffle->round > 1 ? ' — این دور '.Num::persian((string) $raffle->round).' است.' : '.');
        }
        $lines[] = '';
        $lines[] = 'برای شرکت، دکمهٔ زیر را بزنید 👇';

        // Telegram refuses a message over 4096 characters outright — a long description and a long
        // prize list together made the whole announcement (and the channel post) fail. The
        // description gives way first, so the prizes, the deadline and the join line always survive.
        $text = implode("\n", $lines);
        $over = mb_strlen($text) - self::ANNOUNCEMENT_MAX;
        if ($over > 0 && $raffle->description) {
            $keep = max(0, mb_strlen($raffle->description) - $over - 1);
            $text = str_replace($raffle->description, mb_substr($raffle->description, 0, $keep).'…', $text);
        }

        return mb_strlen($text) > self::ANNOUNCEMENT_MAX ? mb_substr($text, 0, self::ANNOUNCEMENT_MAX - 1).'…' : $text;
    }

    /** Below Telegram's 4096, with room for what a channel post adds around it. */
    public const ANNOUNCEMENT_MAX = 4000;

    private static function conditionsLabel(Raffle $raffle): string
    {
        $keys = $raffle->conditionKeys();

        return $keys === []
            ? 'همهٔ کاربران'
            : implode('، ', array_map(fn (string $k) => trim(preg_replace('/^\S+\s/u', '', RaffleService::RULES[$k] ?? $k)), $keys));
    }

    private static function audienceLabel(Raffle $raffle): string
    {
        return in_array('active', $raffle->conditionKeys(), true) ? 'دارندگان سرویس فعال' : 'همهٔ کاربران ربات';
    }

    private static function who(?BotUser $user): string
    {
        if (! $user) {
            return '—';
        }

        return trim((string) ($user->first_name ?? 'کاربر')).($user->username ? ' @'.$user->username : '').' ('.$user->telegram_id.')';
    }

    private static function winnerStatus(RaffleWinner $winner): string
    {
        // A service prize is «handed over» when its order is queued; whether the panel then BUILT it is
        // the order's own status. Without this the card said «✅ ارسال شد» over a service that failed.
        $orderId = (int) (($winner->delivery ?? [])['order_id'] ?? 0);
        if ($orderId > 0 && $winner->status !== RaffleWinner::FAILED) {
            $order = Order::find($orderId);
            if ($order && in_array($order->status, ['failed', 'refunded'], true)) {
                return '❌ ساخت سرویس ناموفق — کد پیگیری '.$order->tracking_number;
            }
            if ($order && in_array($order->status, ['paid', 'provisioning'], true)) {
                return '⏳ سرویس در حال ساخت';
            }
        }

        return match ($winner->status) {
            RaffleWinner::DELIVERED => '✅ ارسال شد',
            RaffleWinner::UNNOTIFIED => '⚠️ جایزه داده شد، پیام نرسید',
            RaffleWinner::FAILED => '❌ ارسال نشد',
            default => '⏳ در حال ارسال',
        };
    }
}
