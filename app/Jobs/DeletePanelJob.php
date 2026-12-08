<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Panel;
use App\Models\Tenant;
use App\Services\PanelTeardown;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «⚠️ حذف بدون انتقال سرویس‌ها», done — off the webhook (PanelTeardown::forceRun).
 *
 * It used to run inside the admin's tap: one transaction holding an audit row per live service and
 * the cascade of every account on the panel, under Octane's 30-second limit. A big panel ran out of
 * time, rolled everything back and said nothing, with its locks held until it did. Here it has a
 * worker's time, goes in short steps, and tells whoever asked how it went.
 *
 * Unique per panel, so a second tap — or the console and the bot at once — queues nothing more while
 * the first is waiting or running; and forceRun claims the panel row at every step, so even a run
 * that slipped past the lock finds the work done and leaves no second trail.
 *
 * Retried: forceRun is resumable — a step either committed with its trail or did not happen — so a
 * run killed half-way picks up where it stopped. When the retries run out, the admin is told it did
 * not finish rather than left to wonder.
 */
class DeletePanelJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60];

    /** Below `retry_after`, above any panel a shop runs: the steps are short, the whole may not be. */
    public int $timeout = 900;

    /** A queued delete that never ran stops blocking a fresh one after this long. */
    public int $uniqueFor = 3600;

    /**
     * @param  string  $mode  'panel' | 'plans' | 'all' — PanelScreen::deleteWith's three scopes
     * @param  int|null  $actor  the bot admin who asked (Telegram id): named on the trail, and told the outcome
     * @param  int|null  $operator  the admin console's user who asked, when it was the console
     */
    public function __construct(
        public int $panelId,
        public string $mode,
        public bool $notify,
        public ?int $actor = null,
        public ?int $operator = null,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->panelId;
    }

    public function handle(): void
    {
        // Spans tenants by design — a reseller's customers sit under their own bots — and a worker
        // has no tenant bound; said explicitly so a synchronous run inside a shop's context agrees.
        TenantContext::for(null, function (): void {
            $panel = Panel::find($this->panelId);
            if (! $panel) {
                return;
            }
            $tenant = $panel->tenant;
            $name = (string) $panel->name;
            $mode = in_array($this->mode, ['panel', 'plans', 'all'], true) ? $this->mode : 'panel';

            $removed = PanelTeardown::forceRun(
                $panel,
                $this->actor,
                withOrders: $mode === 'all',
                withPlans: $mode !== 'panel',
                notify: $this->notify,
                operator: $this->operator,
            );
            if ($removed === null) {
                return;   // finished by an earlier run; it reported then
            }

            AuditLog::record((int) $panel->tenant_id, 'panel.deleted', $this->actor, $tenant, [
                'panel' => $name,
                'mode' => $mode,
                'without_moving' => $removed['live'] > 0,
                'notify' => $this->notify,
            ] + ($this->operator !== null ? ['via' => 'platform', 'user_id' => $this->operator] : []) + $removed);

            // The delete itself runs whatever became of the shop — the console removes a suspended
            // shop's servers too, and the customers' notices ask for themselves (NotifyServicesRemovedJob).
            // Our own report goes through the shop's bot, so only while that bot may still speak.
            if (! $tenant?->isOperational()) {
                return;
            }
            $this->tell($tenant, Ui::screen('🗑 پنل حذف شد', ...[
                Ui::field('🖥', 'پنل', e($name)),
                Ui::field('📦', 'سرویس‌های پاک‌شده', $removed['accounts'].' ('.$removed['live'].' فعال)'),
                ...($removed['plans'] > 0 ? [Ui::field('🏷', 'محصولات پاک‌شده', (string) $removed['plans'])] : []),
                ...($removed['orders'] > 0 ? [Ui::field('🧾', 'سفارش‌های پاک‌شده', (string) $removed['orders'])] : []),
                Ui::field('📣', 'اطلاع به مشتریان', $this->notify ? $removed['notified'].' نفر — در صف ارسال' : 'خاموش بود'),
                ...($removed['live'] > 0 ? [
                    '',
                    'ℹ️ کاربرها روی خود سرور دست‌نخورده مانده‌اند؛ اگر باید قطع شوند، روی پنل حذفشان کنید.',
                ] : []),
            ]));
        });
    }

    /** Out of retries: say so, so «در حال حذف…» is not the last word. */
    public function failed(?Throwable $e): void
    {
        $panel = Panel::find($this->panelId);
        $this->tell($panel?->tenant?->isOperational() ? $panel->tenant : null, $panel
            ? '⚠️ حذف پنل «'.e((string) $panel->name).'» کامل نشد. بخشی از سرویس‌ها ممکن است حذف شده باشند؛ '
                .'پنل غیرفعال مانده است. دوباره از «⚠️ حذف بدون انتقال سرویس‌ها» حذفش کنید تا باقی کار انجام شود.'
            : null);
    }

    /** To the admin who asked, in the shop's own bot. The console has no chat to answer in. */
    private function tell(?Tenant $tenant, ?string $html): void
    {
        if ($this->actor === null || $tenant === null || $html === null) {
            return;
        }
        $chat = $this->actor;
        TelegramSender::toTenantChat($tenant, $chat, fn (Nutgram $bot) => $bot->sendMessage(
            text: $html,
            chat_id: $chat,
            parse_mode: 'HTML',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:panels')),
        ));
    }
}
