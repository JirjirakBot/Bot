<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Nutgram;

/**
 * «Your service was deleted» — to everybody who lost one when a panel went without its services being
 * moved (PanelTeardown::forceRun).
 *
 * Not a broadcast: a customer whose service vanished from «سرویس‌های من» without a word reads
 * it as the shop having taken their money. Each person also gets their OWN text, naming their own
 * services, which a broadcast cannot do.
 *
 * One job per bot per hundred people, on the `bulk` queue so a big panel never queues in front of a
 * paying customer, and every send through TelegramSender's per-bot rate gate. A reseller's customer
 * is told through the reseller's bot, because that is the only chat they have with the shop.
 *
 * Tried once: the messages are sent in a loop with no record of who already has theirs, so a retry
 * would tell the first half twice. A notice that misses somebody is the lesser harm here.
 */
class NotifyServicesRemovedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CHUNK = 100;

    public int $tries = 1;

    /** A hundred sends that may sit out a few 429 back-offs. */
    public int $timeout = 900;

    /** @param array<int|string, string> $notices chat id => text */
    public function __construct(public int $tenantId, public array $notices) {}

    /**
     * Queue the notices, a chunk per job per bot. Returns how many people will be written to.
     *
     * @param  array<int, array<int, string>>  $byTenant  tenant id => chat id => text
     */
    public static function fanOut(array $byTenant): int
    {
        $people = 0;
        foreach ($byTenant as $tenantId => $notices) {
            foreach (array_chunk($notices, self::CHUNK, preserve_keys: true) as $chunk) {
                self::dispatch((int) $tenantId, $chunk)->onQueue('bulk');
                $people += count($chunk);
            }
        }

        return $people;
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        // A bot that is suspended, or one its reseller removed, has nobody left to speak through.
        if (! $tenant?->isOperational()) {
            return;
        }

        foreach ($this->notices as $chatId => $text) {
            TelegramSender::toTenantChat($tenant, (int) $chatId, fn (Nutgram $bot) => $bot->sendMessage(
                text: $text,
                chat_id: (int) $chatId,
            ));
        }
    }
}
