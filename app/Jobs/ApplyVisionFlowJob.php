<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Location;
use App\Models\Panel;
use App\Panels\Contracts\ControlsVisionFlow;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Support\AdminNotifier;
use App\Support\Num;
use App\Support\PanelFailure;
use App\Support\VisionFlow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🔐 Vision ← کلاینت‌های فعلی»: give every client already on one inbound Vision, or take it away,
 * then refresh the configs the bot stored for them.
 *
 * Only on the seller's confirmed tap — never on its own. A client whose app holds a hand-imported
 * vless:// link stops connecting the moment its flow changes (Xray refuses a flow mismatch in both
 * directions), and only a subscription refresh brings it back.
 *
 * Off the webhook: the inbound's settings carry every client, the write restarts Xray, and the config
 * refresh is two requests per service.
 */
class ApplyVisionFlowJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Released while another pass on the same inbound runs; a failure is reported, not retried. */
    public int $tries = 6;

    public int $maxExceptions = 1;

    public int $timeout = 840;

    public function __construct(public int $locationId, public bool $on, public ?int $requestedBy = null)
    {
        $this->onQueue('sync');
    }

    /**
     * One pass per inbound at a time: a double tap on «✅ بله، اعمال کن» queued two, and the second
     * reported «۰ نفر Vision گرفتند، ۳۸۵ از قبل داشتند» — true, and alarming.
     */
    public function uniqueId(): string
    {
        return (string) $this->locationId;
    }

    public int $uniqueFor = 900;

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('vision-flow:'.$this->locationId))->releaseAfter(60)->expireAfter(900)];
    }

    public function handle(PanelAdapterFactory $adapters): void
    {
        $location = Location::with('panel.tenant')->find($this->locationId);
        $panel = $location?->panel;
        if (! $location || ! $panel || ! $panel->tenant || ! $panel->tenant->isOperational()) {
            return;
        }

        $name = trim(($location->flag ?? '').' '.$location->name);
        $title = ($this->on ? '🔐 اعمال Vision روی' : '🧹 برداشتن Vision از')." کلاینت‌های فعلیِ «{$name}»";

        // The setting this pass is FOR must still be the setting. The seller can switch it while the
        // job waits in the queue, or tap a confirm left in the chat from before: pushing Vision onto
        // every client of an inbound now set to «⛔️ خاموش» is the opposite of what they asked.
        $setting = VisionFlow::of($location);
        if ($this->on ? ! VisionFlow::requests($setting) : $setting !== VisionFlow::OFF) {
            $this->tell($panel, $location, "{$title}\n━━━━━━━━━━━━━━\nحالت Vision این اینباند از وقتی این کار در صف رفت عوض شده؛ چیزی تغییر نکرد.");

            return;
        }

        try {
            $adapter = $adapters->make($panel);
            if (! $adapter instanceof ControlsVisionFlow) {
                $this->tell($panel, $location, "{$title}\n━━━━━━━━━━━━━━\nاین نوع پنل این کار را پشتیبانی نمی‌کند (فقط 3x-ui).");

                return;
            }

            // Asked of the panel now, not of the last sync: an inbound edited since then is exactly
            // the case where the stored answer is wrong.
            if ($this->on) {
                $live = null;
                foreach ($adapter->listLocations() as $info) {
                    if (trim((string) $info->ref) === trim((string) $location->external_ref)) {
                        $live = $info;
                    }
                }
                if ($live === null || ! $live->flow) {
                    $this->tell($panel, $location, "{$title}\n━━━━━━━━━━━━━━\n"
                        .($live === null
                            ? 'این اینباند در پنل پیدا نشد؛ چیزی تغییر نکرد.'
                            : "پنل همین الان این اینباند را برای Vision مناسب نمی‌داند؛ چیزی تغییر نکرد.\n"
                                .'Vision فقط روی VLESS با TCP + TLS/REALITY، یا با VLESS encryption کار می‌کند و تیک «Disable Flow» اینباند هم نباید خورده باشد. '
                                .'بعد از اصلاح در پنل، «🔄 همگام‌سازی» بزنید.'));

                    return;
                }
            }

            $flows = $adapter->inboundFlows((string) $location->external_ref);
            // «روشن» keeps its old reading — any Vision flow counts as done; the udp443 choice is
            // exact, because a client on plain Vision is precisely the one it is meant to change.
            $wanted = VisionFlow::flowFor($setting);
            $targets = array_keys(array_filter(
                $flows,
                fn (string $flow) => $this->on
                    ? ($setting === VisionFlow::UDP443 ? $flow !== $wanted : ! str_starts_with($flow, VisionFlow::FLOW))
                    : $flow !== '',
            ));
            $result = $adapter->setVisionFlow(array_map('strval', $targets), $this->on, $this->on ? $wanted : null);
            $refreshed = $this->refreshConfigs($panel, $adapter, $result['done']);
        } catch (Throwable $e) {
            report($e);
            $this->tell($panel, $location, "❌ {$title} انجام نشد.\n━━━━━━━━━━━━━━\n".PanelFailure::explain($e));

            return;
        }

        $lines = [$title, '━━━━━━━━━━━━━━'];
        $lines[] = '👥 کلاینت‌های این اینباند: '.Num::persian((string) count($flows));
        $lines[] = ($this->on ? '✅ Vision گرفتند: ' : '✅ Vision برداشته شد: ').Num::persian((string) count($result['done']));
        $already = count($flows) - count($targets);
        if ($already > 0) {
            $lines[] = '⏭ از قبل '.($this->on ? 'Vision داشتند' : 'بدون Vision بودند').': '.Num::persian((string) $already);
        }
        if ($result['skipped'] !== []) {
            $lines[] = '⏭ پنل رد کرد: '.Num::persian((string) count($result['skipped']));
        }
        if ($refreshed > 0) {
            $lines[] = '🔁 کانفیگ‌های ذخیره‌شدهٔ '.Num::persian((string) $refreshed).' سرویس در ربات تازه شد.';
        }
        if ($result['errors'] !== []) {
            $lines[] = '';
            $lines[] = '⚠️ '.Num::persian((string) count($result['errors'])).' خطا از پنل:';
            foreach (array_slice($result['errors'], 0, 5) as $error) {
                $lines[] = '   • '.mb_substr($error, 0, 160);
            }
        }
        if ($result['done'] !== []) {
            $lines[] = '';
            $lines[] = 'مشتری‌هایی که لینک اشتراک دارند با «به‌روزرسانی اشتراک» در برنامه‌شان کانفیگ تازه را می‌گیرند؛ کسی که کانفیگ تکی را دستی وارد کرده باید کانفیگ جدید را دوباره وارد کند.';
        }

        $this->tell($panel, $location, implode("\n", $lines));
    }

    /**
     * The links the bot stored for these clients carry the old flow, and a shop that hands out
     * single configs would keep giving them out. Covers every bot server on the same 3x-ui — one
     * panel commonly backs a volume and an unlimited product — not only the one the tap came from.
     *
     * @param  list<string>  $externalIds
     */
    private function refreshConfigs(Panel $panel, PanelAdapter $adapter, array $externalIds): int
    {
        if ($externalIds === []) {
            return 0;
        }

        $panels = Panel::where('tenant_id', $panel->tenant_id)
            ->where('type', $panel->type)
            ->where('base_url', $panel->base_url)
            ->pluck('id');

        $refreshed = 0;
        foreach (array_chunk($externalIds, 500) as $chunk) {
            $accounts = Account::acrossTenants()
                ->whereIn('panel_id', $panels)
                ->whereIn('external_id', $chunk)
                ->where('missing_strikes', '<', Account::VANISHED_STRIKES)
                ->get();
            foreach ($accounts as $account) {
                try {
                    $fresh = $adapter->getAccount((string) $account->external_id);
                    if ($fresh->configs !== []) {
                        $account->update(['configs' => $fresh->configs]);
                        $refreshed++;
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $refreshed;
    }

    private function tell(Panel $panel, Location $location, string $text): void
    {
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🔐 Vision همین اینباند', callback_data: "locvision:{$location->id}"),
        );

        if ($this->requestedBy !== null) {
            AdminNotifier::sendTo($panel->tenant, $this->requestedBy, $text, $keyboard);

            return;
        }

        AdminNotifier::send($panel->tenant, $text, $keyboard, stream: 'ops');
    }
}
