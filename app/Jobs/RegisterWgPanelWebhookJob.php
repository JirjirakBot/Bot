<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Services\WgPanelWebhooks;
use App\Support\AdminNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Register the bot's webhook on a shop's WGPanel and tell the seller how it went.
 *
 * Off the webhook request for the reason every panel call here is: it is a few HTTP requests to a
 * third-party host. When a panel is first added the seller is told only if something needs them —
 * a key without the `webhooks` permission, an older panel — because «✅ فعال شد» for every added
 * panel is noise; when they tapped the button themselves they are waiting, and always get the answer.
 */
class RegisterWgPanelWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $panelId, public ?int $requestedBy = null, public bool $quietWhenOk = false)
    {
        $this->onQueue('default');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('wg-webhook:'.$this->panelId))->dontRelease()->expireAfter(120)];
    }

    public function handle(WgPanelWebhooks $webhooks): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || $panel->type !== 'wgpanel' || ! $panel->tenant?->isOperational()) {
            return;
        }

        $status = $webhooks->register($panel->refresh());
        if ($status === WgPanelWebhooks::OK && $this->quietWhenOk) {
            return;
        }

        $hint = WgPanelWebhooks::hint($status);
        $text = "🔔 اعلان لحظه‌ای پنل «{$panel->name}»\n━━━━━━━━━━━━━━\n".$hint;
        $keyboard = InlineKeyboardMarkup::make();
        if ($status !== WgPanelWebhooks::OK) {
            $keyboard->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: "pwhgo:{$panel->id}"));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apanel:{$panel->id}"));

        if ($this->requestedBy !== null) {
            AdminNotifier::sendTo($panel->tenant, $this->requestedBy, $text, $keyboard);
        } elseif ($status !== WgPanelWebhooks::OK) {
            AdminNotifier::send($panel->tenant, $text, $keyboard, stream: 'ops');
        }
    }
}
