<?php

namespace App\Console\Commands;

use App\Jobs\BroadcastMessageJob;
use App\Jobs\ChannelPostJob;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Support\BroadcastControl;
use App\Support\Jalali;
use App\Support\PostChannels;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use Throwable;

/** Fires due scheduled broadcasts (پیام همگانی زمان‌بندی‌شده) */
class SendScheduledBroadcastsCommand extends Command
{
    protected $signature = 'bot:scheduled-broadcasts';

    protected $description = 'Dispatch broadcasts whose scheduled time has arrived';

    /** A scheduled message this far past its time is not sent late — see handle(). */
    private const STALE_HOURS = 48;

    public function handle(): int
    {
        // Only shops that can send right now, asked BEFORE the page. A suspended or switched-off shop's
        // rows were claimed, un-claimed and left at the head of the oldest-first page every minute —
        // a hundred of them and no scheduled message went out for anybody.
        $shops = SweepScope::tenantIds(fn ($t) => $t->bot_token && $t->switch('bot', true));

        $due = ScheduledBroadcast::whereNull('sent_at')
            ->whereIn('tenant_id', $shops)
            ->where('send_at', '<=', now())
            ->orderBy('send_at')
            ->limit(100)
            ->get();

        $fired = 0;

        foreach ($due as $b) {
            // Atomic claim so an overlapping run can't fan the same broadcast out twice.
            $claimed = (int) ScheduledBroadcast::whereKey($b->id)
                ->whereNull('sent_at')
                ->update(['sent_at' => now()]);
            if ($claimed === 0) {
                continue;
            }

            $tenant = Tenant::find($b->tenant_id);
            if (! $tenant || $tenant->status !== 'active' || ! $tenant->bot_token || ! $tenant->switch('bot', true)) {
                // Claimed above so an overlap cannot double-fire; unclaim so a shop that is
                // briefly offline still gets the message when the bot comes back.
                ScheduledBroadcast::whereKey($b->id)->update(['sent_at' => null]);

                continue;
            }

            // Long overdue — the shop was suspended or its bot off past the time. A «this weekend
            // only» sent a week late is worse than not sent, so it is not sent, and the admin is told
            // (the row stays claimed, so this happens once).
            if ($b->send_at->lt(now()->subHours(self::STALE_HOURS))) {
                if ($b->admin_chat_id) {
                    TelegramSender::toTenantChat($tenant, (int) $b->admin_chat_id, fn ($bot) => $bot->sendMessage(
                        text: "⚠️ پیام زمان‌بندی‌شده ارسال نشد\n━━━━━━━━━━━━━━\n"
                            .'زمانش ('.Jalali::dateTime($b->send_at).') بیش از '.self::STALE_HOURS.' ساعت پیش گذشته بود، '
                            .'چون ربات در آن زمان خاموش یا تعلیق بود. اگر هنوز لازم است، دوباره زمان‌بندی‌اش کنید.',
                        chat_id: (int) $b->admin_chat_id,
                    ));
                }

                continue;
            }

            // A row that names channels is a scheduled CHANNEL POST — the same composed message with
            // a different audience, which is why it shares this table and this claim-and-fire loop.
            // The keys are resolved now rather than when the post was written, so a channel
            // disconnected in between drops out instead of being posted to by a stale id.
            $channels = is_array($b->channels) ? $b->channels : [];
            if ($channels !== []) {
                $targets = PostChannels::resolve($tenant, $channels);
                if ($targets === []) {
                    // Every channel it was aimed at is gone. Said out loud: a post that simply never
                    // appears is one the seller believes went out.
                    if ($b->admin_chat_id) {
                        TelegramSender::toTenantChat($tenant, (int) $b->admin_chat_id, fn ($bot) => $bot->sendMessage(
                            text: "⚠️ پست زمان‌بندی‌شده منتشر نشد.\n━━━━━━━━━━━━━━\n"
                                .'هیچ‌یک از کانال‌های انتخاب‌شده دیگر به ربات وصل نیست.',
                            chat_id: (int) $b->admin_chat_id,
                        ));
                    }

                    continue;
                }

                try {
                    ChannelPostJob::dispatch($tenant->id, $targets, $b->message, $b->parse_mode, $b->photo, (bool) $b->no_preview, $b->button, (bool) $b->pin, $b->admin_chat_id, $b->id);
                } catch (Throwable $e) {
                    ScheduledBroadcast::whereKey($b->id)->update(['sent_at' => null]);
                    report($e);

                    continue;
                }
                $fired++;

                continue;
            }

            // The job pages the segment itself; nothing shop-sized passes through here.
            try {
                // A ref, so the summary can offer «🗑 حذف از چت گیرنده‌ها» for a scheduled send too.
                dispatch((new BroadcastMessageJob($tenant->id, [], $b->message, $b->admin_chat_id, null, 0, null, null, (bool) $b->pin, $b->photo, (bool) $b->no_preview, $b->segment, null, $b->parse_mode, false, $b->button, $b->media_type))
                    ->withRef(BroadcastControl::mint($tenant->id)));
            } catch (Throwable $e) {
                ScheduledBroadcast::whereKey($b->id)->update(['sent_at' => null]);
                report($e);

                continue;
            }
            $fired++;
        }

        $this->info("Scheduled broadcasts fired: {$fired}.");

        return self::SUCCESS;
    }
}
