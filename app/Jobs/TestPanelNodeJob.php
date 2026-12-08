<?php

namespace App\Jobs;

use App\Models\Location;
use App\Panels\PanelAdapterFactory;
use App\Support\AdminNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Check that one node still exists on its panel, and tell the admin who asked.
 *
 * Two panel calls — a health probe and a node listing — ran inside the callback handler, holding the
 * webhook open for up to two adapter timeouts. Long enough for Telegram to expire the callback query
 * and re-deliver the update, so the admin could see an error for a check that had succeeded and the
 * panel could be probed twice for one tap.
 */
class TestPanelNodeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A failed probe is a result to report, not an error to retry. */
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $locationId, public int $requestedBy)
    {
        $this->onQueue('default');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('node-test:'.$this->locationId))->dontRelease()->expireAfter(180)];
    }

    public function handle(PanelAdapterFactory $factory): void
    {
        $node = Location::with(['panel', 'panel.tenant'])->find($this->locationId);
        $tenant = $node?->panel?->tenant;
        if (! $node || ! $node->panel || ! $tenant) {
            return;
        }

        $back = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$node->panel->id}"),
        );
        $say = fn (string $text) => AdminNotifier::sendTo($tenant, $this->requestedBy, $text, $back);

        try {
            $adapter = $factory->make($node->panel);
            $health = $adapter->health();

            if (! $health->reachable) {
                $say("❌ لوکیشن «{$node->name}» بررسی نشد، چون پنل «{$node->panel->name}» در دسترس نیست.\n\nخطا: ".($health->error ?: 'اتصال برقرار نشد'));

                return;
            }

            $remote = collect($adapter->listLocations())->first(
                fn ($candidate) => (string) $candidate->ref === (string) $node->external_ref,
            );

            if (! $remote) {
                $say("⚠️ پنل «{$node->panel->name}» متصل است ({$health->latencyMs}ms)، اما لوکیشن «{$node->name}» در آن پیدا نشد.\n\nاحتمالاً از پنل حذف یا تغییر نام داده شده؛ یک همگام‌سازی لوکیشن‌ها وضعیت را روشن می‌کند.");

                return;
            }

            $state = $remote->enabled ? 'فعال' : 'غیرفعال';
            $protocol = $remote->protocol ? ' · '.strtoupper($remote->protocol) : '';
            $say("✅ لوکیشن «{$node->name}» روی پنل پیدا شد.\n━━━━━━━━━━━━━━\n📶 وضعیت در پنل: {$state}{$protocol}\n⚡ تأخیر پنل: {$health->latencyMs}ms");
        } catch (Throwable $e) {
            report($e);
            $say("❌ تست لوکیشن «{$node->name}» ناموفق بود.\n\nآدرس و اطلاعات ورود پنل را بررسی کنید.");
        }
    }
}
