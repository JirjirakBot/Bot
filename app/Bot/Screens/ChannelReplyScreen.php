<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

/**
 * Answering a ticket by replying in the operator channel, without opening the bot.
 *
 * The support desk lives where the notifications already arrive. An operator sees «new ticket #41»
 * in the channel, taps reply on that message, types — and the customer gets it. No screen, no
 * navigation, no context switch, which is the difference between a ticket answered in a minute and
 * one answered when somebody next opens the admin menu.
 *
 * ── The arm expires, and that is the security model ─────────────────────────────────────────
 *
 * «Which ticket does this channel message belong to» is held in the cache with a TTL. Without the
 * expiry, an operator who armed a reply and got distracted would have their next unrelated channel
 * post delivered to a customer as a support answer, hours later — an accident that reaches a real
 * person and cannot be recalled.
 */
class ChannelReplyScreen extends BotScreen
{
    /** How long a reply armed from a channel stays claimable. */
    protected const CHANNEL_REPLY_TTL_SECONDS = 21600; // 6h

    /** Is this update happening inside a channel, where posts arrive with no author? */
    public function inChannelChat(BotContext $context): bool
    {
        $type = $context->bot->chat()?->type;

        return ($type instanceof ChatType ? $type->value : (string) $type) === ChatType::CHANNEL->value;
    }

    /** Remember that this channel was asked for a reply, and by whom. */
    public function arm(BotUser $admin, int $chatId, int $ticketId): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'channel_reply' => ['chat_id' => $chatId, 'ticket_id' => $ticketId, 'at' => now()->timestamp],
        ])]);
    }

    /**
     * The reply a channel is currently waiting for: [admin, ticketId], or null.
     *
     * The arm lives on the admin who tapped «✏️ پاسخ», so an anonymous channel post can still be
     * attributed to a real person. Only this tenant's admins can arm one, which is what keeps the
     * lookup to the admin list instead of a scan of every bot user.
     */
    public function pending(BotContext $context, int $chatId): ?array
    {
        $adminIds = array_map('intval', $context->tenant->branding['admin_ids'] ?? []);
        if ($adminIds === [] || $chatId === 0) {
            return null;
        }

        $admins = BotUser::where('tenant_id', $context->tenant->id)->whereIn('telegram_id', $adminIds)->get();

        $best = null;
        $bestAt = -1;
        foreach ($admins as $admin) {
            $state = $admin->meta['channel_reply'] ?? null;
            if (! is_array($state) || (int) ($state['chat_id'] ?? 0) !== $chatId) {
                continue;
            }
            // An admin who tapped «پاسخ» hours ago and walked away must not turn whatever the shop
            // posts next into a ticket reply, so an arm expires on its own.
            if ((int) ($state['at'] ?? 0) + self::CHANNEL_REPLY_TTL_SECONDS < now()->timestamp) {
                $this->clear($admin);

                continue;
            }
            if ((int) ($state['ticket_id'] ?? 0) <= 0) {
                $this->clear($admin);

                continue;
            }

            $at = (int) ($state['at'] ?? 0);
            if ($at >= $bestAt) {
                $bestAt = $at;
                $best = [$admin, (int) $state['ticket_id']];
            }
        }

        return $best;
    }

    public function clear(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        unset($meta['channel_reply']);
        $admin->update(['meta' => $meta]);
    }

    /** Disarm every admin waiting on this channel — a consumed post must not be claimed twice. */
    public function clearAll(BotContext $context, int $chatId): void
    {
        $adminIds = array_map('intval', $context->tenant->branding['admin_ids'] ?? []);
        if ($adminIds === []) {
            return;
        }
        $admins = BotUser::where('tenant_id', $context->tenant->id)->whereIn('telegram_id', $adminIds)->get();
        foreach ($admins as $admin) {
            $state = $admin->meta['channel_reply'] ?? null;
            if (is_array($state) && (int) ($state['chat_id'] ?? 0) === $chatId) {
                $this->clear($admin);
            }
        }
    }

    /**
     * A post written straight into a channel the bot posts to.
     *
     * Telegram sends channel posts with no `from`, so nothing here can be attributed to a Telegram
     * user: the per-user `awaiting` router cannot serve them, and resolving a BotUser from the
     * update throws outright. What makes this answerable is the arm left by «✏️ پاسخ» — it names
     * both the ticket and the admin. Anything else posted in the channel is left alone; the bot
     * must never answer a shop's own broadcast in front of its subscribers.
     */
    public function handlePost(BotContext $context): void
    {
        $chatId = (int) ($context->bot->chatId() ?? 0);
        $pending = $this->pending($context, $chatId);
        if (! $pending) {
            return;
        }
        [$admin, $ticketId] = $pending;

        $text = trim((string) ($context->bot->message()?->text ?? ''));
        if ($text === '') {
            // Media would be half-delivered — the customer would get the caption and never the
            // file — so say so and stay armed rather than silently sending part of it.
            $context->bot->sendMessage(
                text: "✍️ پاسخ تیکت #{$ticketId} باید متن باشد. لطفاً متن پاسخ را بنویسید.",
                reply_markup: $this->cancelRow(false),
            );

            return;
        }

        $this->clearAll($context, $chatId);
        app(TicketAdminScreen::class)->saveReply($context, $admin, $ticketId, $text);
    }
}
