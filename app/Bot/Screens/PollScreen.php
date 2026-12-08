<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\BroadcastMessageJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Poll;
use App\Support\AdminNav;
use App\Support\BroadcastControl;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PostChannels;
use App\Support\PremiumEmoji;
use App\Support\Segment;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * «📊 نظرسنجی» — a native Telegram poll, written step by step and published to the shop's channels
 * and/or its customers, with the result kept live in the panel.
 *
 * ── One poll, however many places it reaches ────────────────────────────────────────────────
 *
 * The poll is SENT exactly once — to the first chosen channel, or to the admin's own chat — and every
 * other place gets a FORWARD of that message: the other channels, and every customer through the
 * same chained BroadcastMessageJob a «↪️ فوروارد با نام منبع» uses. A forwarded poll is the same
 * poll, so every vote counts toward one result, and the bot receives that result through Telegram's
 * `poll` updates (sent for polls the bot created) — see updated(). A poll sent separately to each
 * customer would be two thousand polls with a handful of votes each and no total anywhere.
 *
 * ── Premium emoji in a channel ──────────────────────────────────────────────────────────────
 *
 * A bot without a Fragment username may not put custom emoji in a channel post; Telegram accepts the
 * poll and drops them. A FORWARD keeps the original's emoji, so when the poll carries premium emoji
 * and the shop cannot post them in channels, the confirm step offers to publish it from the admin's
 * chat and forward it into the channels — at the price of a «Forwarded from» label above the post.
 * Which of the two a shop prefers is its call, so both are offered and neither is silent.
 */
class PollScreen extends BotScreen
{
    private const DRAFT = 'pending_poll';

    public const MAX_OPTIONS = 12;

    private const QUESTION_MAX = 300;

    private const DESCRIPTION_MAX = 1024;

    private const OPTION_MAX = 100;

    /** The audiences a poll can go to, in picker order. A row-naming audience is not offered: see audienceMenu(). */
    private const SEGMENTS = ['all', 'active', 'noactive', 'expired', 'lapsed', 'reseller'];

    // ── The list ────────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $total = Poll::count();
        $page = Pager::clamp($page, $total);
        $polls = Poll::orderByDesc('id')->skip(Pager::offset($page))->take(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ نظرسنجی تازه', callback_data: 'pollnew', style: Ui::PRIMARY));
        if ($this->draftOf($context->user()) !== null) {
            $kb->addRow(InlineKeyboardButton::make('📝 ادامهٔ پیش‌نویس', callback_data: 'polldraft'));
        }
        foreach ($polls as $poll) {
            $kb->addRow(InlineKeyboardButton::make(
                ($poll->isClosed() ? '🔒 ' : '🟢 ').Ui::label(PremiumEmoji::strip($poll->question), 40)
                    .' · '.Num::persian((string) $poll->total_voters).' رأی',
                callback_data: 'pollv:'.$poll->id,
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => 'pollpg:'.$p);
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $this->show($context, Ui::screen('📊 نظرسنجی',
            'یک نظرسنجی واقعی تلگرام می‌سازید و در کانال‌ها و/یا برای مشتری‌ها منتشرش می‌کنید.',
            'همهٔ رأی‌ها، از هر جا که داده شوند، در یک نتیجه جمع می‌شوند و همین‌جا دیده می‌شوند.',
            '',
            $total === 0 ? 'هنوز نظرسنجی‌ای منتشر نکرده‌اید.' : 'نظرسنجی‌های منتشرشده:',
        ), $kb);
    }

    // ── The wizard ──────────────────────────────────────────────────────────────────────────

    public function start(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $user = $context->user();
        $this->saveDraft($user, [
            'stage' => 'question', 'question' => '', 'description' => null, 'options' => [],
            'multiple' => false, 'channels' => [], 'pin' => false, 'seg' => null,
        ]);

        $this->ask($context, $user, 'pollq', $this->questionPrompt(), 1, 3, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function editQuestion(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $this->ask($context, $context->user(), 'pollq', $this->questionPrompt(), edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveQuestion(BotContext $context, BotUser $user, string $text): void
    {
        if (! $this->answeredByAdmin($context, $user, 'marketing') || ($draft = $this->draftOf($user)) === null) {
            return;
        }
        if (($error = $this->lengthError($text, self::QUESTION_MAX, 'سؤال')) !== null) {
            $this->reask($context, $user, 'pollq', $error);

            return;
        }

        $draft['question'] = $text;
        if ($draft['stage'] === 'question') {
            $draft['stage'] = 'description';
            $this->saveDraft($user, $draft);
            $this->askDescription($context, $user, 2);

            return;
        }
        $this->saveDraft($user, $draft);
        $this->draft($context, edit: false);
    }

    public function editDescription(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $this->askDescription($context, $context->user(), 0, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveDescription(BotContext $context, BotUser $user, string $text): void
    {
        if (! $this->answeredByAdmin($context, $user, 'marketing') || ($draft = $this->draftOf($user)) === null) {
            return;
        }
        if (($error = $this->lengthError($text, self::DESCRIPTION_MAX, 'توضیح')) !== null) {
            $this->reask($context, $user, 'polld', $error);

            return;
        }

        $draft['description'] = $text;
        $this->afterDescription($context, $user, $draft);
    }

    /** «⏭ بدون توضیح» in the wizard, «🗑 حذف توضیح» on the draft — the same thing. */
    public function clearDescription(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $user = $context->user();
        $draft = $this->draftOf($user);
        $draft['description'] = null;
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $context->bot->answerCallbackQuery();
        $this->afterDescription($context, $user, $draft, edit: true);
    }

    public function addOption(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $user = $context->user();
        if (count($this->draftOf($user)['options']) >= self::MAX_OPTIONS) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی تلگرام حداکثر '.Num::persian((string) self::MAX_OPTIONS).' گزینه دارد.', show_alert: true);

            return;
        }
        $this->askOption($context, $user, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveOption(BotContext $context, BotUser $user, string $text): void
    {
        if (! $this->answeredByAdmin($context, $user, 'marketing') || ($draft = $this->draftOf($user)) === null) {
            return;
        }
        if (($error = $this->lengthError($text, self::OPTION_MAX, 'گزینه')) !== null) {
            $this->reask($context, $user, 'pollopt', $error);

            return;
        }
        $plain = fn (string $o) => mb_strtolower(trim(PremiumEmoji::strip($o)));
        if (in_array($plain($text), array_map($plain, $draft['options']), true)) {
            $this->reask($context, $user, 'pollopt', 'این گزینه را قبلاً نوشته‌اید. یک گزینهٔ دیگر بفرستید.');

            return;
        }
        if (count($draft['options']) >= self::MAX_OPTIONS) {
            $this->draft($context, edit: false);

            return;
        }

        $draft['options'][] = $text;
        $this->saveDraft($user, $draft);

        if ($draft['stage'] === 'options' && count($draft['options']) < self::MAX_OPTIONS) {
            $this->askOption($context, $user);

            return;
        }
        if ($draft['stage'] === 'options') {
            $draft['stage'] = 'draft';
            $this->saveDraft($user, $draft);
        }
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $this->draft($context, edit: false);
    }

    /** «✅ گزینه‌ها کافی است» — the end of the wizard, from two options on. */
    public function optionsDone(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $user = $context->user();
        $draft = $this->draftOf($user);
        if (count($draft['options']) < 2) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی دست‌کم دو گزینه لازم دارد.', show_alert: true);

            return;
        }
        $draft['stage'] = 'draft';
        $this->saveDraft($user, $draft);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $context->bot->answerCallbackQuery();
        $this->draft($context);
    }

    public function removeOption(BotContext $context, int $index): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $user = $context->user();
        $draft = $this->draftOf($user);
        if (count($draft['options']) <= 2) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی دست‌کم دو گزینه لازم دارد؛ اول یک گزینهٔ تازه اضافه کنید.', show_alert: true);

            return;
        }
        if (isset($draft['options'][$index])) {
            array_splice($draft['options'], $index, 1);
            $this->saveDraft($user, $draft);
        }
        $context->bot->answerCallbackQuery(text: 'گزینه حذف شد.');
        $this->draft($context);
    }

    // ── The draft panel ─────────────────────────────────────────────────────────────────────

    public function draft(BotContext $context, bool $edit = true): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $user = $context->user();
        $draft = $this->draftOf($user);
        if ($draft === null || $draft['question'] === '') {
            $this->show($context, 'پیش‌نویسی برای نظرسنجی نیست.', $this->backTo('admin:polls'), $edit);

            return;
        }

        $options = [];
        foreach ($draft['options'] as $i => $option) {
            $options[] = Num::persian((string) ($i + 1)).'. '.$option;
        }
        $channels = PostChannels::resolve($context->tenant, $draft['channels']);
        $seg = $draft['seg'];

        $text = Ui::screen('📊 پیش‌نویس نظرسنجی', ...[
            '❓ '.$draft['question'],
            '',
            ...($draft['description'] !== null ? ['📝 '.$draft['description'], ''] : []),
            ...$options,
            '',
            Ui::field('☑️', 'چند گزینه‌ای', $draft['multiple'] ? 'بله' : 'خیر'),
            Ui::field('📣', 'کانال‌ها', $channels === [] ? 'هیچ‌کدام' : implode('، ', array_column($channels, 'title'))),
            Ui::field('👥', 'مشتری‌ها', $seg === null ? 'ارسال نمی‌شود' : Segment::label($seg, $context->tenant)),
        ]);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('✏️ سؤال', callback_data: 'polleq'),
                InlineKeyboardButton::make('✏️ توضیح', callback_data: 'polled'),
            );
        if ($draft['description'] !== null) {
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف توضیح', callback_data: 'polldescclear'));
        }
        foreach ($draft['options'] as $i => $option) {
            $kb->addRow(InlineKeyboardButton::make('🗑 '.Ui::label(PremiumEmoji::strip($option), 40), callback_data: 'pollrm:'.$i));
        }
        if (count($draft['options']) < self::MAX_OPTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: 'polladd'));
        }
        $kb->addRow(InlineKeyboardButton::make(($draft['multiple'] ? '✅' : '⬜️').' چند گزینه‌ای', callback_data: 'pollmulti'));

        foreach (PostChannels::targets($context->tenant) as $key => $target) {
            $on = in_array($key, $draft['channels'], true);
            $kb->addRow(InlineKeyboardButton::make(($on ? '✅ ' : '⬜️ ').'📣 '.Ui::label($target['title'], 40), callback_data: 'pollch:'.$key));
        }
        if ($channels !== []) {
            $kb->addRow(InlineKeyboardButton::make(($draft['pin'] ? '✅' : '⬜️').' سنجاق در کانال', callback_data: 'pollpin'));
        }
        $kb->addRow(InlineKeyboardButton::make('👥 مشتری‌ها: '.($seg === null ? 'ارسال نمی‌شود' : Segment::label($seg, $context->tenant)), callback_data: 'pollaud'))
            ->addRow(
                InlineKeyboardButton::make('🧪 پیش‌نمایش', callback_data: 'polltest'),
                InlineKeyboardButton::make('🚀 انتشار', callback_data: 'pollsend', style: Ui::PRIMARY),
            )
            ->addRow(InlineKeyboardButton::make('❌ دور انداختن پیش‌نویس', callback_data: 'pollcancel'));

        $this->show($context, $text, $kb, $edit);
    }

    public function toggleMultiple(BotContext $context): void
    {
        $this->mutate($context, fn (array $d) => ['multiple' => ! $d['multiple']] + $d);
    }

    public function togglePin(BotContext $context): void
    {
        $this->mutate($context, fn (array $d) => ['pin' => ! $d['pin']] + $d);
    }

    public function toggleChannel(BotContext $context, string $key): void
    {
        if (! isset(PostChannels::targets($context->tenant)[$key])) {
            $context->bot->answerCallbackQuery(text: 'این کانال دیگر در فهرست کانال‌های فروشگاه نیست.', show_alert: true);

            return;
        }
        $this->mutate($context, function (array $d) use ($key) {
            $d['channels'] = in_array($key, $d['channels'], true)
                ? array_values(array_diff($d['channels'], [$key]))
                : [...$d['channels'], $key];

            return $d;
        });
    }

    public function audienceMenu(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $current = $this->draftOf($context->user())['seg'];
        $kb = InlineKeyboardMarkup::make();
        foreach (self::SEGMENTS as $seg) {
            if (! Segment::availableIn($context->tenant, $seg)) {
                continue;
            }
            $count = Segment::reachable($context->tenant, $seg)->count();
            $kb->addRow(InlineKeyboardButton::make(
                ($seg === $current ? '✔️ ' : '').Segment::label($seg, $context->tenant).' ('.Num::persian((string) $count).' نفر)',
                callback_data: 'pollaudset:'.$seg,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make(($current === null ? '✔️ ' : '').'🚫 برای مشتری‌ها ارسال نشود', callback_data: 'pollaudset:none'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'polldraft'));

        $this->show($context, Ui::screen('👥 مشتری‌ها',
            'نظرسنجی برای کدام مشتری‌ها فوروارد شود؟',
            'کسانی که ربات را بلاک کرده‌اند شمرده نمی‌شوند.',
        ), $kb);
    }

    public function pickAudience(BotContext $context, string $seg): void
    {
        if ($seg !== 'none' && (! in_array($seg, self::SEGMENTS, true) || ! Segment::availableIn($context->tenant, $seg))) {
            $context->bot->answerCallbackQuery(text: 'این گروه مخاطب معتبر نیست.', show_alert: true);

            return;
        }
        $this->mutate($context, fn (array $d) => ['seg' => $seg === 'none' ? null : $seg] + $d);
    }

    /** «🧪 پیش‌نمایش»: the real poll, in the admin's own chat — what the customers will see. */
    public function testSend(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $draft = $this->draftOf($context->user());
        if (count($draft['options']) < 2) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی دست‌کم دو گزینه لازم دارد.', show_alert: true);

            return;
        }
        try {
            $this->sendPoll($context, $draft, $context->telegramId());
            $context->bot->answerCallbackQuery(text: 'پیش‌نمایش فقط برای خودتان ارسال شد 🧪');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: '⚠️ تلگرام پیش‌نمایش را نپذیرفت: '.Ui::clip($e->getMessage(), 120), show_alert: true);
        }
        $this->draft($context, edit: false);
    }

    public function discard(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::DRAFT => null, 'awaiting' => null])]);
        $context->bot->answerCallbackQuery(text: 'پیش‌نویس دور انداخته شد.');
        $this->index($context);
    }

    // ── Publishing ──────────────────────────────────────────────────────────────────────────

    public function confirm(BotContext $context): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $draft = $this->draftOf($context->user());
        $channels = PostChannels::resolve($context->tenant, $draft['channels']);
        if (count($draft['options']) < 2) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی دست‌کم دو گزینه لازم دارد.', show_alert: true);

            return;
        }
        if ($channels === [] && $draft['seg'] === null) {
            $context->bot->answerCallbackQuery(text: 'هنوز مقصدی انتخاب نکرده‌اید: دست‌کم یک کانال یا یک گروه از مشتری‌ها را انتخاب کنید.', show_alert: true);

            return;
        }

        $count = $draft['seg'] === null ? 0 : Segment::reachable($context->tenant, $draft['seg'])->count();
        $lines = [
            Ui::field('📣', 'کانال‌ها', $channels === [] ? 'هیچ‌کدام' : implode('، ', array_column($channels, 'title'))),
            Ui::field('👥', 'مشتری‌ها', $draft['seg'] === null ? 'ارسال نمی‌شود' : Segment::label($draft['seg'], $context->tenant).' — '.Num::persian((string) $count).' نفر'),
            '',
            'نظرسنجی منتشرشده پس گرفته نمی‌شود؛ فقط می‌شود بستش.',
        ];

        $kb = InlineKeyboardMarkup::make();
        if ($channels !== [] && $this->degradesInChannel($context, $draft)) {
            $lines[] = '';
            $lines[] = '⚠️ این ربات نمی‌تواند ایموجی پریمیوم را مستقیم در کانال بگذارد؛ تلگرام آن‌ها را ساده می‌کند. '
                .'اگر از چت خودتان در کانال فوروارد شود، ایموجی‌های سؤال و گزینه‌ها پریمیوم می‌مانند، اما بالای پست «فورواردشده از ربات» نوشته می‌شود.';
            $kb->addRow(InlineKeyboardButton::make('↪️ فوروارد در کانال (ایموجی پریمیوم)', callback_data: 'pollgo:forward', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('📮 ارسال مستقیم (ایموجی ساده)', callback_data: 'pollgo:direct'));
        } else {
            $kb->addRow(InlineKeyboardButton::make('✅ انتشار', callback_data: 'pollgo:direct', style: Ui::CONFIRM));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'polldraft'));

        $this->show($context, Ui::screen('🚀 انتشار نظرسنجی', ...$lines), $kb);
    }

    public function publish(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        // Off the admin row before anything is sent, so a double tap cannot publish the poll twice.
        $draft = $this->claimDraft($admin);
        if ($draft === null || count($draft['options'] ?? []) < 2) {
            $context->bot->answerCallbackQuery(text: 'پیش‌نویسی برای انتشار نیست.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery(text: 'در حال انتشار...');

        $tenant = $context->tenant;
        $channels = PostChannels::resolve($tenant, $draft['channels']);
        $results = [];
        $source = null;

        // The original: the first channel that accepts it, unless the admin asked for the forward route.
        if ($mode !== 'forward') {
            foreach ($channels as $i => $channel) {
                try {
                    $source = PremiumEmoji::inChannel(fn () => $this->sendPoll($context, $draft, $channel['id']));
                    $results[$i] = ['message_id' => (int) $source->message_id, 'error' => null];
                    break;
                } catch (Throwable $e) {
                    $results[$i] = ['message_id' => null, 'error' => $this->reason($e)];
                }
            }
        }
        if ($source === null) {
            try {
                $context->bot->sendMessage(chat_id: $context->telegramId(), text: '👇 نسخهٔ اصلی نظرسنجی — نتیجه را این‌جا و در «📊 نظرسنجی» می‌بینید.');
                $source = $this->sendPoll($context, $draft, $context->telegramId());
            } catch (Throwable $e) {
                report($e);
                $this->saveDraft($admin, $draft);
                $context->bot->sendMessage(
                    text: '⚠️ تلگرام نظرسنجی را نپذیرفت و چیزی منتشر نشد: '.Ui::clip($this->reason($e), 200)."\n\nپیش‌نویس سر جایش است.",
                    reply_markup: $this->backTo('polldraft', '🔙 بازگشت'),
                );

                return;
            }
        }

        // Everywhere else is a forward of that one message.
        foreach ($channels as $i => $channel) {
            if (isset($results[$i])) {
                continue;
            }
            try {
                $sent = $context->bot->forwardMessage(chat_id: $channel['id'], from_chat_id: $source->chat->id, message_id: $source->message_id);
                $results[$i] = ['message_id' => (int) $sent?->message_id, 'error' => null];
            } catch (Throwable $e) {
                $results[$i] = ['message_id' => null, 'error' => $this->reason($e)];
            }
        }

        $published = [];
        foreach ($channels as $i => $channel) {
            $result = $results[$i] ?? ['message_id' => null, 'error' => 'ارسال نشد'];
            if ($draft['pin'] && $result['message_id']) {
                try {
                    $context->bot->pinChatMessage(chat_id: $channel['id'], message_id: $result['message_id'], disable_notification: true);
                } catch (Throwable $e) {
                    $result['error'] = 'منتشر شد، اما سنجاق نشد: '.$this->reason($e);
                }
            }
            $published[] = ['id' => $channel['id'], 'title' => $channel['title']] + $result;
        }

        $count = 0;
        $ref = null;
        if ($draft['seg'] !== null) {
            $count = Segment::reachable($tenant, $draft['seg'])->count();
            $ref = BroadcastControl::mint($tenant->id);
            dispatch((new BroadcastMessageJob(
                tenantId: $tenant->id,
                telegramIds: [],
                message: '',
                adminChatId: $context->telegramId(),
                copyFromChatId: (int) $source->chat->id,
                copyMessageId: (int) $source->message_id,
                segment: $draft['seg'],
                forward: true,
            ))->withRef($ref));
        }

        $poll = Poll::create([
            'tenant_id' => $tenant->id,
            // Without the poll object its id is unknown, and results cannot be matched; the message
            // reference still lets «🔒 بستن» stop it.
            'poll_id' => (string) ($source->poll?->id ?? 'msg:'.$source->chat->id.':'.$source->message_id),
            'question' => $draft['question'],
            'description' => $draft['description'],
            'options' => array_map(fn (string $o) => ['text' => $o, 'votes' => 0], $draft['options']),
            'multiple' => (bool) $draft['multiple'],
            'source_chat_id' => (int) $source->chat->id,
            'source_message_id' => (int) $source->message_id,
            'channels' => $published,
            'segment' => $draft['seg'],
            'broadcast_ref' => $ref,
            'recipients' => $count,
            'created_by' => $context->telegramId(),
        ]);
        AuditLog::record($tenant->id, 'poll.published', $context->telegramId(), $poll, [
            'channels' => count($published), 'segment' => $draft['seg'], 'recipients' => $count, 'mode' => $mode,
        ]);

        $lines = [];
        foreach ($published as $p) {
            $lines[] = ($p['error'] === null ? '✅ ' : '⚠️ ').$p['title'].($p['error'] === null ? '' : ' — '.$p['error']);
        }
        if ($draft['seg'] !== null) {
            $lines[] = '📤 فوروارد برای '.Num::persian((string) $count).' مشتری آغاز شد؛ گزارش پایانش جدا می‌رسد.';
        }
        $context->bot->sendMessage(
            text: Ui::screen('📊 نظرسنجی منتشر شد', ...$lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📊 دیدن نتیجه', callback_data: 'pollv:'.$poll->id))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:polls')),
        );
    }

    // ── One poll: the result, closing, deleting ─────────────────────────────────────────────

    public function view(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $poll = Poll::find($id);
        if ($poll === null) {
            $this->show($context, 'این نظرسنجی پیدا نشد.', $this->backTo('admin:polls'));

            return;
        }

        $total = max(1, $this->ballots($poll));
        $lines = ['❓ '.$poll->question, ''];
        foreach ($poll->options as $option) {
            $votes = (int) $option['votes'];
            $lines[] = $option['text'];
            $lines[] = Ui::bar($votes / $total).' '.Num::persian((string) $votes).' رأی ('.Num::persian((string) (int) round(100 * $votes / $total)).'٪)';
        }
        $lines[] = '';
        $lines[] = Ui::field('👥', 'رأی‌دهندگان', Num::persian((string) $poll->total_voters));
        $lines[] = Ui::field('📌', 'وضعیت', $poll->isClosed() ? 'بسته شده' : 'باز');
        foreach ($poll->channels ?? [] as $channel) {
            $lines[] = ($channel['error'] === null ? '📣 ' : '⚠️ ').$channel['title'].($channel['error'] === null ? '' : ' — '.$channel['error']);
        }
        if ($poll->segment !== null) {
            $lines[] = Ui::field('📤', 'فوروارد به', Segment::label($poll->segment, $context->tenant).' — '.Num::persian((string) $poll->recipients).' نفر');
        }

        $kb = InlineKeyboardMarkup::make();
        if (! $poll->isClosed()) {
            $kb->addRow(
                InlineKeyboardButton::make('🔄 به‌روزرسانی', callback_data: 'pollv:'.$poll->id),
                InlineKeyboardButton::make('🔒 بستن نظرسنجی', callback_data: 'pollcloseask:'.$poll->id),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف از فهرست', callback_data: 'polldelask:'.$poll->id))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:polls'));

        $this->show($context, Ui::screen('📊 نتیجهٔ نظرسنجی', ...$lines), $kb);
    }

    public function askClose(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (($poll = Poll::find($id)) === null) {
            $context->bot->answerCallbackQuery(text: 'این نظرسنجی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $this->show($context, Ui::screen('🔒 بستن نظرسنجی',
            'بعد از بستن، هیچ‌کس — در کانال یا در چت خودش — دیگر نمی‌تواند رأی بدهد و نتیجهٔ نهایی برای همه نمایش داده می‌شود.',
            'این کار برگشت ندارد.',
        ), InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔒 بله، ببند', callback_data: 'pollclose:'.$poll->id, style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'pollv:'.$poll->id)));
    }

    public function close(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (($poll = Poll::find($id)) === null) {
            $context->bot->answerCallbackQuery(text: 'این نظرسنجی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $poll->isClosed()) {
            try {
                $final = $context->bot->stopPoll(chat_id: $poll->source_chat_id, message_id: $poll->source_message_id);
                if ($final !== null) {
                    $this->applyResult($poll, $final);
                }
            } catch (Throwable $e) {
                // A source message that is gone cannot be stopped, and its poll cannot be voted on any
                // more through it either — but the forwards still can, so say so instead of pretending.
                $context->bot->answerCallbackQuery(text: '⚠️ تلگرام بستن را نپذیرفت: '.Ui::clip($this->reason($e), 150), show_alert: true);

                return;
            }
            $poll->update(['closed_at' => now()]);
            AuditLog::record($context->tenant->id, 'poll.closed', $context->telegramId(), $poll, ['voters' => $poll->total_voters]);
        }
        $context->bot->answerCallbackQuery(text: 'نظرسنجی بسته شد.');
        $this->view($context, $poll->id);
    }

    public function askDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (($poll = Poll::find($id)) === null) {
            $context->bot->answerCallbackQuery(text: 'این نظرسنجی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $this->show($context, Ui::screen('🗑 حذف از فهرست',
            'فقط از فهرست این‌جا حذف می‌شود؛ پست کانال و پیام‌هایی که برای مشتری‌ها رفته سر جایشان می‌مانند.',
            'بعد از حذف، نتیجهٔ رأی‌های تازه دیگر این‌جا ثبت نمی‌شود.',
        ), InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: 'polldel:'.$poll->id, style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'pollv:'.$poll->id)));
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (($poll = Poll::find($id)) !== null) {
            AuditLog::record($context->tenant->id, 'poll.deleted', $context->telegramId(), $poll, ['question' => PremiumEmoji::strip($poll->question)]);
            $poll->delete();
        }
        $context->bot->answerCallbackQuery(text: 'از فهرست حذف شد.');
        $this->index($context);
    }

    /**
     * Telegram's `poll` update: the new state of a poll this bot sent, after any vote anywhere.
     *
     * Previews in the admin's chat are polls too, and have no row — they are ignored, as is anything
     * the bot did not publish from here.
     */
    public function updated(BotContext $context): void
    {
        $state = $context->bot->update()?->poll;
        if ($state === null || ($poll = Poll::where('poll_id', (string) $state->id)->first()) === null) {
            return;
        }
        $this->applyResult($poll, $state);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────────

    /** @param  \SergiX44\Nutgram\Telegram\Types\Poll\Poll  $state */
    private function applyResult(Poll $poll, $state): void
    {
        $options = $poll->options;
        foreach ($state->options ?? [] as $i => $option) {
            if (isset($options[$i])) {
                $options[$i]['votes'] = (int) $option->voter_count;
            }
        }
        $poll->update([
            'options' => $options,
            'total_voters' => (int) $state->total_voter_count,
            'closed_at' => ($state->is_closed && $poll->closed_at === null) ? now() : $poll->closed_at,
        ]);
    }

    /** What the percentages are OF: the voters, or — when one voter may tick several — all the ticks. */
    private function ballots(Poll $poll): int
    {
        return $poll->multiple
            ? (int) array_sum(array_column($poll->options, 'votes'))
            : (int) $poll->total_voters;
    }

    /**
     * The poll as Telegram receives it. Every text goes out with its `<tg-emoji>` tags and no parse
     * mode: the emoji normalizer escapes around the tags and sets each field's own parse mode, or
     * reduces the tags to glyphs where this shop cannot send premium emoji (PremiumEmoji::rewrite).
     *
     * @param  array<string,mixed>  $draft
     */
    private function sendPoll(BotContext $context, array $draft, int|string $chatId): Message
    {
        $options = array_map(fn (string $o) => ['text' => $o], $draft['options']);

        $message = $context->bot->sendPoll(
            question: $draft['question'],
            options: $options,
            chat_id: $chatId,
            is_anonymous: true,
            allows_multiple_answers: (bool) $draft['multiple'],
            description: $draft['description'],
        );
        // Only a missing MESSAGE is a failure. A message without its poll object was still sent, and
        // treating it as a failure would send the poll a second time somewhere else.
        if (! $message instanceof Message) {
            throw new \RuntimeException('Telegram did not return the message it sent');
        }

        return $message;
    }

    /** @param  array<string,mixed>  $draft */
    private function degradesInChannel(BotContext $context, array $draft): bool
    {
        return PremiumEmoji::degradesInChannel(
            $context->tenant,
            implode("\n", [$draft['question'], (string) $draft['description'], ...$draft['options']]),
        );
    }

    private function lengthError(string $text, int $max, string $noun): ?string
    {
        $length = mb_strlen(PremiumEmoji::strip($text));
        if ($length === 0) {
            return $noun.' نمی‌تواند خالی باشد. دوباره بفرستید.';
        }
        if ($length > $max) {
            return $noun.' حداکثر '.Num::persian((string) $max).' کاراکتر می‌تواند باشد؛ این یکی '.Num::persian((string) $length).' کاراکتر است. کوتاه‌ترش کنید و دوباره بفرستید.';
        }

        return null;
    }

    private function questionPrompt(): string
    {
        return "❓ سؤال نظرسنجی را بفرستید.\n\nحداکثر ".Num::persian((string) self::QUESTION_MAX).' کاراکتر. ایموجی پریمیوم هم می‌توانید بگذارید.';
    }

    private function askDescription(BotContext $context, BotUser $user, int $step, bool $edit = false): void
    {
        $this->ask($context, $user, 'polld',
            "📝 توضیح زیر سؤال را بفرستید — مثلاً این‌که این نظرسنجی برای چیست.\n\nحداکثر ".Num::persian((string) self::DESCRIPTION_MAX).' کاراکتر. اگر لازم نیست، «⏭ بدون توضیح» را بزنید.',
            $step, $step > 0 ? 3 : 0, edit: $edit,
            extraRows: [[InlineKeyboardButton::make('⏭ بدون توضیح', callback_data: 'polldescclear')]],
        );
    }

    /** @param  array<string,mixed>  $draft */
    private function afterDescription(BotContext $context, BotUser $user, array $draft, bool $edit = false): void
    {
        if ($draft['stage'] === 'description') {
            $draft['stage'] = 'options';
            $this->saveDraft($user, $draft);
            $this->askOption($context, $user, edit: $edit, step: 3);

            return;
        }
        $this->saveDraft($user, $draft);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $this->draft($context, edit: $edit);
    }

    private function askOption(BotContext $context, BotUser $user, bool $edit = false, int $step = 0): void
    {
        $draft = $this->draftOf($user);
        $n = count($draft['options']);
        $written = [];
        foreach ($draft['options'] as $i => $option) {
            $written[] = Num::persian((string) ($i + 1)).'. '.$option;
        }
        $rows = $draft['stage'] === 'options' && $n >= 2
            ? [[InlineKeyboardButton::make('✅ گزینه‌ها کافی است', callback_data: 'polldone')]]
            : [];

        $this->ask($context, $user, 'pollopt',
            ($written !== [] ? implode("\n", $written)."\n\n" : '')
                .'🔘 گزینهٔ '.Num::persian((string) ($n + 1)).' را بفرستید.'
                ."\n\nهر گزینه حداکثر ".Num::persian((string) self::OPTION_MAX).' کاراکتر؛ دست‌کم ۲ و حداکثر '.Num::persian((string) self::MAX_OPTIONS).' گزینه.',
            $step, $step > 0 ? 3 : 0, edit: $edit, extraRows: $rows,
        );
    }

    /** @param  callable(array<string,mixed>): array<string,mixed>  $change */
    private function mutate(BotContext $context, callable $change): void
    {
        if (! $this->requireDraft($context)) {
            return;
        }
        $user = $context->user();
        $this->saveDraft($user, $change($this->draftOf($user)));
        $context->bot->answerCallbackQuery();
        $this->draft($context);
    }

    private function requireDraft(BotContext $context): bool
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return false;
        }
        if ($this->draftOf($context->user()) === null) {
            $context->bot->answerCallbackQuery(text: 'پیش‌نویس نظرسنجی پیدا نشد؛ از «➕ نظرسنجی تازه» شروع کنید.', show_alert: true);

            return false;
        }

        return true;
    }

    /** @return array<string,mixed>|null */
    private function draftOf(BotUser $user): ?array
    {
        $draft = $user->meta[self::DRAFT] ?? null;

        return is_array($draft) && isset($draft['options']) ? $draft : null;
    }

    /** @param  array<string,mixed>  $draft */
    private function saveDraft(BotUser $user, array $draft): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], [self::DRAFT => $draft])]);
    }

    /** @return array<string,mixed>|null */
    private function claimDraft(BotUser $admin): ?array
    {
        return DB::transaction(function () use ($admin) {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            $draft = $locked?->meta[self::DRAFT] ?? null;
            if (! is_array($draft) || $draft === []) {
                return null;
            }
            $locked->update(['meta' => array_merge($locked->meta ?? [], [self::DRAFT => null])]);
            $admin->refresh();

            return $draft;
        });
    }

    private function reason(Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'not enough rights'), str_contains($message, 'CHAT_ADMIN_REQUIRED') => 'ربات در این کانال دسترسی «ارسال پیام» ندارد',
            str_contains($message, 'chat not found') => 'کانال پیدا نشد؛ ربات هنوز عضو آن است؟',
            default => Ui::clip($message, 120),
        };
    }

    private function show(BotContext $context, string $text, InlineKeyboardMarkup $kb, bool $edit = true): void
    {
        if ($edit && $context->bot->callbackQuery() !== null) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }
}
