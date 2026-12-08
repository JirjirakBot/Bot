<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\RequiredChannels;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🚪 خروج از کانال اجباری» — a customer left one of the shop's required channels.
 *
 * Telegram tells the bot (a `chat_member` update) for every chat it administers, and a required
 * channel is one: the forced-join check cannot work otherwise. Nutgram's setWebhook already asks for
 * that update type, so this needed a handler, not a webhook change.
 *
 * The admins hear about it with the customer's file one tap away and a ready «come back» message —
 * plain, or with a small one-use discount — sent to the customer's private chat by a button, so the
 * seller who wants to win somebody back does not have to write it.
 *
 * Off by default (a busy channel loses people every day and not every shop wants each one announced);
 * the switch lives with the other admin alerts on «🔔 اعلان‌ها».
 */
final class ChannelLeaveScreen extends BotScreen
{
    public const SWITCH = 'notify_channel_leave';

    /** The win-back code: small, one use, a few days — a reason to come back, not a price cut. */
    public const OFFER_PERCENT = 10;

    public const OFFER_DAYS = 3;

    public const META = 'left_channels';

    public function changed(BotContext $context): void
    {
        $update = $context->bot->chatMember();
        $tenant = $context->tenant;
        if ($update === null) {
            return;
        }

        $who = $update->new_chat_member->user ?? null;
        // Membership read the way the forced-join check reads it (RequiredChannels::isMember): a
        // restricted member with is_member false is OUT, so restricted→restricted can be a leave and
        // restricted(out)→left is not one.
        if ($who === null || ($who->is_bot ?? false)
            || ! RequiredChannels::isMember($update->old_chat_member)
            || RequiredChannels::isMember($update->new_chat_member)) {
            return;
        }

        $channel = self::requiredChannel($tenant, $update->chat);
        if ($channel === null) {
            return;
        }

        // The membership the menu trusts for a few minutes is wrong now; ask Telegram next time —
        // whether or not anybody asked to be told about leaves.
        Cache::forget('joined:'.$tenant->id.':'.(int) $who->id.':'.$channel['chat']);

        if (! Switches::enabled($tenant, self::SWITCH)) {
            return;
        }

        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) $who->id)->first();
        // The shop removed them itself — a ban kicks the banned customer from every required channel
        // (ChannelModeration) — and «come back, here is a discount» is the opposite of what it meant.
        if ($customer?->is_banned) {
            return;
        }
        $name = trim(($who->first_name ?? '').' '.($who->last_name ?? '')) ?: 'کاربر';
        $key = self::key($channel['chat']);

        $lines = [
            Ui::field('👤', 'کاربر', e($name).(($who->username ?? null) ? ' (@'.e($who->username).')' : '')),
            Ui::field('🆔', 'آیدی', '<code>'.(int) $who->id.'</code>'),
            Ui::field('📢', 'کانال', e($channel['title'])),
        ];
        $kb = null;
        if ($customer) {
            $paid = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $customer->id)->sales();
            $lines[] = Ui::field('🛒', 'خریدها', Num::persian((string) (clone $paid)->count()).' سفارش · '.Ui::toman((int) (clone $paid)->sum('amount')));
            // One record PER channel: leaving two used to overwrite one, so the first alert's button
            // wrote about the second channel, and a later leave reset the «already sent» guard.
            $left = (array) ($customer->meta[self::META] ?? []);
            $left[$key] = ['title' => $channel['title'], 'url' => $channel['url'], 'at' => now()->toIso8601String()]
                + array_intersect_key((array) ($left[$key] ?? []), ['sent_at' => true]);
            $customer->update(['meta' => array_merge($customer->meta ?? [], [self::META => $left])]);
            $offer = self::OFFER_PERCENT;
            $kb = InlineKeyboardMarkup::make()
                ->addRow(NoticeAction::button('👤 پروندهٔ مشتری', "auser:{$customer->id}"))
                ->addRow(
                    InlineKeyboardButton::make('💌 پیام برگشت', callback_data: "chlback:{$customer->id}:0:{$key}"),
                    InlineKeyboardButton::make('🎁 پیام + کد '.Num::persian((string) self::OFFER_PERCENT).'٪', callback_data: "chlback:{$customer->id}:{$offer}:{$key}"),
                );
        } else {
            $lines[] = 'این کاربر هنوز ربات را استارت نکرده است.';
        }

        AdminNotifier::send($tenant, Ui::screen('🚪 خروج از کانال اجباری', ...$lines), $kb, null, 'HTML');
    }

    /** «💌 پیام برگشت» — the ready message to the customer's private chat, once per channel left. */
    public function winBack(BotContext $context, int $userId, int $percent, string $key): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }

        $customer = BotUser::where('tenant_id', $context->tenant->id)->find($userId);
        $left = $customer?->meta[self::META][$key] ?? null;
        if (! $customer || ! is_array($left)) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد.', show_alert: true);

            return;
        }
        if ($customer->is_banned) {
            $context->bot->answerCallbackQuery(text: 'این کاربر مسدود است.', show_alert: true);

            return;
        }
        // The alert reaches every admin (or the ops group): two taps together must send ONE message
        // and mint one code, so the claim is atomic and comes before anything else.
        if (! empty($left['sent_at']) || ! Cache::add("chlback:{$customer->id}:{$key}:".($left['at'] ?? ''), 1, now()->addDays(30))) {
            $context->bot->answerCallbackQuery(text: 'پیام برگشت قبلاً برای این کاربر فرستاده شده است.', show_alert: true);

            return;
        }

        $result = $this->sendReturnMessage($context, $customer, $left, $percent, $key);
        if (! $result['ok']) {
            // Nobody received the code, so nobody may use it — and the claim is released so the admin
            // can try again (or reach them another way).
            Cache::forget("chlback:{$customer->id}:{$key}:".($left['at'] ?? ''));
        }
        $context->bot->answerCallbackQuery(text: $result['alert'], show_alert: true);
    }

    /**
     * Build and send the «come back» message to the customer's private chat, and record it.
     *
     * Split out of winBack(). The caller owns the once-only claim.
     *
     * @param  array<string, mixed>  $left  the customer's `left_channels` record for this channel
     * @return array{ok: bool, alert: string, gone: bool} `gone`: Telegram said the person cannot be written to
     */
    public function sendReturnMessage(BotContext $context, BotUser $customer, array $left, int $percent, string $key): array
    {
        $percent = $percent > 0 ? self::OFFER_PERCENT : 0;
        $code = $percent > 0 ? OfferCode::issuePercent($context->tenant, 'BACK', $percent, self::OFFER_DAYS, for: $customer) : null;

        $name = trim((string) $customer->first_name) ?: 'دوست عزیز';
        $text = '👋 سلام '.e($name).'!'."\n"
            .'دیدیم از کانال «'.e((string) $left['title']).'» بیرون رفتی؛ جایت خالی است 🌱'."\n"
            .'برگرد تا خبرها، آموزش‌ها و تخفیف‌های تازه را از دست ندهی.'
            .($code ? "\n\n🎁 به‌عنوان هدیهٔ برگشت، این کد ".Num::persian((string) $percent).'٪ مخصوص توست:'."\n"
                .'<code>'.e($code->code).'</code>'."\n"
                .'تا '.Num::persian((string) self::OFFER_DAYS).' روز هنگام خرید وارد کن.' : '');

        $kb = filled($left['url'] ?? null)
            ? InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('📢 برگشت به کانال', url: (string) $left['url']))
            : null;

        try {
            $context->bot->sendMessage(text: $text, chat_id: (int) $customer->telegram_id, parse_mode: 'HTML', reply_markup: $kb);
        } catch (\Throwable $e) {
            // A customer who blocked the bot is the answer the admin is shown, not a fault.
            $gone = TelegramSender::recipientGone($e);
            if (! $gone) {
                report($e);
            }
            $code?->update(['is_active' => false]);

            return ['ok' => false, 'gone' => $gone, 'alert' => 'ارسال نشد؛ ممکن است کاربر ربات را بلاک کرده یا هرگز در خصوصی استارت نکرده باشد.'];
        }

        $all = (array) ($customer->fresh()->meta[self::META] ?? []);
        $all[$key] = ($all[$key] ?? $left) + ['sent_at' => now()->toIso8601String()];
        $customer->update(['meta' => array_merge($customer->fresh()->meta ?? [], [self::META => $all])]);
        AuditLog::record($context->tenant->id, 'channel.winback', (int) $context->bot->userId(), $customer, array_filter([
            'code' => $code?->code,
        ]));

        return [
            'ok' => true, 'gone' => false,
            'alert' => $code ? '✅ پیام برگشت با کد '.$code->code.' فرستاده شد.' : '✅ پیام برگشت فرستاده شد.',
        ];
    }

    /** A short, callback-safe name for one required channel. */
    private static function key(int|string $chat): string
    {
        return substr(md5((string) $chat), 0, 8);
    }

    /** @return array{chat:int|string, title:string, url:?string}|null the required channel this chat is */
    private static function requiredChannel(Tenant $tenant, mixed $chat): ?array
    {
        $id = (int) ($chat->id ?? 0);
        $username = strtolower(ltrim((string) ($chat->username ?? ''), '@'));

        foreach (RequiredChannels::all($tenant) as $row) {
            $match = $row['private']
                ? (int) $row['chat'] === $id
                : ($username !== '' && strtolower(ltrim((string) $row['chat'], '@')) === $username);
            if ($match) {
                return ['chat' => $row['chat'], 'title' => (string) ($chat->title ?? $row['title']), 'url' => $row['url']];
            }
        }

        return null;
    }

    private static function status(mixed $status): ?string
    {
        return $status instanceof \BackedEnum ? (string) $status->value : ($status === null ? null : (string) $status);
    }
}
