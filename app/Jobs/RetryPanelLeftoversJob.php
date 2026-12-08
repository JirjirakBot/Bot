<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Support\AdminNotifier;
use App\Support\Num;
use App\Support\PanelLeftovers;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Ask a panel again to delete the services it kept — «🔁 تلاش دوباره برای همه» and the nightly pass.
 *
 * Queued, not run in the tap: a panel that times out costs 8–15 seconds a request, and a webhook
 * worker held for a minute on somebody else's dead panel is how this bot has gone quiet before.
 * The admin who asked gets the outcome as a message; the nightly pass says nothing on its own (the
 * once-a-day notice is PanelLeftovers' job).
 */
class RetryPanelLeftoversJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $panelId, public ?int $requestedBy = null)
    {
        $this->onQueue('default');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('panel-leftovers:'.$this->panelId))->dontRelease()->expireAfter(900)];
    }

    public function handle(): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || ! $panel->tenant || ! $panel->tenant->isOperational()) {
            return;
        }

        $result = PanelLeftovers::retryPanel($panel);

        if ($this->requestedBy === null) {
            return;
        }

        $lines = ['🗑 '.Num::persian((string) $result['cleared']).' سرویس از پنل حذف شد.'];
        if ($result['left'] > 0) {
            $lines[] = '⏳ '.Num::persian((string) $result['left']).' سرویس هنوز روی پنل مانده.';
            $reason = $panel->leftovers()->latest('last_tried_at')->value('reason');
            $lines[] = '';
            $lines[] = PanelLeftovers::hint($reason);
        }
        AdminNotifier::sendTo($panel->tenant, $this->requestedBy, Ui::screen('🧹 مانده روی پنل «'.$panel->name.'»', ...$lines),
            InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🧹 مانده روی پنل', callback_data: "plo:{$panel->id}")));
    }
}
