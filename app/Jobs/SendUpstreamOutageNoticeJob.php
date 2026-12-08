<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Support\TelegramSender;
use App\Support\UpstreamOutage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One «unavailable for now» to a customer, or one «why» to an owner, of a bot whose parent shop is down
 * (UpstreamOutage). Through the bot itself and the shared send budget. Re-asked on the way out: a
 * parent that renewed in between means the bot answers for itself again, and nothing is sent.
 */
class SendUpstreamOutageNoticeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $tenantId, public int $chatId, public string $text) {}

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant || UpstreamOutage::downAncestor($tenant) === null) {
            return;
        }

        $outcome = TelegramSender::toTenantChat($tenant, $this->chatId, fn ($bot) => $bot->sendMessage(text: $this->text, chat_id: $this->chatId));
        if ($outcome === 'failed') {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)] ?? 60);
        }
    }
}
