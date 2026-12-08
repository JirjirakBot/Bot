<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Services\WgPanelWebhooks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Crypt;

/**
 * Take the bot's webhook off a WGPanel whose panel row has just been deleted from the bot.
 *
 * The row is gone by the time this runs, so what it needs to sign the call travels with it — encrypted,
 * not in the clear in the queue. Best-effort by design: a panel that cannot be reached keeps a webhook
 * pointing at the bot, whose route then answers every delivery 401 until the panel gives up retrying.
 */
class DeleteWgPanelWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    private string $sealed;

    /** @param  array{base_url: string, username: string, password: string, webhook_id: string, meta?: array<string,mixed>}  $connection */
    public function __construct(array $connection)
    {
        $this->sealed = Crypt::encryptString(json_encode($connection, JSON_THROW_ON_ERROR));
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(WgPanelWebhooks $webhooks): void
    {
        $c = json_decode(Crypt::decryptString($this->sealed), true, 512, JSON_THROW_ON_ERROR);

        // A panel row that is not saved: only the connection, and the id of the webhook to remove.
        $panel = new Panel([
            'type' => 'wgpanel', 'base_url' => $c['base_url'], 'username' => $c['username'], 'password' => $c['password'],
            'meta' => array_merge((array) ($c['meta'] ?? []), ['wg_webhook' => ['id' => $c['webhook_id']]]),
        ]);

        // unregister() clears the stored fields with a save(), which a row that is gone cannot take; the
        // delete itself is what matters, and a failure is thrown so the queue retries it — fail() would
        // end the job on its first attempt, tries and backoff unused.
        if (! $webhooks->deleteOnly($panel)) {
            throw new \RuntimeException('WGPanel webhook could not be removed');
        }
    }
}
