<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Services\PanelNodeSyncService;
use App\Support\AdminNotifier;
use App\Support\Num;
use App\Support\PanelFailure;
use App\Support\Ui;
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
 * Pull a panel's node list and report back to the admin who asked for it.
 *
 * This used to run inside the callback handler. A node sync is several sequential HTTP calls to a
 * third-party panel, each with a 15-second timeout, so the webhook request was held open for as
 * long as the remote panel felt like taking. Three consequences, none of them visible from the
 * handler: Telegram expires a callback query that is not answered promptly, so a sync that actually
 * succeeded showed the admin a spinner and then an error; Telegram re-delivers a webhook it
 * considers timed out, so the sync ran twice; and under FrankenPHP worker mode a bounded pool of
 * workers was being held by an admin's housekeeping while customers waited behind it.
 *
 * The tap is now acknowledged immediately and the answer arrives as its own message.
 */
class SyncPanelNodesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A failed sync is reported, not retried: the usual cause is wrong credentials. */
    public int $tries = 1;

    /** Several sequential panel calls, each with its own timeout. */
    public int $timeout = 180;

    /**
     * `$requestedBy` is the admin's chat id, or null for a scheduled pass.
     *
     * A scheduled sync has nobody waiting on it, so it must not DM anybody about an ordinary
     * result — «✅ ۷ اینباند» every night is noise a seller learns to ignore, and then misses the
     * one night it matters. A quiet run reports only the two outcomes that stop sales: a location
     * that has gone from the panel, and a sync that could not read the panel at all. Those go to
     * the ops stream, which is where the rest of the «something needs you» traffic lives.
     */
    public function __construct(public int $panelId, public ?int $requestedBy = null, public bool $justAdded = false)
    {
        // Ops work: it must not queue behind a campaign fan-out on `bulk`.
        $this->onQueue('default');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // An impatient admin tapping twice must not start two syncs of the same panel.
        return [(new WithoutOverlapping('panel-nodes:'.$this->panelId))->dontRelease()->expireAfter(300)];
    }

    public function handle(PanelNodeSyncService $sync): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || ! $panel->tenant || ! $panel->tenant->isOperational()) {
            return;
        }
        // Re-checked here because a pass queued before the panel was switched off still runs after
        // it (SyncPanelNodesCommand filters only at dispatch). An admin's own tap still syncs a
        // disabled panel: setting up its locations before switching it on is a real workflow, and
        // they are waiting for the answer.
        if ($this->requestedBy === null && $panel->status === 'disabled') {
            return;
        }

        $back = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$panel->id}"),
        );

        try {
            $stats = $sync->sync($panel);
        } catch (Throwable $e) {
            report($e);
            // The panel already said what was wrong; PanelFailure is what stops us replacing that
            // with a guess. «Check the address and credentials» is the wrong advice for the most
            // common failure here — an admin account the panel will not let read its groups.
            $this->tell(
                $panel,
                "❌ همگام‌سازی لوکیشن‌های «{$panel->name}» ناموفق بود.\n━━━━━━━━━━━━━━\n".PanelFailure::explain($e),
                $back,
                always: true,
            );

            return;
        }

        // The panel answered, but with nothing — and the sync refused to act on that rather than
        // stopping sales on every location of the server. Reported as its own outcome, because
        // «✅ انجام شد · دریافت‌شده: ۰» would read as «your panel is empty», which is the one
        // conclusion this case exists to avoid drawing.
        if (($stats['refused'] ?? null) === PanelNodeSyncService::EMPTY_PAYLOAD) {
            $this->tell(
                $panel,
                "⚠️ همگام‌سازی «{$panel->name}» انجام نشد و چیزی تغییر نکرد.\n━━━━━━━━━━━━━━\n"
                    .'پنل هیچ '.PanelNodeSyncService::resourceTerm($panel)."ی برنگرداند، در حالی که لوکیشن‌های ثبت‌شده داریم.\n\n"
                    ."معمولاً یعنی دسترسی کاربر پنل برای خواندن فهرست کم شده، یا توکن/رمز عوض شده.\n"
                    ."برای محافظت از فروش، هیچ لوکیشنی «مفقود» علامت نخورد و فروش هیچ‌کدام قطع نشد.\n\n"
                    .'اگر واقعاً پنل را خالی کرده‌اید، لوکیشن‌ها را از همین صفحه دستی حذف کنید.',
                $back,
                always: true,
            );

            return;
        }

        // A panel added a moment ago: the seller is not reading a sync report, they are setting up a shop.
        // (`??` because a job queued by the previous release carries no such property.)
        if (($this->justAdded ?? false) && $this->requestedBy !== null) {
            $this->tellNextStep($panel, (int) ($stats['found'] ?? 0));

            return;
        }

        $missing = (int) ($stats['missing'] ?? 0);
        $note = $missing > 0
            ? "\n\n⚠️ {$missing} لوکیشن که قبلاً داشتیم در پنل پیدا نشد؛ فروششان متوقف می‌ماند تا بررسی کنید."
            : '';

        $this->tell(
            $panel,
            "✅ همگام‌سازی لوکیشن‌های «{$panel->name}» انجام شد.\n━━━━━━━━━━━━━━\n"
                .'📡 دریافت‌شده: '.(int) ($stats['found'] ?? 0)."\n"
                .'🆕 جدید: '.(int) ($stats['added'] ?? 0)."\n"
                .'❓ مفقود: '.$missing
                .$note,
            $back,
            // A nightly pass speaks up only when a location has GONE — that is «چیزی که می‌فروختید
            // دیگر روی سرور نیست», and its sale has just been stopped.
            always: $missing > 0,
        );
    }

    /** «۳ گروه شناسایی شد» and the button to the first plan — or what to make on the panel when it is empty. */
    private function tellNextStep(Panel $panel, int $found): void
    {
        $term = PanelNodeSyncService::resourceTerm($panel);
        $onSale = $panel->locations()->where('sale_enabled', true)->count();
        $kb = new InlineKeyboardMarkup;

        if ($onSale > 0) {
            $text = '✅ '.Num::persian((string) $onSale)." {$term} روی «{$panel->name}» آمادهٔ فروش است.\n━━━━━━━━━━━━━━\n"
                .($found > $onSale ? 'ℹ️ '.Num::persian((string) ($found - $onSale))." {$term} دیگر خاموش است؛ از «🧩 لوکیشن‌ها» روشنش کنید.\n" : '')
                .'قدم بعدی: یک پلن بسازید تا مشتری بتواند از این سرور بخرد.';
            $kb->addRow(new InlineKeyboardButton('📦 ساخت پلن روی این سرور', callback_data: "plannewon:{$panel->id}", style: Ui::PRIMARY));
        } elseif ($panel->type === 'ibsng') {
            // It cannot list its groups; the wizard has already said how to add one by name.
            $text = "🧩 برای فروش روی «{$panel->name}»، نام دقیق گروه IBSng را از «لوکیشن‌ها ← ➕ افزودن» وارد کنید.";
        } elseif ($found > 0) {
            $text = "⚠️ لوکیشن‌های «{$panel->name}» شناسایی شد، ولی فروش همه خاموش است.\n━━━━━━━━━━━━━━\nاز «🧩 لوکیشن‌ها» آن‌هایی را که می‌فروشید روشن کنید.";
        } else {
            $text = "⚠️ «{$panel->name}» وصل است، ولی هیچ {$term} قابل‌فروشی در آن نیست.\n━━━━━━━━━━━━━━\n"
                ."اول در خود پنل یک {$term} بسازید، بعد «🔄 همگام‌سازی» را بزنید.";
            $kb->addRow(new InlineKeyboardButton('🔄 همگام‌سازی', callback_data: "paneldisc:{$panel->id}", style: Ui::PRIMARY));
        }
        $kb->addRow(
            new InlineKeyboardButton('🧩 لوکیشن‌ها', callback_data: "panelloc:{$panel->id}"),
            new InlineKeyboardButton('🖥 مدیریت پنل', callback_data: "apanel:{$panel->id}"),
        );

        $this->tell($panel, $text, $kb, always: true);
    }

    /**
     * Answer the admin who asked, or — on a scheduled pass — the ops stream, and only when it matters.
     */
    private function tell(Panel $panel, string $text, InlineKeyboardMarkup $keyboard, bool $always): void
    {
        if ($this->requestedBy !== null) {
            AdminNotifier::sendTo($panel->tenant, $this->requestedBy, $text, $keyboard);

            return;
        }

        if ($always) {
            AdminNotifier::send($panel->tenant, $text, $keyboard, stream: 'ops');
        }
    }
}
