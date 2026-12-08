<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📋 پاسخ‌های آماده» — the three answers a support desk gives all day.
 *
 * Every shop's ticket queue is the same three questions: how do I connect, why is it slow, I renewed
 * and nothing happened. An operator types those answers from scratch a dozen times a day, which is
 * slow, and — worse — types them slightly differently each time, so two customers with the same
 * problem get two different instructions and one of them is the old one.
 *
 * Deliberately per-shop text rather than anything the bot ships with: the right answer to «چطور وصل
 * شوم» names THIS shop's app, THIS shop's channel and THIS shop's panel. A default would be wrong
 * everywhere and confidently so.
 *
 * ── Stored on the tenant, not in a table ────────────────────────────────────────────────────
 *
 * A handful of short strings that are read together, written rarely, and never queried across shops.
 * `branding['canned_replies']` is exactly the shape the shop's other small lists use, and it costs no
 * migration and no join on the screen that matters (the reply picker, which an operator opens mid-
 * conversation and must not wait for).
 */
class CannedReplyScreen extends BotScreen
{
    /**
     * How many a shop may keep.
     *
     * Small on purpose. A picker with forty entries is a search problem, and the value of this
     * feature is that the answer is one tap away — past about eight, reading the list costs more
     * than typing the reply.
     */
    public const MAX = 8;

    /** Titles are button labels, bodies are Telegram messages. */
    private const MAX_TITLE = 40;

    private const MAX_BODY = 1500;

    /**
     * This shop's saved replies, normalised.
     *
     * @return list<array{title:string, body:string}>
     */
    public static function all(Tenant $tenant): array
    {
        $raw = $tenant->branding['canned_replies'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $body = trim((string) ($row['body'] ?? ''));
            if ($title === '' || $body === '') {
                continue;
            }
            $out[] = ['title' => mb_substr($title, 0, self::MAX_TITLE), 'body' => mb_substr($body, 0, self::MAX_BODY)];
        }

        return array_slice($out, 0, self::MAX);
    }

    /** @param  list<array{title:string, body:string}>  $replies */
    private static function save(Tenant $tenant, array $replies): void
    {
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'canned_replies' => array_values(array_slice($replies, 0, self::MAX)),
        ])]);
        $tenant->refresh();
    }

    // ── the shop's own list ─────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $replies = self::all($context->tenant);

        $kb = InlineKeyboardMarkup::make();
        foreach ($replies as $i => $reply) {
            $kb->addRow(
                InlineKeyboardButton::make('📋 '.Ui::label($reply['title'], 28), callback_data: "cannedv:{$i}"),
                InlineKeyboardButton::make('🗑', callback_data: "canneddelask:{$i}", style: Ui::DESTRUCTIVE),
            );
        }

        if (count($replies) < self::MAX) {
            $kb->addRow(InlineKeyboardButton::make('➕ پاسخ آماده جدید', callback_data: 'cannednew', style: Ui::PRIMARY));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));

        $lines = [
            'پاسخ‌هایی که هر روز تکرار می‌شوند را اینجا ذخیره کنید؛ هنگام پاسخ به تیکت با یک تپ فرستاده می‌شوند.',
            '',
            Ui::field('📋', 'ذخیره‌شده', Num::persian((string) count($replies)).' از '.Num::persian((string) self::MAX)),
        ];
        if ($replies === []) {
            $lines[] = '';
            $lines[] = 'هنوز پاسخ آماده‌ای ندارید. سه تای اول معمولاً این‌هاست: «آموزش اتصال»، «سرعت کم»، «تمدید کردم فعال نشد».';
        }

        $context->bot->editMessageText(text: Ui::screen('📋 پاسخ‌های آماده', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function view(BotContext $context, int $index): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $reply = self::all($context->tenant)[$index] ?? null;
        if (! $reply) {
            $context->bot->answerCallbackQuery(text: 'این پاسخ آماده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('📋 '.$reply['title'], $reply['body']),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✏️ عنوان', callback_data: "cannededit:{$index}:title"),
                    InlineKeyboardButton::make('✏️ متن', callback_data: "cannededit:{$index}:body"),
                )
                ->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "canneddelask:{$index}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:canned')),
        );
        $context->bot->answerCallbackQuery();
    }

    // ── editing one, a field at a time ──────────────────────────────────

    /**
     * «✏️ متن» — fix a saved reply in place.
     *
     * Without this, a reply with one wrong sentence was «delete it, start the two-step wizard again,
     * retype the paragraph». A support text is tuned over weeks — an app renamed, a channel moved —
     * and the tuning has to be cheaper than the retyping or it does not happen.
     */
    public function askEdit(BotContext $context, int $index, string $field): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        if (! in_array($field, ['title', 'body'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $reply = self::all($context->tenant)[$index] ?? null;
        if (! $reply) {
            $context->bot->answerCallbackQuery(text: 'این پاسخ آماده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "cannedset:{$field}:{$index}");
        $context->bot->editMessageText(
            text: $field === 'title'
                ? "✏️ عنوان تازه\n━━━━━━━━━━━━━━\nفعلی: «{$reply['title']}»\n\nعنوان کوتاه تازه را بفرستید:"
                : "✏️ متن تازه\n━━━━━━━━━━━━━━\nمتن فعلی:\n".Ui::label($reply['body'], 300)."\n\nمتن کامل تازه را بفرستید؛ جای متن فعلی را می‌گیرد:",
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveEdit(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'tickets')) {
            return;
        }

        [$field, $index] = array_pad(explode(':', $payload, 2), 2, '');
        $index = (int) $index;
        $replies = self::all($context->tenant);
        if (! in_array($field, ['title', 'body'], true) || ! isset($replies[$index])) {
            $context->bot->sendMessage(text: 'این پاسخ آماده پیدا نشد.', reply_markup: $this->backTo('admin:canned'));

            return;
        }

        $value = trim($value);
        if ($value === '') {
            $this->reask($context, $admin, "cannedset:{$field}:{$index}", $field === 'title'
                ? '❌ عنوان خالی بود. یک عنوان کوتاه بفرستید:'
                : '❌ متن خالی بود. متن پاسخ را بفرستید:');

            return;
        }

        $replies[$index][$field] = mb_substr($value, 0, $field === 'title' ? self::MAX_TITLE : self::MAX_BODY);
        self::save($context->tenant, $replies);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);

        $context->bot->sendMessage(
            text: Ui::screen('✅ پاسخ آماده به‌روز شد', Ui::field('📋', 'عنوان', $replies[$index]['title'])),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📋 مشاهده', callback_data: "cannedv:{$index}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:canned')),
        );
    }

    // ── adding one, a field at a time ───────────────────────────────────

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        if (count(self::all($context->tenant)) >= self::MAX) {
            $context->bot->answerCallbackQuery(
                text: 'بیشتر از '.Num::persian((string) self::MAX).' پاسخ آماده نمی‌شود ذخیره کرد. یکی را حذف کنید.',
                show_alert: true,
            );

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['canned_wizard' => []])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'cannedtitle',
            "📋 پاسخ آماده جدید\n━━━━━━━━━━━━━━\nیک عنوان کوتاه بفرستید؛ همین روی دکمه دیده می‌شود:\nمثلاً «آموزش اتصال اندروید»",
            1, 2, edit: true,
        );
    }

    public function saveTitle(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'tickets')) {
            return;
        }

        $title = trim($value);
        if ($title === '') {
            $this->reask($context, $admin, 'cannedtitle', '❌ عنوان خالی بود. یک عنوان کوتاه بفرستید:');

            return;
        }

        $meta = $admin->meta ?? [];
        $meta['canned_wizard'] = ['title' => mb_substr($title, 0, self::MAX_TITLE)];
        $admin->update(['meta' => $meta]);

        $this->ask(
            $context, $admin->fresh() ?? $admin, 'cannedbody',
            "📋 متن پاسخ\n━━━━━━━━━━━━━━\nمتنی که برای مشتری فرستاده می‌شود را بنویسید.\nهمان‌طور که می‌نویسید ارسال می‌شود، پس چندخطی هم اشکالی ندارد:",
            2, 2,
        );
    }

    public function saveBody(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'tickets')) {
            return;
        }

        $body = trim($value);
        if ($body === '') {
            $this->reask($context, $admin, 'cannedbody', '❌ متن خالی بود. پاسخ را بنویسید:');

            return;
        }

        $title = trim((string) ($admin->meta['canned_wizard']['title'] ?? ''));
        if ($title === '') {
            // The wizard payload is gone — a restart, a cancel that raced, a stale step. Say so
            // rather than saving a reply with no name on it.
            $context->bot->sendMessage(text: 'این ویزارد دیگر معتبر نیست. دوباره از «📋 پاسخ‌های آماده» شروع کنید.', reply_markup: $this->backTo('admin:canned'));

            return;
        }

        $replies = self::all($context->tenant);
        $replies[] = ['title' => $title, 'body' => mb_substr($body, 0, self::MAX_BODY)];
        self::save($context->tenant, $replies);

        $meta = $admin->meta ?? [];
        unset($meta['canned_wizard'], $meta['awaiting'], $meta['awaiting_at']);
        $admin->update(['meta' => $meta]);

        $context->bot->sendMessage(
            text: Ui::screen('✅ پاسخ آماده ذخیره شد', Ui::field('📋', 'عنوان', $title)),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📋 پاسخ‌های آماده', callback_data: 'admin:canned')),
        );
    }

    /**
     * Asked before destroying, like every other collection delete in the bot.
     *
     * A saved reply is a paragraph somebody wrote and tuned; the 🗑 sits beside it on a list row, one
     * mis-tap from a text nobody has a copy of. The confirmation shows the body, so the answer to
     * «which one was this?» is on the screen where it is being decided.
     */
    public function confirmDelete(BotContext $context, int $index): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $reply = self::all($context->tenant)[$index] ?? null;
        if (! $reply) {
            $context->bot->answerCallbackQuery(text: 'این پاسخ آماده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف پاسخ آماده',
                Ui::field('📋', 'عنوان', $reply['title']),
                '',
                Ui::label($reply['body'], 300),
                '',
                'این متن حذف می‌شود و برگشتی ندارد. مطمئنید؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "canneddel:{$index}", style: Ui::DESTRUCTIVE),
                    InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:canned'),
                ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $index): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $replies = self::all($context->tenant);
        if (! isset($replies[$index])) {
            $context->bot->answerCallbackQuery(text: 'این پاسخ آماده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        unset($replies[$index]);
        self::save($context->tenant, array_values($replies));

        $context->bot->answerCallbackQuery(text: 'حذف شد ✅');
        $this->index($context);
    }

    // ── using one, mid-conversation ─────────────────────────────────────

    /** The picker, opened from the reply prompt on a specific ticket. */
    public function pick(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $replies = self::all($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach ($replies as $i => $reply) {
            $kb->addRow(InlineKeyboardButton::make('📋 '.Ui::label($reply['title'], 30), callback_data: "tcanned:{$ticketId}:{$i}"));
        }
        $kb->addRow(InlineKeyboardButton::make('✍️ خودم می‌نویسم', callback_data: "treply:{$ticketId}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aticket:{$ticketId}"));

        $context->bot->editMessageText(
            text: Ui::screen("📋 پاسخ آماده برای تیکت #{$ticketId}",
                $replies === []
                    ? 'هنوز پاسخ آماده‌ای ذخیره نکرده‌اید. از «👥 مشتریان و پشتیبانی» → «📋 پاسخ‌های آماده» اضافه کنید.'
                    : 'یکی را انتخاب کنید؛ همان متن برای مشتری فرستاده می‌شود و در تیکت ثبت می‌ماند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Send a saved reply as an ordinary admin reply.
     *
     * Routed through TicketAdminScreen::saveReply rather than posting here, so a canned answer is
     * the same event as a typed one: same thread entry, same delivery report to the operator, same
     * «✏️ ادامه گفتگو» button for the customer. A second write path would be a second set of rules
     * about what happens when the customer cannot be reached.
     */
    public function send(BotContext $context, int $ticketId, int $index): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $reply = self::all($context->tenant)[$index] ?? null;
        if (! $reply) {
            $context->bot->answerCallbackQuery(text: 'این پاسخ آماده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'فرستاده شد ✅');
        app(TicketAdminScreen::class)->saveReply($context, $context->user(), $ticketId, $reply['body']);
    }
}
