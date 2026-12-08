<?php

namespace App\Jobs;

use App\Models\BotUser;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One notice to one customer, sent later — for a notice the shop's send budget could not take NOW.
 *
 * A wallet notice is sent inside the admin's own request, which may wait only a moment for a slot in
 * the tenant's Telegram budget (TelegramSender::send). While a broadcast or a mass credit is running,
 * or after a 429 has burned the next seconds, that moment passes and the notice used to be dropped —
 * the balance had changed and the customer heard nothing. It is queued here instead, and the worker,
 * which may wait out the budget, delivers it.
 *
 * By the customer's own bot (a reseller's for a reseller's customer).
 */
class SendCustomerNoticeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 60, 120];

    public function __construct(public int $botUserId, public string $text) {}

    public function handle(): void
    {
        $user = BotUser::acrossTenants()->find($this->botUserId);
        $tenant = $user?->tenant;
        if (! $user || ! $user->telegram_id || $user->is_banned || ! $tenant?->isOperational() || ! $tenant->switch('bot', true)) {
            return;
        }
        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return;
        }

        [$outcome, , $why] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(
            text: $this->text,
            chat_id: (int) $user->telegram_id,
        ));

        // Still no slot (or a transient refusal): try again later rather than give up on money news.
        // A recipient who is gone (`skipped`) is not retried — nothing will ever reach them.
        if ($outcome === 'failed' && $why === null) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)] ?? 60);
        }
    }
}
